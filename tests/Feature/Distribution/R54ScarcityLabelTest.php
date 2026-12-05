<?php

use App\Actions\ConfigureScarcitySettingsAction;
use App\Actions\ConfigureScarcityThresholdsAction;
use App\Actions\ProvisionScarcityThresholdsAction;
use App\Enums\BloodUnitStatus;
use App\Enums\BsfKind;
use App\Models\BsfScarcitySetting;
use App\Models\BsfScarcityThreshold;
use App\Models\BsfVerified;
use App\Services\FacilityScarcity;
use App\Services\InventoryAvailability;
use App\Services\ScarcityLabel;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R5.4 / R8.1 — scarcity labels and the threshold configuration behind them.
|
| Three things are worth proving and they are proved in one place because they
| share a single definition of "available": the count itself, the label the
| count produces, and the fact that only an ADMINISTRATOR can move the line.
|
| A stockout can never be suppressed is the safety-relevant rule here, so it is
| asserted directly rather than inferred from the count. The one exception is a
| blood station that has turned public alerts off for a component it does not
| carry; a blood bank cannot.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->admin = T::staff(T::user(T::profile('Head', 'Bank')), $this->bank, 'ADMINISTRATOR');
    $this->clerk = T::staff(T::user(T::profile()), $this->bank, 'STAFF');

    app(ProvisionScarcityThresholdsAction::class)->handle($this->bank);
});

/** The threshold row governing one combination, as an admin would edit it. */
function thresholdFor(BsfVerified $bank, string $type = 'O', string $rh = 'POSITIVE', string $component = 'WHOLE_BLOOD'): BsfScarcityThreshold
{
    return BsfScarcityThreshold::query()
        ->where('bsf_verified_id', $bank->getKey())
        ->where('type', $type)
        ->where('rh_factor', $rh)
        ->where('component', $component)
        ->firstOrFail();
}

/** The facility-wide settings row, written directly as the provisioning left it. */
function scarcitySettingFor(BsfVerified $bank): BsfScarcitySetting
{
    return BsfScarcitySetting::query()->where('bsf_verified_id', $bank->getKey())->firstOrFail();
}

it('counts only genuinely available units', function (): void {
    $staff = $this->admin;

    // Four STORED and unreserved: the only kind that counts.
    foreach (range(1, 4) as $ignored) {
        T::unit($this->bank, $staff, BloodUnitStatus::Stored);
    }

    // Each of these is excluded for a different, individually named reason.
    T::unit($this->bank, $staff, BloodUnitStatus::Stored, ['destination_bsf_id' => T::sourceFacility('Peers Bank')->getKey()]);
    T::unit($this->bank, $staff, BloodUnitStatus::Quarantined);
    T::unit($this->bank, $staff, BloodUnitStatus::ToDiscard);

    $count = app(InventoryAvailability::class)->countForCombination(
        $this->bank->getKey(),
        'O',
        'POSITIVE',
        'WHOLE_BLOOD',
    );

    expect($count)->toBe(4);
});

it('counts a peer facility stock without being constrained by the viewing facility', function (): void {
    $peer = T::facility('Other Blood Bank');
    $peerStaff = T::staff(T::user(T::profile('Peer', 'Clerk')), $peer);

    T::unit($this->bank, $this->admin, BloodUnitStatus::Stored);
    T::unit($peer, $peerStaff, BloodUnitStatus::Stored);
    T::unit($peer, $peerStaff, BloodUnitStatus::Stored);

    // R7.4-AC8: a BSF sees a peer's real counts. The query is cross-facility
    // by design, so this is where a tenancy scope leaking in would show up.
    expect(app(InventoryAvailability::class)->countForCombination($peer->getKey(), 'O', 'POSITIVE', 'WHOLE_BLOOD'))
        ->toBe(2)
        ->and(app(InventoryAvailability::class)->countForCombination($this->bank->getKey(), 'O', 'POSITIVE', 'WHOLE_BLOOD'))
        ->toBe(1);
});

it('groups counts by combination rather than returning one total', function (): void {
    T::unit($this->bank, $this->admin, BloodUnitStatus::Stored, [], 'PLATELETS');

    $counts = app(InventoryAvailability::class)->countsByCombination($this->bank->getKey());

    expect($counts->get('O|POSITIVE|PLATELETS'))->toBe(1)
        ->and($counts->get('A|POSITIVE|WHOLE_BLOOD'))->toBeNull();
});

it('shows the live count once stock reaches the threshold, even with public view off', function (): void {
    thresholdFor($this->bank)->update(['threshold' => 2]);
    T::unit($this->bank, $this->admin, BloodUnitStatus::Stored);

    $key = thresholdFor($this->bank)->combinationKey();
    $label = app(FacilityScarcity::class)->labelsFor($this->bank)[$key];

    // R5.4-AC3: the reveal is unconditional the moment the threshold is met.
    expect($label->critical)->toBeTrue()
        ->and($label->quantity)->toBe(1)
        ->and($label->text())->toBe('Critical low supply — 1 unit left');
});

