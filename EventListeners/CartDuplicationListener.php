<?php

declare(strict_types=1);

namespace AbandonedCartReminder\EventListeners;

use AbandonedCartReminder\Model\AbandonedCart;
use AbandonedCartReminder\Model\AbandonedCartQuery;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Thelia\Core\Event\Cart\CartDuplicationEvent;
use Thelia\Core\Event\TheliaEvents;

/**
 * The shop replaces a cart found again by its cookie with a copy, then deletes it, and the follow-up
 * with it: the link already mailed would name nothing. The follow-up moves to the copy instead,
 * unless the copy went to another customer.
 */
final readonly class CartDuplicationListener implements EventSubscriberInterface
{
    public function followTheCopy(CartDuplicationEvent $event): void
    {
        $trackedCart = AbandonedCartQuery::create()->findOneByCartId($event->getOriginalCart()->getId());

        if (!$trackedCart instanceof AbandonedCart) {
            return;
        }

        $copy = $event->getDuplicatedCart();

        if (null !== $copy->getCustomerId() && $copy->getCustomerId() !== $trackedCart->getCustomerId()) {
            return;
        }

        $trackedCart->setCartId($copy->getId())->save();
    }

    public static function getSubscribedEvents(): array
    {
        return [
            TheliaEvents::CART_DUPLICATED => ['followTheCopy', 0],
        ];
    }
}
