<?php

namespace App\Filament\Forms\Components;

use App\Services\Geocoding\GeocodingUnavailableException;
use App\Services\Geocoding\NominatimGeocoder;
use App\Support\PhilippineBounds;
use Closure;
use Filament\Facades\Filament;
use Filament\Forms\Components\Field;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Components\Attributes\ExposedLivewireMethod;
use Livewire\Attributes\Renderless;

/**
 * R3.6 — Leaflet/OpenStreetMap pin picker with an address search.
 *
 * The field's own state is the latitude; the longitude and the address live in
 * sibling fields (declared by the schema) that this component reads and writes
 * through the page's Livewire state. Searching and reverse lookup go through
 * the server (NominatimGeocoder) so the User-Agent, caching, and rate limits
 * are ours to control. A failed or empty search never blocks saving: the pin
 * can always be placed by hand and the address typed.
 */
class LocationPicker extends Field
{
    protected string $view = 'filament.forms.components.location-picker';

    protected string $longitudeField = 'longitude';

    protected string $addressField = 'complete_address';

    /** A sibling field the address prefill also fills with the address up to its first comma, or null for none. */
    protected ?string $nameField = null;

    /** Ormoc City centre, used until a pin exists. */
    protected float $defaultLatitude = 11.0059;

    protected float $defaultLongitude = 124.6075;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
            $longitude = $get($this->longitudeField);

            if (! is_numeric($value) || ! is_numeric($longitude)) {
                $fail('Place the pin on the map.');

                return;
            }

            if (! PhilippineBounds::contains((float) $value, (float) $longitude)) {
                $fail('The pin must be inside the Philippines.');
            }
        });
    }

    public function longitudeField(string $name): static
    {
        $this->longitudeField = $name;

        return $this;
    }

    public function addressField(string $name): static
    {
        $this->addressField = $name;

        return $this;
    }

    /**
     * The field that starts as the address up to its first comma (a drive's venue name), whenever the address is prefilled.
     * It is left alone once staff have typed their own.
     */
    public function nameField(string $name): static
    {
        $this->nameField = $name;

        return $this;
    }

    public function getLongitudeStatePath(): string
    {
        return $this->getContainer()->getStatePath().'.'.$this->longitudeField;
    }

    public function getAddressStatePath(): string
    {
        return $this->getContainer()->getStatePath().'.'.$this->addressField;
    }

    public function getNameStatePath(): ?string
    {
        return $this->nameField === null ? null : $this->getContainer()->getStatePath().'.'.$this->nameField;
    }

    public function getDefaultLatitude(): float
    {
        return $this->defaultLatitude;
    }

    public function getDefaultLongitude(): float
    {
        return $this->defaultLongitude;
    }

    /**
     * Address search. Called only on an explicit submit, never per keystroke.
     *
     * @return array{results?: list<array{label: string, lat: float, lng: float}>, error?: string}
     */
    #[ExposedLivewireMethod]
    #[Renderless]
    public function search(string $query): array
    {
        try {
            return ['results' => app(NominatimGeocoder::class)->search($query, Filament::auth()->id())];
        } catch (GeocodingUnavailableException $e) {
            return ['error' => $e->getMessage()];
        }
    }

    /**
     * Reverse lookup for a dropped pin, used to prefill the address.
     *
     * @return array{label?: string|null, error?: string}
     */
    #[ExposedLivewireMethod]
    #[Renderless]
    public function reverse(float $lat, float $lng): array
    {
        if (! PhilippineBounds::contains($lat, $lng)) {
            return ['label' => null];
        }

        try {
            return ['label' => app(NominatimGeocoder::class)->reverse($lat, $lng, Filament::auth()->id())];
        } catch (GeocodingUnavailableException $e) {
            return ['error' => $e->getMessage()];
        }
    }
}
