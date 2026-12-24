<?php

declare(strict_types=1);

namespace AbandonedCartReminder\Loop;

use Thelia\Core\Template\Element\LoopResult;
use Thelia\Core\Template\Loop\Argument\Argument;
use Thelia\Core\Template\Loop\Argument\ArgumentCollection;
use Thelia\Core\Template\Loop\Cart;
use Thelia\Model\CartItem;
use Thelia\Model\CartItemQuery;
use Thelia\Model\CartQuery;
use Thelia\Model\Country;

/**
 * @method int getCartId()
 */
class AbandonedCartItem extends Cart
{
    protected function getArgDefinitions(): ArgumentCollection
    {
        return new ArgumentCollection(
            Argument::createIntTypeArgument('cart_id', null, true)
        );
    }

    public function buildArray(): array
    {
        return iterator_to_array(
            CartItemQuery::create()->findByCartId($this->getCartId())
        );
    }

    /**
     * The core taxes a line for the customer of the session. A reminder leaves from a command, where
     * nobody is signed in: the lines are taxed again for the country of the customer of the cart.
     */
    public function parseResults(LoopResult $loopResult): LoopResult
    {
        $loopResult = parent::parseResults($loopResult);

        $cart = CartQuery::create()->findPk($this->getCartId());
        $address = $cart?->getCartAddressRelatedByAddressDeliveryId() ?? $cart?->getCustomer()?->getDefaultAddress();
        $country = $address?->getCountry() ?? Country::getDefaultCountry();
        $state = $address?->getState();

        foreach ($loopResult as $row) {
            $cartItem = $row->model;

            if (!$cartItem instanceof CartItem) {
                continue;
            }

            $row
                ->set('TAXED_PRICE', $cartItem->getTaxedPrice($country, $state))
                ->set('PROMO_TAXED_PRICE', $cartItem->getTaxedPromoPrice($country, $state))
                ->set('TOTAL_TAXED_PRICE', $cartItem->getTotalTaxedPrice($country, $state))
                ->set('TOTAL_PROMO_TAXED_PRICE', $cartItem->getTotalTaxedPromoPrice($country, $state))
                ->set('REAL_TAXED_PRICE', $cartItem->getRealTaxedPrice($country, $state))
                ->set('REAL_TOTAL_TAXED_PRICE', $cartItem->getTotalRealTaxedPrice($country, $state));
        }

        return $loopResult;
    }
}
