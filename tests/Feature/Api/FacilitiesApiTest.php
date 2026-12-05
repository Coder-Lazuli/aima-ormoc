<?php

use App\Enums\BloodComponent;
use App\Enums\BloodUnitStatus;
use App\Models\BloodUnit;
use App\Models\BsfContact;
use App\Models\BsfScarcitySetting;
use App\Models\BsfScarcityThreshold;
use App\Models\BsfVerified;
use Illuminate\Support\Str;

/*
| R5.4 through the API: the facility directory with each facility's live scarcity, read through the public pages' own
| `PublicFacilityRead` and `ScarcityLabel`, so the app and the web never disagree about which facilities are listed, what
| they publish or when a shortage is shown. Only the O+ whole blood combination is configured in these fixtures, so a
| test says exactly what that one combination does.
*/

/** @return BsfVerified A facility with one scarcity combination (O+ whole blood) configured. */
function facilitiesApiFacility(string $name = 'Ormoc City Blood Bank', string $kind = 'BLOOD_BANK', string $status = 'ACTIVE', int $threshold = 5): BsfVerified
{
    $factory = BsfVerified::factory()->state([
        'display_name' => $name,
        'slug' => Str::slug($name).'-'.Str::lower(Str::random(6)),
        'complete_address' => 'Brgy. Ipil, Ormoc City, Leyte',
        'latitude' => 11.0059,
        'longitude' => 124.6075,
    ]);
    $factory = match ($status) {
        'SUSPENDED' => $factory->suspended(),
        'DECOMMISSIONED' => $factory->decommissioned(),
        default => $factory,
    };
    $facility = ($kind === 'BLOOD_STATION' ? $factory->bloodStation() : $factory->bloodBank())->create();

    BsfScarcityThreshold::create([
        'bsf_verified_id' => $facility->getKey(),
        'type' => 'O',
        'rh_factor' => 'POSITIVE',
        'component' => BloodComponent::WholeBlood->value,
        'threshold' => $threshold,
        'updated_by' => null,
        'updated_at' => now(),
    ]);

    return $facility->fresh();
}

function facilitiesApiSettings(BsfVerified $facility, bool $publicQuantity, bool $alerts = true): void
{
    BsfScarcitySetting::query()->updateOrCreate(['bsf_verified_id' => $facility->getKey()], [
        'is_quantity_public_view' => $publicQuantity,
        'public_alerts_whole_blood' => $alerts,
        'public_alerts_packed_rbc' => true,
        'public_alerts_platelets' => true,
        'public_alerts_fresh_frozen_plasma' => true,
        'updated_at' => now(),
    ]);
}

function facilitiesApiUnits(BsfVerified $facility, int $count): void
{
    for ($i = 0; $i < $count; $i++) {
        BloodUnit::factory()->create([
            'kept_by_verified_bsf' => $facility->getKey(),
            'source_bsf_id' => $facility->bsf_id,
            'type' => 'O',
            'rh_factor' => 'POSITIVE',
            'component' => 'WHOLE_BLOOD',
            'status' => BloodUnitStatus::Stored->value,
            'request_unit_id' => null,
        ]);
    }
}

/** The O+ whole blood row of one facility in the list, or null when it shows none. */
function facilitiesApiRow(string $slug): ?array
{
    $facility = collect(test()->getJson('/api/v1/facilities')->assertOk()->json('data'))->firstWhere('slug', $slug);
    $label = BsfScarcityThreshold::combinationLabelFor('O', 'POSITIVE', 'WHOLE_BLOOD');

    return collect($facility['scarcity'])->firstWhere('label', $label);
}

it('lists the active facilities without a sign-in, and not a suspended or decommissioned one (R5.4)', function (): void {
    facilitiesApiFacility('Listed Bank');
    facilitiesApiFacility('Suspended Bank', status: 'SUSPENDED');
    facilitiesApiFacility('Decommissioned Bank', status: 'DECOMMISSIONED');

    $names = collect($this->getJson('/api/v1/facilities')->assertOk()->json('data'))->pluck('name')->all();

    expect($names)->toBe(['Listed Bank']);
});

it('says whether a facility takes donations, so a donor is not sent to give blood at a blood station (R3.1)', function (): void {
    facilitiesApiFacility('The Bank');
    facilitiesApiFacility('The Station', kind: 'BLOOD_STATION');

    $facilities = collect($this->getJson('/api/v1/facilities')->assertOk()->json('data'))->keyBy('name');

    expect($facilities['The Bank']['accepts_donations'])->toBeTrue()
        ->and($facilities['The Station']['accepts_donations'])->toBeFalse();
});

it('returns the uploaded logo URL for a facility, or null when it has no logo (R3.1)', function (?string $logo, ?string $expectedPath): void {
    $expected = $expectedPath === null ? null : asset($expectedPath);
    $facility = facilitiesApiFacility();
    $facility->forceFill(['logo_img' => $logo])->saveQuietly();

    $this->getJson('/api/v1/facilities')
        ->assertOk()
        ->assertJsonStructure(['data' => [['logo_url']]])
        ->assertJsonPath('data.0.logo_url', $expected);
})->with([
    'uploaded logo' => ['bsf/logos/facility.png', 'storage/bsf/logos/facility.png'],
    'no upload' => [null, null],
]);

