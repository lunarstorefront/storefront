<?php

namespace Lunar\Storefront\Data;

use Illuminate\Support\Collection;
use Lunar\Core\Models\Cart as CartModel;
use Lunar\Core\Models\Location;
use Lunar\Core\Models\ProductVariant;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Lazy;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class Cart extends Data
{
    public function __construct(
        public string $fingerprint,
        public ?string $coupon,
        public int $subTotal,
        public ?string $subTotalFormatted,
        public int $subTotalDiscounted,
        public int $discountTotal,
        public int $shippingTotal,
        public int $taxTotal,
        public ?string $taxTotalFormatted,
        public int $total,
        public ?string $totalFormatted,
        public Currency $currency,
        public ?int $linesCount,
        public ?int $totalQuantity,
        /** @var Lazy|CartLine[] */
        public Lazy|Collection $lines,
        public Lazy|CartAddress|null $shippingAddress,
        public Lazy|CartAddress|null $billingAddress,
        public ?ShippingBreakdown $shippingBreakdown,
        public ?string $discountTotalFormatted = null,
        /** The cart-wide fulfilment method key, such as `shipping` or `pickup`; null until one is chosen. */
        public ?string $fulfilmentMethod = null,
        /** Where the cart is collected from, when the customer has chosen. */
        public Lazy|PickupLocation|null $pickupLocation = null,
    ) {}

    public static function fromModel(CartModel $cart): self
    {
        return new self(
            fingerprint: $cart->fingerprint() ?? $cart->generateFingerprint(),
            coupon: $cart->coupon_code,
            subTotal: $cart->subTotal->value,
            subTotalFormatted: $cart->subTotal->format(),
            subTotalDiscounted: $cart->subTotalDiscounted->value,
            discountTotal: $cart->discountTotal->value,
            shippingTotal: $cart->shippingSubTotal->value,
            taxTotal: $cart->taxTotal->value,
            taxTotalFormatted: $cart->taxTotal->format(),
            total: $cart->total->value,
            totalFormatted: $cart->total->format(),
            currency: Currency::from($cart->currency),
            linesCount: $cart->hasAttribute('lines_count') ? $cart->lines_count : null,
            totalQuantity: $cart->hasAttribute('lines_sum_quantity') && $cart->lines_sum_quantity !== null
                ? (int) $cart->lines_sum_quantity
                : ($cart->relationLoaded('lines') ? $cart->lines->sum('quantity') : null),
            lines: Lazy::whenLoaded('lines', $cart, fn () => CartLine::collect(static::withOptionValues($cart->lines))),
            shippingAddress: Lazy::whenLoaded('shippingAddress', $cart, fn () => CartAddress::from($cart->shippingAddress)),
            billingAddress: Lazy::whenLoaded('billingAddress', $cart, fn () => CartAddress::from($cart->billingAddress)),
            shippingBreakdown: $cart->shippingBreakdown
                ? ShippingBreakdown::fromValueObject($cart->shippingBreakdown)
                : null,
            discountTotalFormatted: $cart->discountTotal->format(),
            fulfilmentMethod: $cart->fulfilment_method,
            pickupLocation: Lazy::whenLoaded('pickupLocation', $cart, fn () => $cart->pickupLocation instanceof Location ? PickupLocation::fromModel($cart->pickupLocation) : null),
        );
    }

    /**
     * Loads the option values (and their options) of the variants the lines already
     * hold in one go, so each line's `optionValues` does not query on its own.
     *
     * @template TLines of Collection<int, \Lunar\Core\Models\CartLine>
     *
     * @param  TLines  $lines
     * @return TLines
     */
    protected static function withOptionValues(Collection $lines): Collection
    {
        $variants = $lines
            ->filter(fn ($line) => $line->relationLoaded('purchasable') && $line->purchasable instanceof ProductVariant)
            ->map(fn ($line) => $line->purchasable)
            ->all();

        (new ProductVariant)->newCollection($variants)->loadMissing('values.option');

        return $lines;
    }
}
