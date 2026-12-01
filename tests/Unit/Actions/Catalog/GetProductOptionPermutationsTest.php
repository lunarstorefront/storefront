<?php

use Lunar\Core\FieldTypes\Text;
use Lunar\Core\Models\Channel;
use Lunar\Core\Models\Currency;
use Lunar\Core\Models\CustomerGroup;
use Lunar\Core\Models\Language;
use Lunar\Core\Models\Price;
use Lunar\Core\Models\Product;
use Lunar\Core\Models\ProductOption;
use Lunar\Core\Models\ProductOptionValue;
use Lunar\Core\Models\ProductType;
use Lunar\Core\Models\ProductVariant;
use Lunar\Core\Models\Region;
use Lunar\Core\Models\TaxClass;
use Lunar\Storefront\Actions\Catalog\GetProductOptionPermutations;
use Lunar\Storefront\Actions\Catalog\GetProductOptions;
use Lunar\Storefront\Actions\Catalog\GetProductVariantByProvidedOptions;
use Lunar\Storefront\Data\ProductOptionPermutation;

beforeEach(function () {
    $language = Language::factory()->create(['default' => true]);
    $currency = Currency::factory()->create(['default' => true]);
    $channel = Channel::factory()->create(['default' => true]);
    CustomerGroup::factory()->create(['default' => true]);

    Region::factory()->create([
        'default' => true,
        'channel_id' => $channel->id,
        'currency_id' => $currency->id,
        'language_id' => $language->id,
    ]);
});

test('it returns empty collection when no options', function () {
    $productType = ProductType::factory()->create();
    $product = Product::factory()->for($productType)->create();

    $action = new GetProductOptionPermutations;
    $permutations = $action->get(collect(), $product);

    expect($permutations)->toBeEmpty();
});

test('it generates permutations for single option', function () {
    $productType = ProductType::factory()->create();
    $taxClass = TaxClass::factory()->create();
    $product = Product::factory()->for($productType)->create();

    $colorOption = ProductOption::factory()->create([
        'name' => collect(['en' => new Text('Color')]),
    ]);

    $red = ProductOptionValue::factory()
        ->for($colorOption, 'option')
        ->create(['name' => collect(['en' => new Text('Red')])]);

    $blue = ProductOptionValue::factory()
        ->for($colorOption, 'option')
        ->create(['name' => collect(['en' => new Text('Blue')])]);

    $variantRed = ProductVariant::factory()
        ->for($product)
        ->for($taxClass)
        ->inStock(10)->create();
    $variantRed->values()->attach($red);

    $variantBlue = ProductVariant::factory()
        ->for($product)
        ->for($taxClass)
        ->inStock(5)->create();
    $variantBlue->values()->attach($blue);

    $product->productOptions()->attach($colorOption, ['position' => 1]);

    $options = (new GetProductOptions)->get($product);
    $action = new GetProductOptionPermutations;
    $permutations = $action->get($options, $product);

    // 2 colors = 2 permutations
    expect($permutations)->toHaveCount(2)
        ->and($permutations->first())->toBeInstanceOf(ProductOptionPermutation::class);
});

test('it generates cartesian product for multiple options', function () {
    $productType = ProductType::factory()->create();
    $taxClass = TaxClass::factory()->create();
    $product = Product::factory()->for($productType)->create();

    $colorOption = ProductOption::factory()->create([
        'name' => collect(['en' => new Text('Color')]),
    ]);
    $sizeOption = ProductOption::factory()->create([
        'name' => collect(['en' => new Text('Size')]),
    ]);

    $red = ProductOptionValue::factory()
        ->for($colorOption, 'option')
        ->create(['name' => collect(['en' => new Text('Red')])]);
    $blue = ProductOptionValue::factory()
        ->for($colorOption, 'option')
        ->create(['name' => collect(['en' => new Text('Blue')])]);

    $small = ProductOptionValue::factory()
        ->for($sizeOption, 'option')
        ->create(['name' => collect(['en' => new Text('Small')])]);
    $large = ProductOptionValue::factory()
        ->for($sizeOption, 'option')
        ->create(['name' => collect(['en' => new Text('Large')])]);

    // Create all 4 variant combinations
    foreach ([$red, $blue] as $color) {
        foreach ([$small, $large] as $size) {
            $variant = ProductVariant::factory()
                ->for($product)
                ->for($taxClass)
                ->inStock(10)->create();
            $variant->values()->attach([$color->id, $size->id]);
        }
    }

    $product->productOptions()->attach([
        $colorOption->id => ['position' => 1],
        $sizeOption->id => ['position' => 2],
    ]);

    $options = (new GetProductOptions)->get($product);
    $action = new GetProductOptionPermutations;
    $permutations = $action->get($options, $product);

    // 2 colors x 2 sizes = 4 permutations
    expect($permutations)->toHaveCount(4);
});