it('always shows the count at or below the threshold, with the critical wording (R5.4-EX1)', function (int $available, int $threshold): void {
    $facility = facilitiesApiFacility(threshold: $threshold);
    facilitiesApiSettings($facility, publicQuantity: false);
    facilitiesApiUnits($facility, $available);

    $row = facilitiesApiRow($facility->slug);

    expect($row['text'])->toBe("Critical low supply — {$available} units left")
        ->and($row['critical'])->toBeTrue()
        ->and($row['alert'])->toBeTrue();
})->with([
    'a stockout' => [0, 0],
    'zero against a threshold' => [0, 4],
    'exactly at the threshold' => [4, 4],
    'below the threshold' => [3, 4],
]);

it('shows nothing above the threshold unless the facility opted in to showing the figure (R5.4-EX2)', function (): void {
    $facility = facilitiesApiFacility(threshold: 2);
    facilitiesApiSettings($facility, publicQuantity: false);
    facilitiesApiUnits($facility, 9);

    expect(facilitiesApiRow($facility->slug))->toBeNull();
});

it('shows the count above the threshold, as stock and not as a need, when the facility shows its figures (R5.4-EX2, B188)', function (): void {
    $facility = facilitiesApiFacility(threshold: 2);
    facilitiesApiSettings($facility, publicQuantity: true);
    facilitiesApiUnits($facility, 9);

    $row = facilitiesApiRow($facility->slug);

    expect($row['text'])->toBe('9 units available')
        ->and($row['critical'])->toBeFalse()
        ->and($row['alert'])->toBeFalse();
});

it('with alerts off, shows the stock only when the facility shows its figures, and as stock, not as a need (R5.4)', function (): void {
    $public = facilitiesApiFacility('Public Stock Bank', threshold: 2);
    facilitiesApiSettings($public, publicQuantity: true, alerts: false);
    facilitiesApiUnits($public, 7);

    $private = facilitiesApiFacility('Private Stock Bank', threshold: 2);
    facilitiesApiSettings($private, publicQuantity: false, alerts: false);
    facilitiesApiUnits($private, 7);

    $row = facilitiesApiRow($public->slug);

    expect($row['text'])->toBe('7 units available')
        ->and($row['alert'])->toBeFalse()
        ->and($row['critical'])->toBeFalse()
        ->and(facilitiesApiRow($private->slug))->toBeNull();
});

it('publishes only a facility\'s verified email addresses and phone numbers (R3.7)', function (): void {
    $facility = facilitiesApiFacility();
    BsfContact::create(['bsf_verified_id' => $facility->getKey(), 'contact' => '0917 000 0001', 'kind' => 'PHONE_NUMBER', 'verified_at' => now(), 'created_at' => now()]);
    BsfContact::create(['bsf_verified_id' => $facility->getKey(), 'contact' => 'desk@bank.test', 'kind' => 'EMAIL', 'verified_at' => now(), 'created_at' => now()]);
    BsfContact::create(['bsf_verified_id' => $facility->getKey(), 'contact' => 'unverified@bank.test', 'kind' => 'EMAIL', 'verified_at' => null, 'created_at' => now()]);

    $contacts = collect($this->getJson('/api/v1/facilities')->assertOk()->json('data.0.contacts'))->pluck('value')->all();

    expect($contacts)->toEqualCanonicalizing(['0917 000 0001', 'desk@bank.test']);
});

it('gives the hours as the public page does: today\'s, and the week\'s, without keys a staff editor happened to save (R3.1)', function (): void {
    $facility = facilitiesApiFacility();
    $today = now('Asia/Manila')->englishDayOfWeek;
    $facility->forceFill([
        'donation_days_and_hrs' => [['day' => $today, 'is_24h' => false, 'open' => '08:00', 'close' => '16:00', 'internal_note' => 'secret']],
        'work_days_and_hrs' => [['day' => $today, 'is_24h' => true]],
    ])->saveQuietly();

    $listed = $this->getJson('/api/v1/facilities')->assertOk()->json('data.0');

    expect($listed['hours_today'])->toBe('8:00 AM – 4:00 PM')
        ->and($listed['donation_days_and_hrs'][0])->toBe(['day' => $today, 'is_24h' => false, 'open' => '08:00', 'close' => '16:00'])
        ->and($listed['work_days_and_hrs'][0]['is_24h'])->toBeTrue()
        ->and(json_encode($listed))->not->toContain('secret');
});

it('carries each facility\'s initials, for the app to draw when it has no logo or the file will not load (R3.1, B99)', function (): void {
    $facility = facilitiesApiFacility(threshold: 5);

    $this->getJson('/api/v1/facilities')->assertOk()->assertJsonPath('data.0.initials', $facility->initials());
});

it('carries no unit-level data: no serial, donor, expiry or location of a unit (R5.4)', function (): void {
    $facility = facilitiesApiFacility(threshold: 5);
    facilitiesApiSettings($facility, publicQuantity: true);
    facilitiesApiUnits($facility, 3);

    $listed = $this->getJson('/api/v1/facilities')->assertOk()->json('data.0');

    expect(array_keys($listed))->toEqualCanonicalizing(['slug', 'name', 'logo_url', 'initials', 'kind', 'accepts_donations', 'address', 'maps_query', 'hours_today', 'work_days_and_hrs', 'donation_days_and_hrs', 'contacts', 'scarcity'])
        ->and(array_keys($listed['scarcity'][0]))->toEqualCanonicalizing(['label', 'text', 'critical', 'alert']);
});
