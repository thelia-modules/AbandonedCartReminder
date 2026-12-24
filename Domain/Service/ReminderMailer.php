<?php

declare(strict_types=1);

namespace AbandonedCartReminder\Domain\Service;

use AbandonedCartReminder\Model\AbandonedCart;
use Thelia\Mailer\MailerFactory;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\LangQuery;
use Thelia\Tools\URL;

final readonly class ReminderMailer
{
    public function __construct(
        private MailerFactory $mailer,
        private ReminderConfiguration $configuration,
        private CartRecoveryLink $recoveryLink,
        private ReminderConsent $consent,
    ) {
    }

    public function send(AbandonedCart $trackedCart, int $reminderNumber): bool
    {
        $email = (string) $trackedCart->getEmail();

        if ('' === $email) {
            return false;
        }

        $messageCode = $this->configuration->messageCode($reminderNumber);
        $customer = $trackedCart->getCustomer();
        $locale = $customer?->getCustomerLang()?->getLocale() ?? $trackedCart->getLocale();

        $parameters = [
            'cart_id' => $trackedCart->getCartId(),
            'currency_id' => $trackedCart->getCart()?->getCurrencyId(),
            'recovery_token' => $this->recoveryLink->issue($trackedCart),
            'unsubscribe_token' => $this->consent->unsubscribeToken($email),
            'reminder_number' => $reminderNumber,
            'reminder_locale' => $locale,
        ];

        $this->onTheDomainOf($locale, function () use ($messageCode, $customer, $email, $parameters, $trackedCart): void {
            if ($customer instanceof Customer) {
                $this->mailer->sendEmailToCustomer($messageCode, $customer, $parameters);

                return;
            }

            $this->mailer->sendEmailMessage(
                $messageCode,
                [ConfigQuery::getStoreEmail() => ConfigQuery::getStoreName()],
                [$email => $email],
                $parameters,
                $trackedCart->getLocale(),
            );
        });

        return true;
    }

    /**
     * A command builds its links on the default domain. When each language has its own, the links of
     * a reminder lead to the one of the language it is written in.
     *
     * URL::withBaseUrl() came with Thelia 3.3.5 and 3.4.1: before, the default domain stays.
     *
     * @param callable(): void $send
     */
    private function onTheDomainOf(?string $locale, callable $send): void
    {
        $domain = null !== $locale && ConfigQuery::isMultiDomainActivated()
            ? trim((string) LangQuery::create()->findOneByLocale($locale)?->getUrl())
            : '';

        if ('' === $domain || !method_exists(URL::class, 'withBaseUrl')) {
            $send();

            return;
        }

        URL::getInstance()->withBaseUrl($domain, $send);
    }
}
