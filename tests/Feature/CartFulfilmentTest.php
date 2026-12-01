<?php

use Illuminate\Support\Facades\Route;
use Lunar\Core\Contracts\Actions\Carts\SetsShippingOption;
use Lunar\Core\DataObjects\PriceValue;
use Lunar\Core\DataTypes\ShippingOption;
use Lunar\Core\Facades\CartSession;
use Lunar\Core\Facades\ShippingManifest;
use Lunar\Core\Models\Cart;
use Lunar\Core\Models\CartLine;
use Lunar\Core\Models\Channel;
use Lunar\Core\Models\Country;
use Lunar\Core\Models\Currency;
use Lunar\Core\Models\CustomerGroup;
use Lunar\Core\Models\Language;
use Lunar\Core\Models\Location;
use Lunar\Core\Models\Price;
use Lunar\Core\Models\Product;
use Lunar\Core\Models\ProductType;
use Lunar\Core\Models\ProductVariant;
use Lunar\Core\Models\TaxClass;
use Lunar\Core\Models\TaxZone;
use Lunar\Core\Modifiers\ShippingModifier;
use Lunar\Core\Modifiers\ShippingModifiers;
use Lunar\Storefront\Actions\Cart\SetCartFulfilment;
use Lunar\Storefront\Data\Cart as CartData;
use Lunar\Storefront\RouteRegistrar;

/**
 * Stands in for a shipping package: one courier option and one collection
 * option from the default pickup location.
 */
class FulfilmentTestShippingModifier extends ShippingModifier
{
    public function handle(Cart $cart, Closure $next)
    {
        $option = fn (string $name, int $price, ?Location $location) => new ShippingOption(
            name: $name,
            description: $name,
            identifier: strtoupper(str_replace(' ', '_', $name)),
            price: new PriceValue($price, $cart->currency),
            taxClass: TaxClass::getDefault(),
            pickupLocation: $location,
        );

        ShippingManifest::addOption($option('Next day', 1500, null));

        if ($location = Location::defaultPickup()) {
            ShippingManifest::addOption($option('Collection', 0, $location));
        }

        return $next($cart);
    }
}

beforeEach(function () {
    Language::factory()->create(['default' => true]);
    $this->currency = Currency::factory()->create(['default' => true]);
    $this->channel = Channel::factory()->create(['default' => true]);
    CustomerGroup::factory()->create(['default' => true]);
    $this->taxClass = TaxClass::factory()->create(['default' => true]);
    TaxZone::factory()->create(['default' => true]);
    $this->country = Country::factory()->create(['iso2' => 'GB']);

    app(ShippingModifiers::class)->add(FulfilmentTestShippingModifier::class);

    RouteRegistrar::register(['cart']);
    Route::getRoutes()->refreshNameLookups();
});

function fulfilmentCart(bool $withAddress = true): Cart
{
    $variant = ProductVariant::factory()
        ->for(Product::factory()->for(ProductType::factory()))
        ->for(test()->taxClass)
        ->create(['continue_selling' => true, 'shippable' => true]);

    Price::factory()->create([
        'priceable_type' => $variant->getMorphClass(),
        'priceable_id' => $variant->id,
        'currency_id' => test()->currency->id,
        'price' => 1000,
    ]);

    $cart = Cart::factory()->create([
        'channel_id' => test()->channel->id,
        'currency_id' => test()->currency->id,
    ]);

    CartLine::factory()->create([
        'cart_id' => $cart->id,
        'purchasable_type' => $variant->getMorphClass(),
        'purchasable_id' => $variant->id,
        'quantity' => 1,
    ]);

    if ($withAddress) {
        $cart->setShippingAddress(['postcode' => 'DA1 1AA', 'country_id' => test()->country->id]);
    }

    CartSession::use($cart);

    return $cart->refresh();
}

function branch(string $handle, bool $acceptsPickup = true, array $attributes = []): Location
{
    return Location::factory()->create(['handle' => $handle, 'name' => ucfirst($handle), 'accepts_pickup' => $acceptsPickup, ...$attributes]);
}

it('collects from the chosen location on the collection option', function () {
    branch('london');
    $dartford = branch('dartford');
    $cart = fulfilmentCart();

    $this->put(route('lunar.storefront.cart.fulfilment'), [
        'fulfilment_method' => 'pickup',
        'pickup_location' => $dartford->public_id,
    ])->assertRedirect();

    $cart->refresh();

    expect($cart->fulfilment_method)->toBe('pickup')
        ->and($cart->pickup_location_id)->toBe($dartford->id)
        ->and($cart->getShippingOption()?->isPickup())->toBeTrue();
});

it('chooses the only location customers can collect from', function () {
    $only = branch('london');
    branch('warehouse', acceptsPickup: false);
    $cart = fulfilmentCart();

    $this->put(route('lunar.storefront.cart.fulfilment'), ['fulfilment_method' => 'pickup'])->assertRedirect();

    expect($cart->refresh()->pickup_location_id)->toBe($only->id);
});

