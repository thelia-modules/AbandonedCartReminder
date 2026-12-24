<?php

declare(strict_types=1);

namespace AbandonedCartReminder\Domain\Service;

use Propel\Runtime\ActiveQuery\Criteria;
use Thelia\Model\Cart;
use Thelia\Model\CartItemQuery;
use Thelia\Model\CartQuery;
use Thelia\Model\OrderQuery;

final readonly class AbandonedCartDetector
{
    /**
     * @return list<Cart>
     */
    public function eligibleCarts(\DateTimeInterface $inactiveSince, int $limit, int $offset = 0): array
    {
        return array_values(
            $this->eligibleCartQuery($inactiveSince)
                ->orderById()
                ->offset($offset)
                ->limit($limit)
                ->find()
                ->getData()
        );
    }

    public function countEligibleCarts(\DateTimeInterface $inactiveSince): int
    {
        return $this->eligibleCartQuery($inactiveSince)->count();
    }

    public function isStillEligible(Cart $cart): bool
    {
        if (0 === $cart->countCartItems()) {
            return false;
        }

        if (0 !== OrderQuery::create()->filterByCartId($cart->getId())->count()) {
            return false;
        }

        return !$this->customerOrderedSince($cart);
    }

    /**
     * A customer who ordered with another cart, from another device for instance, bought what they
     * came for. A cart touched after that order is a new intent and stays eligible.
     */
    private function customerOrderedSince(Cart $cart): bool
    {
        if (null === $cart->getCustomerId()) {
            return false;
        }

        return 0 !== OrderQuery::create()
            ->filterByCustomerId($cart->getCustomerId())
            ->filterByCreatedAt($cart->getUpdatedAt(), Criteria::GREATER_EQUAL)
            ->count();
    }

    private function eligibleCartQuery(\DateTimeInterface $inactiveSince): CartQuery
    {
        return CartQuery::create()
            ->filterByUpdatedAt($inactiveSince, Criteria::LESS_THAN)
            ->filterByCustomerId(null, Criteria::ISNOTNULL)
            ->filterById($this->cartIdsHoldingAtLeastOneItem(), Criteria::IN)
            ->filterById($this->cartIdsAlreadyOrdered(), Criteria::NOT_IN)
            ->where('NOT EXISTS (SELECT 1 FROM `order` WHERE `order`.`customer_id` = `cart`.`customer_id` AND `order`.`created_at` >= `cart`.`updated_at`)');
    }

    /**
     * @return list<int>
     */
    private function cartIdsHoldingAtLeastOneItem(): array
    {
        return array_values(
            array_map(
                static fn ($cartId): int => (int) $cartId,
                CartItemQuery::create()->select('CartId')->distinct()->find()->toArray()
            )
        );
    }

    /**
     * @return list<int>
     */
    private function cartIdsAlreadyOrdered(): array
    {
        return array_values(
            array_map(
                static fn ($cartId): int => (int) $cartId,
                OrderQuery::create()->select('CartId')->distinct()->find()->toArray()
            )
        );
    }
}
