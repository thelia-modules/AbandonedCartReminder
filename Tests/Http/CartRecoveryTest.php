<?php

declare(strict_types=1);

namespace AbandonedCartReminder\Tests\Http;

use AbandonedCartReminder\Domain\Service\AbandonedCartTracker;
use AbandonedCartReminder\Domain\Service\CartRecoveryLink;
use AbandonedCartReminder\Model\AbandonedCart;
use AbandonedCartReminder\Model\AbandonedCartQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\Cart\CartDuplicationEvent;
use Thelia\Core\Event\Delivery\DeliveryPostageEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Model\Cart;
use Thelia\Model\CartItem;
use Thelia\Model\CartItemQuery;
use Thelia\Model\CartQuery;
use Thelia\Model\Currency;
use Thelia\Model\Customer;
use Thelia\Model\ModuleQuery;
use Thelia\Model\OrderPostage;
use Thelia\Model\Product;
use Thelia\Model\ProductPriceQuery;
use Thelia\Module\BaseModule;
use Thelia\Test\FixtureFactory;
use Thelia\Test\Trait\ForgetsPooledModels;
use Thelia\Test\WebIntegrationTestCase;

/**
 * The recovery link as a browser follows it: a new session, with or without the cookie the shop
 * left on the browser the cart was filled from.
 */
final class CartRecoveryTest extends WebIntegrationTestCase
{
    use ForgetsPooledModels;

    private const CART_COOKIE = 'thelia_cart';
    private const PRICE_IN_THE_CART = '20.000000';
    private const PRICE_IN_THE_CATALOG_SINCE = '35.000000';