it('never lets a stockout be suppressed', function (): void {
    $label = ScarcityLabel::decide(available: 0, threshold: 0, isQuantityPublicView: false);

    expect($label)->not->toBeNull()
        ->and($label->quantity)->toBe(0)
        ->and($label->getColor())->toBe('danger');
});

it('hides the count above the threshold unless the facility chose transparency', function (): void {
    thresholdFor($this->bank)->update(['threshold' => 1]);
    T::unit($this->bank, $this->admin, BloodUnitStatus::Stored);
    T::unit($this->bank, $this->admin, BloodUnitStatus::Stored);

    $key = thresholdFor($this->bank)->combinationKey();

    // Above the threshold with public view off: this combination produces no
    // label. The other 31 are untouched and legitimately still report their
    // own stockouts, so the assertion is scoped to this one combination
    // rather than to the whole set.
    expect(app(FacilityScarcity::class)->labelsFor($this->bank))->not->toHaveKey($key);

    scarcitySettingFor($this->bank)->update(['is_quantity_public_view' => true]);
    $label = app(FacilityScarcity::class)->labelsFor($this->bank)[$key];

    // R5.4-AC4: opted in, so the figure is visible - but it is no longer a
    // scarcity claim, which is why the wording changes.
    expect($label->critical)->toBeFalse()
        ->and($label->text())->toBe('Unit needed — 2 units available');
});

it('says only the count for the public tier above the threshold, and keeps the facility wording for staff (R5.4, B188)', function (): void {
    $public = ScarcityLabel::decide(available: 5, threshold: 1, isQuantityPublicView: true, facilityFacing: false);

    // Stock above the threshold is not a need: the public line is the plain count, in the same grey as stock with alerts off.
    expect($public->text())->toBe('5 units available')
        ->and($public->critical)->toBeFalse()
        ->and($public->alert)->toBeFalse()
        ->and($public->getColor())->toBe('gray')
        ->and(ScarcityLabel::decide(available: 5, threshold: 1, isQuantityPublicView: true, facilityFacing: true)->text())
        ->toBe('Unit needed — 5 units available');
});

it('says "unit" for one and "units" for none or many (R5.4, B188)', function (int $available, string $expected): void {
    expect(ScarcityLabel::decide(available: $available, threshold: 5, isQuantityPublicView: false)->text())
        ->toBe("Critical low supply — {$expected} left")
        ->and(ScarcityLabel::decide(available: $available + 6, threshold: 5, isQuantityPublicView: true)->text())
        ->toBe(($available + 6).' units available');
    expect(ScarcityLabel::decide(available: 1, threshold: 0, isQuantityPublicView: true)->text())->toBe('1 unit available');
})->with([[0, '0 units'], [1, '1 unit'], [4, '4 units']]);

it('shows no line for a component with public alerts off when there is none of it, however the count is shared (R5.4, B188)', function (): void {
    // A station does not carry it: "0 units available" would announce the very thing the setting silences.
    expect(ScarcityLabel::decide(available: 0, threshold: 3, isQuantityPublicView: true, alertsEnabled: false))->toBeNull()
        ->and(ScarcityLabel::decide(available: 2, threshold: 3, isQuantityPublicView: true, alertsEnabled: false)->text())->toBe('2 units available')
        // With alerts on, a stockout is never hidden (R5.4-EX1).
        ->and(ScarcityLabel::decide(available: 0, threshold: 3, isQuantityPublicView: true, alertsEnabled: true)->critical)->toBeTrue();
});

it('produces a label for every provisioned combination, including empty shelves', function (): void {
    // Nothing in stock anywhere: all 32 combinations are still configured, and
    // every one of them is a stockout that must be reported.
    $labels = app(FacilityScarcity::class)->labelsFor($this->bank);

    expect($labels)->toHaveCount(32)
        ->and($labels->every(fn (ScarcityLabel $label): bool => $label->quantity === 0))->toBeTrue();
});

it('raises no alert for a component the facility has public alerts off for, even at zero (R5.4)', function (): void {
    scarcitySettingFor($this->bank)->update(['public_alerts_fresh_frozen_plasma' => false]);

    $labels = app(FacilityScarcity::class)->labelsFor($this->bank);

    expect($labels)->toHaveCount(24)
        ->and($labels->keys()->contains(fn (string $key): bool => str_ends_with($key, '|FRESH_FROZEN_PLASMA')))->toBeFalse();
});