test('it indicates which permutations have variants', function () {
    $productType = ProductType::factory()->create();
    $taxClass = TaxClass::factory()->create();
    $product = Product::factory()->for($productType)->create();

    $colorOption = ProductOption::factory()->create([
        'name' => collect(['en' => new Text('Color')]),
    ]);
    $sizeOption = ProductOption::factory()->create([
        'name' => collect(['en' => new Text('Size')]),
    ]);

    $red = ProductOptionValue::factory()
        ->for($colorOption, 'option')
        ->create(['name' => collect(['en' => new Text('Red')])]);
    $blue = ProductOptionValue::factory()
        ->for($colorOption, 'option')
        ->create(['name' => collect(['en' => new Text('Blue')])]);

    $small = ProductOptionValue::factory()
        ->for($sizeOption, 'option')
        ->create(['name' => collect(['en' => new Text('Small')])]);

    // Only create Red+Small variant (not Blue+Small)
    $variant = ProductVariant::factory()
        ->for($product)
        ->for($taxClass)
        ->inStock(10)->create();
    $variant->values()->attach([$red->id, $small->id]);

    // Also attach blue to a variant so it shows up in options
    $variantBlue = ProductVariant::factory()
        ->for($product)
        ->for($taxClass)
        ->inStock(0)->create();
    $variantBlue->values()->attach([$blue->id, $small->id]);

    $product->productOptions()->attach([
        $colorOption->id => ['position' => 1],
        $sizeOption->id => ['position' => 2],
    ]);

    $options = (new GetProductOptions)->get($product);
    $action = new GetProductOptionPermutations;
    $permutations = $action->get($options, $product);

    // Both permutations should exist
    expect($permutations)->toHaveCount(2);

    // Find each permutation
    $redSmall = $permutations->first(fn ($p) => in_array($red->public_id, array_values($p->values), true));
    $blueSmall = $permutations->first(fn ($p) => in_array($blue->public_id, array_values($p->values), true));

    expect($redSmall->hasVariant)->toBeTrue()
        ->and($redSmall->stock)->toBe(10)
        ->and($blueSmall->hasVariant)->toBeTrue()
        ->and($blueSmall->stock)->toBe(0);
});

test('permutation includes hash for variant lookup', function () {
    $productType = ProductType::factory()->create();
    $taxClass = TaxClass::factory()->create();
    $product = Product::factory()->for($productType)->create();

    $colorOption = ProductOption::factory()->create([
        'name' => collect(['en' => new Text('Color')]),
    ]);

    $red = ProductOptionValue::factory()
        ->for($colorOption, 'option')
        ->create(['name' => collect(['en' => new Text('Red')])]);

    $variant = ProductVariant::factory()
        ->for($product)
        ->for($taxClass)
        ->create();
    $variant->values()->attach($red);

    $product->productOptions()->attach($colorOption, ['position' => 1]);

    $options = (new GetProductOptions)->get($product);
    $action = new GetProductOptionPermutations;
    $permutations = $action->get($options, $product);

    $permutation = $permutations->first();

    expect($permutation->hash)
        ->toBeString()
        ->not->toBeEmpty();
});

test('a permutation names options and values by their public ids, and its hash finds the variant', function () {
    $productType = ProductType::factory()->create();
    $taxClass = TaxClass::factory()->create();
    $product = Product::factory()->for($productType)->create();

    $colorOption = ProductOption::factory()->create([
        'name' => collect(['en' => new Text('Color')]),
    ]);

    $red = ProductOptionValue::factory()
        ->for($colorOption, 'option')
        ->create(['name' => collect(['en' => new Text('Red')])]);

    $variant = ProductVariant::factory()
        ->for($product)
        ->for($taxClass)
        ->create();
    $variant->values()->attach($red);

    $product->productOptions()->attach($colorOption, ['position' => 1]);

    $permutation = (new GetProductOptionPermutations)
        ->get((new GetProductOptions)->get($product), $product)
        ->sole();

    expect($permutation->values)->toBe([$colorOption->public_id => $red->public_id])
        ->and((new GetProductVariantByProvidedOptions)->get($product, $permutation->hash)?->is($variant))->toBeTrue();
});

test('permutation includes value names for display', function () {
    $productType = ProductType::factory()->create();
    $taxClass = TaxClass::factory()->create();
    $product = Product::factory()->for($productType)->create();

    $colorOption = ProductOption::factory()->create([
        'name' => collect(['en' => new Text('Color')]),
    ]);

    $red = ProductOptionValue::factory()
        ->for($colorOption, 'option')
        ->create(['name' => collect(['en' => new Text('Red')])]);

    $variant = ProductVariant::factory()
        ->for($product)
        ->for($taxClass)
        ->create();
    $variant->values()->attach($red);

    $product->productOptions()->attach($colorOption, ['position' => 1]);

    $options = (new GetProductOptions)->get($product);
    $action = new GetProductOptionPermutations;
    $permutations = $action->get($options, $product);

    $permutation = $permutations->first();

    expect($permutation->valueNames)
        ->toBeArray()
        ->not->toBeEmpty();
});

