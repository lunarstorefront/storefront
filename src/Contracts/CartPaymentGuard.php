<?php

namespace Lunar\Storefront\Contracts;

use Lunar\Core\Models\Cart;

/**
 * Tells the storefront whether a cart's payment is in flight: the customer
 * has pressed Pay and the checkout has pinned what it is charging for. The
 * cart routes refuse to change such a cart (FreezeCartDuringPayment).
 *
 * Bound by default to a guard for lunarphp/checkout when it is installed (a
 * checkout session for the cart is processing a payment), and otherwise to
 * one that reports no cart in payment. Bind your own for another checkout.
 */
interface CartPaymentGuard
{
    public function inPayment(Cart $cart): bool;
}