it('still shows the plain count of a muted component where the facility shows exact counts (R5.4)', function (): void {
    scarcitySettingFor($this->bank)->update([
        'public_alerts_fresh_frozen_plasma' => false,
        'is_quantity_public_view' => true,
    ]);
    T::unit($this->bank, $this->admin, BloodUnitStatus::Stored, [], 'FRESH_FROZEN_PLASMA');

    $label = app(FacilityScarcity::class)->labelsFor($this->bank)['O|POSITIVE|FRESH_FROZEN_PLASMA'];

    // Not an alert: no "needed" wording and not critical, whatever the threshold.
    expect($label->critical)->toBeFalse()
        ->and($label->text())->toBe('1 unit available')
        ->and($label->getColor())->toBe('gray');
});

it('lets an administrator configure many thresholds in one write and stamps the author', function (): void {
    $rows = BsfScarcityThreshold::query()
        ->where('bsf_verified_id', $this->bank->getKey())
        ->where('type', 'O')->where('rh_factor', 'POSITIVE')
        ->get();

    $written = app(ConfigureScarcityThresholdsAction::class)->handle($rows, 4, $this->admin);

    // A provisioned row carries no author, because a facility has no staff
    // accounts at verification time. The first real configuration stamps it.
    expect($written)->toBe(4)
        ->and($rows->fresh()->pluck('threshold')->unique()->all())->toBe([4])
        ->and($rows->fresh()->pluck('updated_by')->unique()->all())->toBe([$this->admin->getKey()])
        ->and(thresholdFor($this->bank, 'A')->threshold)->toBe(0);
});

it('refuses threshold configuration from a plain staff account', function (): void {
    expect(fn () => app(ConfigureScarcityThresholdsAction::class)->handle([thresholdFor($this->bank)], 4, $this->clerk))
        ->toThrow(AuthorizationException::class);

    expect(thresholdFor($this->bank)->threshold)->toBe(0);
});

it('refuses an administrator of another facility', function (): void {
    $stranger = T::staff(T::user(T::profile()), T::facility('Other Blood Bank'), 'ADMINISTRATOR');

    expect(fn () => app(ConfigureScarcityThresholdsAction::class)->handle([thresholdFor($this->bank)], 4, $stranger))
        ->toThrow(AuthorizationException::class);

    expect(thresholdFor($this->bank)->threshold)->toBe(0);
});

it('refuses a negative threshold, so a stockout cannot be hidden above a negative line', function (): void {
    expect(fn () => app(ConfigureScarcityThresholdsAction::class)->handle([thresholdFor($this->bank)], -1, $this->admin))
        ->toThrow(ValidationException::class);

    expect(thresholdFor($this->bank)->threshold)->toBe(0);
});

it('writes no audit entry for a configuration change', function (): void {
    // R5.4: a computed display setting is not an identity or security event.
    app(ConfigureScarcityThresholdsAction::class)->handle([thresholdFor($this->bank)], 3, $this->admin);
    app(ConfigureScarcitySettingsAction::class)->handle(['is_quantity_public_view' => true], $this->admin);

    expect(DB::table('audits')->count())->toBe(0);
});

it('lets an administrator turn the facility-wide public count on', function (): void {
    $setting = app(ConfigureScarcitySettingsAction::class)->handle(['is_quantity_public_view' => true], $this->admin);

    expect($setting->is_quantity_public_view)->toBeTrue()
        ->and($setting->updated_by)->toBe($this->admin->getKey());
});

it('refuses a settings change from a plain staff account', function (): void {
    expect(fn () => app(ConfigureScarcitySettingsAction::class)->handle(['is_quantity_public_view' => true], $this->clerk))
        ->toThrow(AuthorizationException::class);

    expect(scarcitySettingFor($this->bank)->is_quantity_public_view)->toBeFalse();
});

it('refuses to turn public alerts off for a blood bank (R5.4)', function (): void {
    expect($this->bank->kind)->toBe(BsfKind::BloodBank);

    expect(fn () => app(ConfigureScarcitySettingsAction::class)->handle([
        'public_alerts' => ['FRESH_FROZEN_PLASMA' => false],
    ], $this->admin))->toThrow(ValidationException::class);

    expect(scarcitySettingFor($this->bank)->public_alerts_fresh_frozen_plasma)->toBeTrue();
});

it('lets a blood station turn public alerts off for one component (R5.4)', function (): void {
    $station = T::facility('Ormoc Station', BsfKind::BloodStation);
    $stationAdmin = T::staff(T::user(T::profile('Head', 'Station')), $station, 'ADMINISTRATOR');
    app(ProvisionScarcityThresholdsAction::class)->handle($station);

    $setting = app(ConfigureScarcitySettingsAction::class)->handle([
        'public_alerts' => ['FRESH_FROZEN_PLASMA' => false, 'PLATELETS' => false],
    ], $stationAdmin);

    expect($setting->public_alerts_fresh_frozen_plasma)->toBeFalse()
        ->and($setting->public_alerts_platelets)->toBeFalse()
        ->and($setting->public_alerts_whole_blood)->toBeTrue()
        // Thresholds are untouched, so turning alerts back on restores them.
        ->and(BsfScarcityThreshold::query()->where('bsf_verified_id', $station->getKey())->count())->toBe(32);
});