it('leaves the location unchosen when there are several to choose from', function () {
    branch('london');
    branch('dartford');
    $cart = fulfilmentCart();

    $this->put(route('lunar.storefront.cart.fulfilment'), ['fulfilment_method' => 'pickup'])->assertRedirect();

    expect($cart->refresh()->fulfilment_method)->toBe('pickup')
        ->and($cart->pickup_location_id)->toBeNull();
});

it('records the choice before the cart has a delivery address and aligns the option once it does', function () {
    $london = branch('london');
    $cart = fulfilmentCart(withAddress: false);

    $this->put(route('lunar.storefront.cart.fulfilment'), ['fulfilment_method' => 'pickup', 'pickup_location' => $london->public_id])
        ->assertRedirect();

    expect($cart->refresh()->pickup_location_id)->toBe($london->id)
        ->and($cart->shippingAddress)->toBeNull();
});

it('switches back to delivery, forgetting the location and leaving the collection option', function () {
    $london = branch('london');
    $cart = fulfilmentCart();
    $this->put(route('lunar.storefront.cart.fulfilment'), ['fulfilment_method' => 'pickup', 'pickup_location' => $london->public_id]);

    $this->put(route('lunar.storefront.cart.fulfilment'), ['fulfilment_method' => 'shipping'])->assertRedirect();

    $cart->refresh();

    expect($cart->fulfilment_method)->toBe('shipping')
        ->and($cart->pickup_location_id)->toBeNull()
        ->and($cart->getShippingOption()?->getName())->toBe('Next day');
});

it('keeps the previous method and location when aligning the shipping option fails', function () {
    $london = branch('london');
    $cart = fulfilmentCart();

    app()->bind(SetsShippingOption::class, fn () => new class implements SetsShippingOption
    {
        public function execute(Cart $cart, ShippingOption $shippingOption): void
        {
            throw new RuntimeException('Shipping option write failed.');
        }
    });

    expect(fn () => app(SetCartFulfilment::class)->set($cart, 'pickup', $london))
        ->toThrow(RuntimeException::class, 'Shipping option write failed.');

    $cart->refresh();

    expect($cart->fulfilment_method)->toBeNull()
        ->and($cart->pickup_location_id)->toBeNull();
});

it('refuses a location customers cannot collect from', function () {
    $warehouse = branch('warehouse', acceptsPickup: false);
    $cart = fulfilmentCart();

    $this->put(route('lunar.storefront.cart.fulfilment'), ['fulfilment_method' => 'pickup', 'pickup_location' => $warehouse->public_id])
        ->assertSessionHasErrors('pickup_location');

    expect($cart->refresh()->fulfilment_method)->toBeNull();
});

it('refuses a fulfilment method the store does not offer', function () {
    fulfilmentCart();

    $this->put(route('lunar.storefront.cart.fulfilment'), ['fulfilment_method' => 'teleport'])
        ->assertSessionHasErrors('fulfilment_method');
});

it('refuses pickup when no location accepts it', function () {
    fulfilmentCart();

    $this->put(route('lunar.storefront.cart.fulfilment'), ['fulfilment_method' => 'pickup'])
        ->assertSessionHasErrors('fulfilment_method');
});

it('carries the fulfilment choice and the location on the cart data', function () {
    $london = branch('london', attributes: [
        'line_one' => '1 Trade Road',
        'postcode' => 'SE1 1AA',
        'contact_phone' => '020 7000 0000',
        'meta' => ['latitude' => 51.5, 'longitude' => '-0.1'],
    ]);
    $cart = fulfilmentCart();
    $this->put(route('lunar.storefront.cart.fulfilment'), ['fulfilment_method' => 'pickup', 'pickup_location' => $london->public_id]);

    $data = CartData::from($cart->refresh()->calculate()->load('pickupLocation'))->toArray();

    expect($data['fulfilmentMethod'])->toBe('pickup')
        ->and($data['pickupLocation'])->toMatchArray([
            'id' => $london->public_id,
            'handle' => 'london',
            'lineOne' => '1 Trade Road',
            'postcode' => 'SE1 1AA',
            'contactPhone' => '020 7000 0000',
            'latitude' => 51.5,
            'longitude' => -0.1,
        ]);
});

it('leaves coordinates out when the location has none', function () {
    $london = branch('london', attributes: ['meta' => ['latitude' => 51.5]]);
    $cart = fulfilmentCart();
    $this->put(route('lunar.storefront.cart.fulfilment'), ['fulfilment_method' => 'pickup', 'pickup_location' => $london->public_id]);

    $data = CartData::from($cart->refresh()->calculate()->load('pickupLocation'))->toArray();

    expect($data['pickupLocation']['latitude'])->toBeNull()
        ->and($data['pickupLocation']['longitude'])->toBeNull();
});
