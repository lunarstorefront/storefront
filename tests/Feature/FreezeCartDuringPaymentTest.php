<?php

use Illuminate\Support\Facades\Route;
use Lunar\Core\Facades\CartSession;
use Lunar\Core\Models\Cart;
use Lunar\Core\Models\CartLine;
use Lunar\Core\Models\Channel;
use Lunar\Core\Models\Currency;
use Lunar\Core\Models\CustomerGroup;
use Lunar\Core\Models\Language;
use Lunar\Core\Models\Price;
use Lunar\Core\Models\Product;
use Lunar\Core\Models\ProductType;
use Lunar\Core\Models\ProductVariant;
use Lunar\Core\Models\Region;
use Lunar\Core\Models\TaxClass;
use Lunar\Core\Models\TaxZone;
use Lunar\Storefront\Actions\Cart\BuyNowCartInCheckoutPayment;
use Lunar\Storefront\Actions\Cart\CartNotInPayment;
use Lunar\Storefront\Contracts\CartPaymentGuard;
use Lunar\Storefront\RouteRegistrar;

beforeEach(function () {
    $language = Language::factory()->create(['default' => true]);
    $this->currency = Currency::factory()->create(['default' => true]);
    $this->channel = Channel::factory()->create(['default' => true]);
    CustomerGroup::factory()->create(['default' => true]);
    $this->taxClass = TaxClass::factory()->create(['default' => true]);
    $this->productType = ProductType::factory()->create();
    TaxZone::factory()->create(['default' => true]);

    Region::factory()->create([
        'default' => true,
        'channel_id' => $this->channel->id,
        'currency_id' => $this->currency->id,
        'language_id' => $language->id,
    ]);

    RouteRegistrar::register(['cart']);
    Route::getRoutes()->refreshNameLookups();
});

function freezeVariant(): ProductVariant
{
    $variant = ProductVariant::factory()
        ->for(Product::factory()->for(test()->productType))
        ->for(test()->taxClass)
        ->inStock(10)
        ->create(['sku' => 'FRZ-'.uniqid(), 'continue_selling' => false]);

    Price::factory()->create([
        'priceable_type' => $variant->getMorphClass(),
        'priceable_id' => $variant->id,
        'currency_id' => test()->currency->id,
        'price' => 1000,
    ]);

    return $variant;
}

/** The shopper's cart, in session, holding two of one variant. */
function freezeCartLine(): CartLine
{
    $cart = Cart::factory()->create([
        'channel_id' => test()->channel->id,
        'currency_id' => test()->currency->id,
        'coupon_code' => 'SAVE10',
    ]);

    CartSession::use($cart);
    $variant = freezeVariant();

    return CartLine::factory()->create([
        'cart_id' => $cart->id,
        'purchasable_type' => $variant->getMorphClass(),
        'purchasable_id' => $variant->id,
        'quantity' => 2,
    ]);
}

/** Report the given cart as mid-payment, as a checkout would while the customer pays. */
function paymentInProgressFor(Cart $cart): void
{
    app()->instance(CartPaymentGuard::class, new class($cart->id) implements CartPaymentGuard
    {
        public function __construct(private readonly int $cartId) {}

        public function inPayment(Cart $cart): bool
        {
            return $cart->id === $this->cartId;
        }
    });
}

/**
 * Each cart-mutating route: [method, route name and params, payload].
 *
 * @return array<string, Closure(CartLine): array{string, string, array<string, mixed>}>
 */
function cartMutatingRoutes(): array
{
    return [
        'update line' => fn (CartLine $line) => ['put', route('lunar.storefront.cart.lines.quantity', $line->public_id), ['quantity' => 5]],
        'delete line' => fn (CartLine $line) => ['delete', route('lunar.storefront.cart.lines.delete'), ['id' => $line->public_id]],
        'add line' => fn (CartLine $line) => ['post', route('lunar.storefront.cart.lines'), ['sku' => freezeVariant()->sku, 'quantity' => 1]],
        'apply discount' => fn (CartLine $line) => ['post', route('lunar.storefront.cart.discount'), ['coupon' => 'OTHER']],
        'remove discount' => fn (CartLine $line) => ['delete', route('lunar.storefront.cart.discount.delete'), []],
        'set fulfilment' => fn (CartLine $line) => ['put', route('lunar.storefront.cart.fulfilment'), ['fulfilment_method' => 'delivery']],
    ];
}

