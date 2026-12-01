<?php

namespace Lunar\Storefront\Actions\Cart;

use Illuminate\Support\Facades\DB;
use Lunar\Core\Contracts\ShippingManifest;
use Lunar\Core\DataTypes\ShippingOption;
use Lunar\Core\Drivers\FulfilmentMethods\Pickup;
use Lunar\Core\Manifests\FulfilmentMethodManifest;
use Lunar\Core\Models\Cart;
use Lunar\Core\Models\Location;

/**
 * Sets how the whole cart is fulfilled, and where it is collected from when
 * that is pickup, through Lunar's own cart setters so their validators run.
 *
 * Lunar also needs the stored shipping option to agree: a collected cart
 * needs a pickup option and a delivered one a courier option. That option
 * lives on the shipping address row, so it is only aligned once the row
 * exists; until then the method and location alone are recorded.
 */
class SetCartFulfilment
{
    public function __construct(
        private ShippingManifest $shippingManifest,
        private FulfilmentMethodManifest $fulfilmentMethods,
    ) {}

    public function set(Cart $cart, string $method, ?Location $location = null): Cart
    {
        $pickup = $method === Pickup::KEY;

        $cart = DB::transaction(function () use ($cart, $method, $pickup, $location): Cart {
            $cart->setFulfilmentMethod($method, refresh: false);
            $cart->setPickupLocation($pickup ? ($location ?? $this->onlyPickupLocation() ?? $this->storedPickupLocation($cart)) : null, refresh: false);

            $cart = $cart->refresh()->loadMissing('lines.purchasable')->calculate();

            $this->alignShippingOption($cart, requiresDelivery: (bool) $this->fulfilmentMethods->get($method)?->requiresDelivery());

            return $cart;
        });

        return $cart->refresh()->calculate(force: true);
    }

    /**
     * With a single location to collect from there is nothing to choose.
     */
    private function onlyPickupLocation(): ?Location
    {
        $locations = Location::query()->acceptsPickup()->limit(2)->get();

        return $locations->count() === 1 ? $locations->first() : null;
    }

    private function storedPickupLocation(Cart $cart): ?Location
    {
        $location = $cart->pickupLocation;

        return $location instanceof Location && $location->accepts_pickup ? $location : null;
    }

    private function alignShippingOption(Cart $cart, bool $requiresDelivery): void
    {
        if ($cart->shippingAddress === null) {
            return;
        }

        $current = $cart->getShippingOption();

        if ($current !== null && $current->isPickup() !== $requiresDelivery) {
            return;
        }

        $option = $this->shippingManifest->getOptions($cart)
            ->first(fn (ShippingOption $option): bool => $option->isPickup() !== $requiresDelivery);

        if ($option !== null) {
            $cart->setShippingOption($option);

            return;
        }

        // No option fits, so clear it: the order cannot be placed until the
        // customer chooses again, rather than going out on the wrong one.
        $cart->shippingAddress->update(['shipping_option' => null]);
    }
}
