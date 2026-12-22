<?php

declare(strict_types=1);

namespace AbandonedCartReminder\Domain\Service;

use AbandonedCartReminder\Model\AbandonedCart;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Action\Cart as CartAction;
use Thelia\Core\Event\Cart\CartEvent;
use Thelia\Core\Event\Customer\CustomerLoginEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Shipping\Service\PostageHandler;
use Thelia\Model\Cart;
use Thelia\Model\Currency;
use Thelia\Model\Customer;

final readonly class CartRecovery
{
    private const RESTRICTED_SESSION_LIFETIME_IN_SECONDS = 1800;

    /** TheliaEvents::CART_LINES_REPRICED, a constant Thelia 3.3 does not have. */
    private const CART_LINES_REPRICED = 'cart.lines.repriced';

    public function __construct(
        private CartAction $cartAction,
        private PostageHandler $postageHandler,
        private RestrictedSession $restrictedSession,
        private EventDispatcherInterface $dispatcher,
    ) {
    }

    /**
     * Puts the followed cart in the session, at the prices of the day, and signs its customer in.
     *
     * @return bool false when the cart is gone or now belongs to another customer: nothing is changed
     */
    public function recover(AbandonedCart $trackedCart, Session $session): bool
    {
        $cart = $trackedCart->getCart();
        $customer = $trackedCart->getCustomer();

        if (!$cart instanceof Cart || $this->belongsToSomeoneElse($cart, $customer)) {
            return false;
        }

        $account = $customer instanceof Customer && 0 === (int) $customer->getIsGuest() ? $customer : null;

        if ($customer instanceof Customer) {
            // A guest is never signed in, and a session refuses the cart of a customer it does not hold.
            $cart->setCustomerId($account?->getId())->save();
        }

        // Before the sign-in: a session with no cart restores the one of the browser's cookie, and
        // when that is this very cart, the shop replaces it by a copy and deletes it.
        $session->setSessionCart($cart);
        $this->cartAction->updateCartPrices($cart, $cart->getCurrency() ?? Currency::getDefaultCurrency());

        if (null !== $account) {
            $this->dispatcher->dispatch(new CustomerLoginEvent($account), TheliaEvents::CUSTOMER_LOGIN);
            $this->restrictedSession->open(self::RESTRICTED_SESSION_LIFETIME_IN_SECONDS, (int) $account->getId());
        } else {
            // Signing in settles the discount on the new prices, nothing else does for a visitor.
            $this->dispatcher->dispatch(new CartEvent($cart), self::CART_LINES_REPRICED);
        }

        $this->quotePostageAgain($cart);

        return true;
    }

    private function belongsToSomeoneElse(Cart $cart, ?Customer $customer): bool
    {
        return $customer instanceof Customer
            && null !== $cart->getCustomerId()
            && $cart->getCustomerId() !== $customer->getId();
    }

    private function quotePostageAgain(Cart $cart): void
    {
        if (null === $cart->getDeliveryModuleId()) {
            return;
        }

        try {
            $this->postageHandler->handlePostageOnCart($cart);
        } catch (\RuntimeException) {
            // Logged by the handler, which took the carrier off the cart: the buyer picks one again.
        }
    }
}