/** A snapshot of everything the routes could change. */
function cartState(Cart $cart): array
{
    $cart = $cart->fresh();

    return [
        'coupon_code' => $cart->coupon_code,
        'lines' => $cart->lines()->orderBy('id')->get(['id', 'purchasable_id', 'quantity'])->toArray(),
    ];
}

test('it refuses to change a cart while its payment is in progress', function (string $route) {
    $line = freezeCartLine();
    paymentInProgressFor($line->cart);
    $before = cartState($line->cart);

    [$method, $url, $payload] = cartMutatingRoutes()[$route]($line);

    $this->from('/basket')->{$method}($url, $payload)
        ->assertRedirect('/basket')
        ->assertSessionHasErrors(['cart' => "Your basket can't be changed while a payment is in progress. Finish or cancel the payment first."]);

    expect(cartState($line->cart))->toBe($before);
})->with(array_keys(cartMutatingRoutes()));

test('it answers a json request with a conflict while the payment is in progress', function (string $route) {
    $line = freezeCartLine();
    paymentInProgressFor($line->cart);
    $before = cartState($line->cart);

    [$method, $url, $payload] = cartMutatingRoutes()[$route]($line);

    $this->{$method.'Json'}($url, $payload)
        ->assertStatus(409)
        ->assertExactJson(['message' => "Your basket can't be changed while a payment is in progress. Finish or cancel the payment first."]);

    expect(cartState($line->cart))->toBe($before);
})->with(array_keys(cartMutatingRoutes()));

test('it lets a cart with no payment in progress change', function (string $route) {
    $line = freezeCartLine();

    [$method, $url, $payload] = cartMutatingRoutes()[$route]($line);

    $this->{$method}($url, $payload)->assertSessionDoesntHaveErrors('cart');
})->with(array_keys(cartMutatingRoutes()));

test('it lets the shopper change their cart while another cart is mid-payment', function () {
    paymentInProgressFor(Cart::factory()->create([
        'channel_id' => test()->channel->id,
        'currency_id' => test()->currency->id,
    ]));
    $line = freezeCartLine();

    $this->put(route('lunar.storefront.cart.lines.quantity', $line->public_id), ['quantity' => 5])
        ->assertSessionHasNoErrors();

    expect($line->fresh()->quantity)->toBe(5);
});

test('it applies the changes once no payment is in progress', function () {
    $line = freezeCartLine();

    $this->put(route('lunar.storefront.cart.lines.quantity', $line->public_id), ['quantity' => 5])
        ->assertSessionHasNoErrors();
    expect($line->fresh()->quantity)->toBe(5);

    $this->delete(route('lunar.storefront.cart.discount.delete'))->assertSessionHasNoErrors();
    expect($line->cart->fresh()->coupon_code)->toBeNull();

    $this->delete(route('lunar.storefront.cart.lines.delete'), ['id' => $line->public_id])
        ->assertSessionHasNoErrors();
    expect($line->fresh())->toBeNull();
});

test('it reports no cart in payment without a checkout to ask', function () {
    $line = freezeCartLine();

    expect(app(CartPaymentGuard::class)->inPayment($line->cart))->toBeFalse();
});

test('it keeps a buy now cart in use exactly while the cart payment guard says it is mid-payment', function () {
    $cart = freezeCartLine()->cart;

    paymentInProgressFor($cart);
    expect(app(BuyNowCartInCheckoutPayment::class)->inUse($cart))->toBeTrue();

    app()->instance(CartPaymentGuard::class, new CartNotInPayment);
    expect(app(BuyNowCartInCheckoutPayment::class)->inUse($cart))->toBeFalse();
});
