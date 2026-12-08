<?php

namespace Lunar\Storefront\Actions\Cart;

use Lunar\Core\Models\Cart;
use Lunar\Storefront\Contracts\BuyNowCartGuard;
use Lunar\Storefront\Contracts\CartPaymentGuard;

/**
 * The BuyNowCartGuard for lunarphp/checkout, bound when it is installed. Its
 * order is only created once the payment settles, from the cart the checkout
 * session is pinned to, so the cart must outlive a shopper who wanders off
 * while the payment is processing. Whether it is processing is the
 * CartPaymentGuard's call, so a host that rebinds that rule moves both.
 */
class BuyNowCartInCheckoutPayment implements BuyNowCartGuard
{
    public function __construct(
        private readonly CartPaymentGuard $payments,
    ) {}

    public function inUse(Cart $cart): bool
    {
        return $this->payments->inPayment($cart);
    }
}