    private FixtureFactory $fixtures;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        // The link is rate limited per client, in a cache that outlives a run of the tests.
        $this->client->setServerParameter('REMOTE_ADDR', \sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254)));

        $this->fixtures = $this->createFixtureFactory();
        $this->product = $this->fixtures->product(
            $this->fixtures->category(),
            $this->fixtures->taxRule(),
            Currency::getDefaultCurrency(),
            ['title' => 'Forgotten bottle', 'basePrice' => 20.0, 'baseQuantity' => 50],
        );
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function browsers(): iterable
    {
        yield 'another browser' => [false];
        yield 'the browser the cart was filled from' => [true];
    }

    #[DataProvider('browsers')]
    public function testTheLinkGivesTheCartBackAtTheCurrentPrice(bool $sameBrowser): void
    {
        $customer = $this->customer();
        $cart = $this->abandonedCartOf($customer);
        $token = $this->linkTo($cart, $customer);
        $this->raiseTheCatalogPrice();

        if ($sameBrowser) {
            $this->keepTheCookieOf($cart);
        }

        $this->follow($token);

        self::assertResponseRedirects();
        self::assertStringEndsWith('/checkout/cart', (string) $this->client->getResponse()->headers->get('Location'));

        $line = $this->onlyLineOfTheCartInHand();
        self::assertSame($cart->getId(), $line->getCartId(), 'The cart itself is given back, not a copy of it.');
        self::assertSame($this->product->getId(), $line->getProductId());
        self::assertSame(self::PRICE_IN_THE_CATALOG_SINCE, $line->getPrice());
        self::assertSame($customer->getId(), $this->session()->getCustomerUser()?->getId());
    }

    public function testTheCartPageShowsTheProductAfterTheLink(): void
    {
        $customer = $this->customer();
        $cart = $this->abandonedCartOf($customer);
        $token = $this->linkTo($cart, $customer);
        $this->keepTheCookieOf($cart);

        $this->follow($token);
        $this->get('/checkout/cart');
        self::assertResponseIsSuccessful();

        self::assertStringContainsString('Forgotten bottle', (string) $this->client->getResponse()->getContent());
    }

    public function testTheLinkStillWorksAfterAVisitWithoutSigningIn(): void
    {
        $customer = $this->customer();
        $cart = $this->abandonedCartOf($customer);
        $token = $this->linkTo($cart, $customer);
        $this->keepTheCookieOf($cart);
        $this->get('/checkout/cart');
        self::assertResponseIsSuccessful();
        self::assertNull(CartQuery::create()->findPk($cart->getId()), 'The shop replaced the cart by a copy.');

        $this->endTheSession();
        $this->follow($token);

        self::assertSame($this->product->getId(), $this->onlyLineOfTheCartInHand()->getProductId());
        self::assertSame($customer->getId(), $this->session()->getCustomerUser()?->getId());
    }

    public function testAGuestGetsTheCartBackWithoutBeingSignedIn(): void
    {
        $guest = $this->fixtures->guestCustomer($this->fixtures->customerTitle());
        $cart = $this->abandonedCartOf($guest);
        $token = $this->linkTo($cart, $guest);
        $this->raiseTheCatalogPrice();
        $cart->setDiscount('5')->save();

        $this->follow($token);

        $line = $this->onlyLineOfTheCartInHand();
        self::assertSame($this->product->getId(), $line->getProductId());
        self::assertSame(self::PRICE_IN_THE_CATALOG_SINCE, $line->getPrice());
        self::assertNull($this->session()->getCustomerUser());
        self::assertSame(0.0, (float) $this->reread($cart)->getDiscount(), 'The discount follows the new prices: no promotion runs here.');
    }

    public function testThePostageIsQuotedAgain(): void
    {
        $customer = $this->customer();
        $cart = $this->abandonedCartOf($customer);
        $token = $this->linkTo($cart, $customer);
        $carrier = ModuleQuery::create()->filterByActivate(1)->findOneByType(BaseModule::DELIVERY_MODULE_TYPE);
        self::assertNotNull($carrier);
        $cart
            ->setDeliveryModuleId($carrier->getId())
            ->setAddressDeliveryId($this->fixtures->cartAddress()->getId())
            ->setPostage('7')
            ->save();
        $this->getService(EventDispatcherInterface::class)->addListener(
            TheliaEvents::MODULE_DELIVERY_GET_POSTAGE,
            static fn (DeliveryPostageEvent $event) => $event->setValidModule(true)->setPostage(new OrderPostage(3.5)),
            -255,
        );

        $this->follow($token);

        self::assertResponseRedirects();
        self::assertSame(3.5, (float) $this->reread($cart)->getPostage());
    }

    public function testTheFollowUpDoesNotMoveToTheCopyMadeForSomeoneElse(): void
    {
        $customer = $this->customer();
        $cart = $this->abandonedCartOf($customer);
        $token = $this->linkTo($cart, $customer);
        $copy = $this->abandonedCartOf($this->customer());

        $this->getService(EventDispatcherInterface::class)->dispatch(new CartDuplicationEvent($copy, $cart), TheliaEvents::CART_DUPLICATED);

        self::assertNull(AbandonedCartQuery::create()->findOneByCartId($copy->getId()));
        self::assertSame($cart->getId(), $this->getService(CartRecoveryLink::class)->findTrackedCartForToken($token)?->getCartId());
    }

    public function testTheLinkNeverHandsOverTheCartOfSomeoneElse(): void
    {
        $customer = $this->customer();
        $cart = $this->abandonedCartOf($customer);
        $token = $this->linkTo($cart, $customer);
        $someoneElse = $this->customer();
        $cart->setCustomerId($someoneElse->getId())->save();

        $this->follow($token);

        self::assertNull($this->session()->getCustomerUser());
        self::assertSame($someoneElse->getId(), $this->reread($cart)->getCustomerId());
    }

    private function customer(): Customer
    {
        return $this->fixtures->customer($this->fixtures->customerTitle());
    }

    private function abandonedCartOf(Customer $customer): Cart
    {
        $cart = $this->fixtures->cart($customer, ['currency' => Currency::getDefaultCurrency()]);
        $this->fixtures->cartItem($cart, $this->product, null, [
            'price' => self::PRICE_IN_THE_CART,
            'promoPrice' => self::PRICE_IN_THE_CART,
        ]);

        return $cart;
    }

    private function linkTo(Cart $cart, Customer $customer): string
    {
        $trackedCart = $this->getService(AbandonedCartTracker::class)->track($cart);
        self::assertInstanceOf(AbandonedCart::class, $trackedCart);
        self::assertSame($customer->getId(), $trackedCart->getCustomerId());

        return $this->getService(CartRecoveryLink::class)->issue($trackedCart);
    }

    private function raiseTheCatalogPrice(): void
    {
        ProductPriceQuery::create()
            ->filterByProductSaleElementsId($this->product->getDefaultSaleElements()->getId())
            ->update(['Price' => self::PRICE_IN_THE_CATALOG_SINCE]);
    }

    private function keepTheCookieOf(Cart $cart): void
    {
        $this->client->getCookieJar()->set(new Cookie(self::CART_COOKIE, (string) $cart->getToken()));
    }

    private function endTheSession(): void
    {
        $cartCookie = $this->client->getCookieJar()->get(self::CART_COOKIE);
        self::assertNotNull($cartCookie);

        $this->client->getCookieJar()->clear();
        $this->client->getCookieJar()->set(new Cookie(self::CART_COOKIE, (string) $cartCookie->getValue()));
    }

    private function follow(string $token): void
    {
        $this->client->catchExceptions(false);
        $this->get('/back-to-cart/'.$token);
    }

    /**
     * A request served as a new process serves it: no request left in the stack by the fixtures,
     * no row in the memory of Propel.
     */
    private function get(string $path): void
    {
        $requestStack = $this->getService(RequestStack::class);

        while (null !== $requestStack->getCurrentRequest()) {
            $requestStack->pop();
        }

        self::forgetPooledModels();
        $this->client->request('GET', $path);
    }

    private function session(): Session
    {
        $session = $this->getService('session.factory')->createSession();
        self::assertInstanceOf(Session::class, $session);

        $cookie = $this->client->getCookieJar()->get($session->getName());

        if (null !== $cookie) {
            $session->setId((string) $cookie->getValue());
        }

        $session->start();

        return $session;
    }

    private function onlyLineOfTheCartInHand(): CartItem
    {
        // The cart is read the way the next page reads it, from the session the link left behind.
        $this->get('/checkout/cart');

        $lines = CartItemQuery::create()
            ->filterByCartId($this->session()->get(Session::SESSION_CART_ID_NAME))
            ->find();
        self::assertCount(1, $lines);

        return $lines->getFirst();
    }

    private function reread(Cart $cart): Cart
    {
        $cart->reload();

        return $cart;
    }
}
