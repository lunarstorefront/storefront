<?php

namespace Lunar\Storefront\Actions\Cart;

use Lunar\Checkout\Models\CheckoutSession;
use Lunar\Checkout\States\CheckoutSession\PaymentProcessing;
use Lunar\Core\Models\Cart;
use Lunar\Storefront\Contracts\CartPaymentGuard;

/**
 * The CartPaymentGuard for lunarphp/checkout, bound when it is installed: a
 * checkout session for the cart is processing a payment. A session that has
 * completed, expired, been cancelled or reopened no longer counts.
 */
class CartInCheckoutPayment implements CartPaymentGuard
{
    public function inPayment(Cart $cart): bool
    {
        return CheckoutSession::query() // @phpstan-ignore class.notFound
            ->where('cart_reference', (string) $cart->id)
            ->where('status', PaymentProcessing::$name) // @phpstan-ignore class.notFound
            ->exists();
    }
}