test('it detects backorder availability', function () {
    $productType = ProductType::factory()->create();
    $taxClass = TaxClass::factory()->create();
    $product = Product::factory()->for($productType)->create();

    $colorOption = ProductOption::factory()->create([
        'name' => collect(['en' => new Text('Color')]),
    ]);

    $red = ProductOptionValue::factory()
        ->for($colorOption, 'option')
        ->create(['name' => collect(['en' => new Text('Red')])]);

    $blue = ProductOptionValue::factory()
        ->for($colorOption, 'option')
        ->create(['name' => collect(['en' => new Text('Blue')])]);

    // Red variant: only sellable from stock
    $variantRed = ProductVariant::factory()
        ->for($product)
        ->for($taxClass)
        ->create(['continue_selling' => false]);
    $variantRed->values()->attach($red);

    // Blue variant: always purchasable (backorder)
    $variantBlue = ProductVariant::factory()
        ->for($product)
        ->for($taxClass)
        ->create(['continue_selling' => true]);
    $variantBlue->values()->attach($blue);

    $product->productOptions()->attach($colorOption, ['position' => 1]);

    $options = (new GetProductOptions)->get($product);
    $action = new GetProductOptionPermutations;
    $permutations = $action->get($options, $product);

    $redPerm = $permutations->first(fn ($p) => in_array($red->public_id, array_values($p->values), true));
    $bluePerm = $permutations->first(fn ($p) => in_array($blue->public_id, array_values($p->values), true));

    expect($redPerm->backorder)->toBeFalse()
        ->and($bluePerm->backorder)->toBeTrue();
});

test('it prices each permutation only when asked to', function () {
    $product = Product::factory()->for(ProductType::factory()->create())->create();
    $taxClass = TaxClass::factory()->create(['default' => true]);
    $option = ProductOption::factory()->create(['name' => collect(['en' => new Text('Edition')])]);
    $product->productOptions()->attach($option, ['position' => 1]);

    foreach (['Standard' => 799, 'Deluxe' => 1299] as $name => $amount) {
        $value = ProductOptionValue::factory()
            ->for($option, 'option')
            ->create(['name' => collect(['en' => new Text($name)])]);
        $variant = ProductVariant::factory()->for($product)->for($taxClass)->inStock(10)->create();
        $variant->values()->attach($value);
        Price::factory()->create([
            'priceable_type' => $variant->getMorphClass(),
            'priceable_id' => $variant->id,
            'currency_id' => Currency::query()->where('default', true)->value('id'),
            'price' => $amount,
            'min_quantity' => 1,
        ]);
    }

    $options = (new GetProductOptions)->get($product);
    $plain = (new GetProductOptionPermutations)->get($options, $product);
    $priced = (new GetProductOptionPermutations)->get($options, $product, withPrices: true);

    expect($plain->pluck('price')->filter())->toBeEmpty()
        ->and($priced->map(fn ($permutation) => [$permutation->valueNames['Edition'], $permutation->price->exclTax])->all())
        ->toBe([['Standard', 799], ['Deluxe', 1299]]);
});

test('it counts incoming stock as backorder only when the variant sells against it', function () {
    $taxClass = TaxClass::factory()->create();
    $product = Product::factory()->for(ProductType::factory())->create();
    $sizeOption = ProductOption::factory()->create(['name' => collect(['en' => new Text('Size')])]);

    $variants = collect([
        'Small' => ['sell_against_incoming' => true, 'stock_incoming' => 4],
        'Medium' => ['sell_against_incoming' => false, 'stock_incoming' => 4],
        'Large' => ['sell_against_incoming' => true, 'stock_incoming' => 0],
    ])->map(function (array $selling, string $name) use ($product, $taxClass, $sizeOption) {
        $value = ProductOptionValue::factory()->for($sizeOption, 'option')->create(['name' => collect(['en' => new Text($name)])]);
        ProductVariant::factory()->for($product)->for($taxClass)
            ->create(['continue_selling' => false, 'stock_available' => 0, ...$selling])
            ->values()->attach($value);

        return $value;
    });

    $product->productOptions()->attach($sizeOption, ['position' => 1]);

    $permutations = (new GetProductOptionPermutations)->get((new GetProductOptions)->get($product), $product);
    $backorderFor = fn (ProductOptionValue $value): bool => $permutations
        ->first(fn ($p) => in_array($value->public_id, array_values($p->values), true))
        ->backorder;

    expect($backorderFor($variants['Small']))->toBeTrue()
        ->and($backorderFor($variants['Medium']))->toBeFalse()
        ->and($backorderFor($variants['Large']))->toBeFalse();
});
