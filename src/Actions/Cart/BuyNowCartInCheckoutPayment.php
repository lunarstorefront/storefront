<?php

namespace Lunar\Storefront\Actions\Cart;

use Lunar\Core\Models\Cart;
use Lunar\Storefront\Contracts\BuyNowCartGuard;

/**
 * The BuyNowCartGuard for lunarphp/checkout, bound when it is installed. Its
 * order is only created once the payment settles, from the cart the checkout
 * session is pinned to, so the cart must outlive a shopper who wanders off
 * while the payment is processing.
 */
class BuyNowCartInCheckoutPayment extends CartInCheckoutPayment implements BuyNowCartGuard
{
    public function inUse(Cart $cart): bool
    {
        return $this->inPayment($cart);
    }
}
