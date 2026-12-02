<?php

namespace Lunar\Storefront\Data;

use Lunar\Core\Models\Location;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A Lunar location customers can collect from. Lunar keeps no coordinates on
 * a location, so a host that wants distances stores them in the location's
 * meta under `latitude` and `longitude`.
 */
#[TypeScript]
class PickupLocation extends Data
{
    public function __construct(
        public string $id,
        public string $handle,
        public string $name,
        public ?string $lineOne,
        public ?string $lineTwo,
        public ?string $lineThree,
        public ?string $city,
        public ?string $state,
        public ?string $postcode,
        public ?string $contactPhone,
        public ?float $latitude,
        public ?float $longitude,
    ) {}

    public static function fromModel(Location $location): self
    {
        $meta = (array) ($location->meta ?? []);
        $latitude = $meta['latitude'] ?? null;
        $longitude = $meta['longitude'] ?? null;
        $hasCoordinates = is_numeric($latitude) && is_numeric($longitude);

        return new self(
            id: $location->public_id,
            handle: $location->handle,
            name: $location->name,
            lineOne: $location->line_one,
            lineTwo: $location->line_two,
            lineThree: $location->line_three,
            city: $location->city,
            state: $location->state,
            postcode: $location->postcode,
            contactPhone: $location->contact_phone,
            latitude: $hasCoordinates ? (float) $latitude : null,
            longitude: $hasCoordinates ? (float) $longitude : null,
        );
    }
}
