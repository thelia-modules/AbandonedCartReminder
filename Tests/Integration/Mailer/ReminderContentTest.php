<?php

declare(strict_types=1);

namespace AbandonedCartReminder\Tests\Integration\Mailer;

use AbandonedCartReminder\AbandonedCartReminder;
use AbandonedCartReminder\Domain\Service\CartRecoveryLink;
use AbandonedCartReminder\Domain\Service\ReminderConfiguration;
use AbandonedCartReminder\Domain\Service\ReminderConsent;
use AbandonedCartReminder\Domain\Service\ReminderMailer;
use AbandonedCartReminder\Model\AbandonedCart;
use AbandonedCartReminder\Tests\Support\RecordingMailer;
use Propel\Runtime\ActiveQuery\Criteria;
use Thelia\Model\Cart;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Country;
use Thelia\Model\CountryQuery;
use Thelia\Model\Customer;
use Thelia\Model\LangQuery;
use Thelia\Model\Product;
use Thelia\Model\TaxRuleCountryQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;
use Thelia\Tools\URL;
use Twig\Environment;

/**
 * What a reminder says does not depend on who runs the command: no customer is signed in there, and
 * the shop has only one default country and one default domain.
 */
final class ReminderContentTest extends IntegrationTestCase
{
    private FixtureFactory $fixtures;
    private Customer $customer;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixtures = $this->createFixtureFactory();
        $this->customer = $this->fixtures->customer($this->fixtures->customerTitle());
        $this->product = $this->fixtures->product(
            $this->fixtures->category(),
            $this->fixtures->taxRule(),
            $this->fixtures->currency(),
        );
    }

    public function testTheLinesAreTaxedForTheCountryOfTheCustomer(): void
    {
        [$taxedTotal] = $this->totalsOf($this->cartOnSaleOfACustomerIn(Country::getDefaultCountry()));
        [$untaxedTotal, $untaxedTotalBeforePromotion] = $this->totalsOf($this->cartOnSaleOfACustomerIn($this->countryWithoutTax()));

        self::assertGreaterThan(80.0, $taxedTotal, 'The default country of the test shop must have a tax.');
        self::assertEqualsWithDelta(80.0, $untaxedTotal, 0.001);
        self::assertEqualsWithDelta(100.0, $untaxedTotalBeforePromotion, 0.001);
    }

    public function testTheTemplatesPrintThePriceTheCustomerPays(): void
    {
        $directory = \dirname(__DIR__, 3).'/templates/email/default';

        foreach (glob($directory.'/*.twig') ?: [] as $template) {
            $source = (string) file_get_contents($template);

            if (str_contains($source, 'abandoned-cart-item')) {
                self::assertStringContainsString('item.REAL_TOTAL_TAXED_PRICE', $source, $template);
            }

            self::assertStringNotContainsString('item.TOTAL_TAXED_PRICE', $source, $template);
        }
    }

    public function testTheLinksLeadToTheDomainOfTheLanguageOfTheCustomer(): void
    {
        if (!method_exists(URL::class, 'withBaseUrl')) {
            self::markTestSkipped('This version of Thelia cannot build links on another domain.');
        }

        ConfigQuery::write('one_domain_foreach_lang', '1');
        $this->languageWithDomain('https://shop.example.de');

        self::assertSame('https://shop.example.de/back-to-cart/token', $this->linkBuiltWhileSending());
        self::assertStringStartsNotWith('https://shop.example.de', URL::getInstance()->absoluteUrl('/'), 'The domain only holds while sending.');
    }

    public function testTheLinksStayOnTheShopWhenItHasOneDomain(): void
    {
        ConfigQuery::write('one_domain_foreach_lang', '0');
        $this->languageWithDomain('https://shop.example.de');

        self::assertSame(URL::getInstance()->absoluteUrl('/back-to-cart/token'), $this->linkBuiltWhileSending());
    }

    public function testALanguageWithoutADomainKeepsTheOneOfTheShop(): void
    {
        ConfigQuery::write('one_domain_foreach_lang', '1');
        $this->languageWithDomain('');

        self::assertSame(URL::getInstance()->absoluteUrl('/back-to-cart/token'), $this->linkBuiltWhileSending());
    }

    private function linkBuiltWhileSending(): string
    {
        $mailer = new RecordingMailer();
        $configuration = new ReminderConfiguration();
        $trackedCart = (new AbandonedCart())
            ->setCartId($this->fixtures->cart($this->customer)->getId())
            ->setCustomerId($this->customer->getId())
            ->setEmail((string) $this->customer->getEmail());
        $trackedCart->save($this->getPropelConnection());

        (new ReminderMailer($mailer, $configuration, new CartRecoveryLink('test-secret', $configuration), new ReminderConsent('test-secret')))
            ->send($trackedCart, 1);

        self::assertCount(1, $mailer->linksBuilt);

        return $mailer->linksBuilt[0];
    }

    private function languageWithDomain(string $domain): void
    {
        $language = LangQuery::create()->filterByByDefault(0)->findOne() ?? $this->fixtures->lang(['locale' => 'de_DE', 'code' => 'de']);
        $language->setUrl($domain)->save($this->getPropelConnection());
        $this->customer->setLangId($language->getId())->save($this->getPropelConnection());
    }

    private function cartOnSaleOfACustomerIn(Country $country): Cart
    {
        $customer = $this->fixtures->customer($this->fixtures->customerTitle());
        $this->fixtures->address($customer, $country)->setIsDefault(1)->save($this->getPropelConnection());

        $cart = $this->fixtures->cart($customer);
        $this->fixtures->cartItem($cart, $this->product, null, [
            'quantity' => 2.0,
            'price' => '50.000000',
            'promoPrice' => '40.000000',
            'promo' => 1,
        ]);

        return $cart;
    }

    private function countryWithoutTax(): Country
    {
        $taxed = TaxRuleCountryQuery::create()->select('CountryId')->distinct()->find()->toArray();

        return CountryQuery::create()->filterById($taxed, Criteria::NOT_IN)->findOne()
            ?? throw new \RuntimeException('Every country of the test shop has a tax.');
    }

    /**
     * @return list<float> what the customer pays, then the price before promotion
     */
    private function totalsOf(Cart $cart): array
    {
        $rendered = $this->getService(Environment::class)->createTemplate(
            "{% for item in loop('reminder-items', 'abandoned-cart-item', {cart_id: cart_id}) %}"
            .'{{ item.REAL_TOTAL_TAXED_PRICE }}|{{ item.TOTAL_TAXED_PRICE }}'
            .'{% endfor %}'
        )->render(['cart_id' => $cart->getId()]);

        return array_map(floatval(...), explode('|', $rendered));
    }
}
