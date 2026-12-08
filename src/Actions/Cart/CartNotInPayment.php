<?php

namespace Lunar\Storefront\Actions\Cart;

use Lunar\Core\Models\Cart;
use Lunar\Storefront\Contracts\CartPaymentGuard;

/** The default CartPaymentGuard: without a checkout to ask, no cart is mid-payment. */
class CartNotInPayment implements CartPaymentGuard
{
    public function inPayment(Cart $cart): bool
    {
        return false;
    }
}
