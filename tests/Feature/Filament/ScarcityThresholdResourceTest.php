<?php

use App\Actions\ProvisionScarcityThresholdsAction;
use App\Enums\BloodUnitStatus;
use App\Enums\BsfKind;
use App\Enums\BsfStaffRole;
use App\Filament\Facility\Resources\ScarcityThresholds\BsfScarcityThresholdResource;
use App\Filament\Facility\Resources\ScarcityThresholds\Pages\ListScarcityThresholds;
use App\Models\BsfScarcitySetting;
use App\Models\BsfScarcityThreshold;
use App\Models\BsfVerified;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R8.1 — the threshold configuration surface.
|
| The domain gate is proved in R54ScarcityLabelTest. What is proved here is
| that the screen exists, is tenant-scoped, and does not offer a control the
| domain would refuse: hiding the edit action from a plain staff account is
| asserted at the rendered-button level, so a policy that merely returned true
| would still fail here.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->peer = T::facility('Other Blood Bank');
    $this->admin = T::staff(T::user(T::profile('Head', 'Bank')), $this->bank, BsfStaffRole::Administrator->value);
    $this->clerk = T::staff(T::user(T::profile()), $this->bank, BsfStaffRole::Staff->value);

    app(ProvisionScarcityThresholdsAction::class)->handle($this->bank);
    app(ProvisionScarcityThresholdsAction::class)->handle($this->peer);
});

function actingAsFacilityStaff($staff, BsfVerified $tenant): void
{
    Auth::guard('facility')->login($staff->user);
    Auth::shouldUse('facility');
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Filament::setTenant($tenant);
}

function rowFor(BsfVerified $bank, string $type = 'O', string $rh = 'POSITIVE', string $component = 'WHOLE_BLOOD'): BsfScarcityThreshold
{
    // Without the panel's tenancy scope, so a test can read another facility's row.
    return BsfScarcityThreshold::query()->withoutGlobalScopes()
        ->where('bsf_verified_id', $bank->getKey())
        ->where('type', $type)->where('rh_factor', $rh)->where('component', $component)
        ->firstOrFail();
}

function settingFor(BsfVerified $bank): BsfScarcitySetting
{
    return BsfScarcitySetting::query()->where('bsf_verified_id', $bank->getKey())->firstOrFail();
}

/** Every stored threshold of one type and Rh, as a list of distinct values. */
function storedThresholds(BsfVerified $bank, string $type, string $rh): array
{
    return BsfScarcityThreshold::query()
        ->where('bsf_verified_id', $bank->getKey())
        ->where('type', $type)->where('rh_factor', $rh)
        ->pluck('threshold')->unique()->values()->all();
}

it('hands the page the facility 32 combinations to group on the client (R5.4)', function (): void {
    actingAsFacilityStaff($this->admin, $this->bank);

    $combinations = collect(Livewire::test(ListScarcityThresholds::class)->assertOk()->instance()->combinations());

    expect($combinations)->toHaveCount(32)
        ->and($combinations->pluck('id')->unique())->toHaveCount(32)
        ->and($combinations->firstWhere('typeLabel', 'O+'))->toHaveKeys(['id', 'order', 'componentKey', 'componentLabel', 'threshold', 'alerts', 'available']);
});

it('never hands over another facility thresholds', function (): void {
    actingAsFacilityStaff($this->admin, $this->bank);

    $mine = BsfScarcityThreshold::query()->where('bsf_verified_id', $this->bank->getKey())->pluck('id')->all();

    $ids = collect(Livewire::test(ListScarcityThresholds::class)->instance()->combinations())->pluck('id')->all();

    expect($ids)->toEqualCanonicalizing($mine);
});

it('flags a component with public alerts off on its combinations (R5.4)', function (): void {
    actingAsFacilityStaff($this->admin, $this->bank);

    settingFor($this->bank)->update(['public_alerts_fresh_frozen_plasma' => false]);

    $combinations = collect(Livewire::test(ListScarcityThresholds::class)->instance()->combinations());

    expect($combinations->where('componentKey', 'FRESH_FROZEN_PLASMA')->pluck('alerts')->unique()->all())->toBe([false])
        ->and($combinations->where('componentKey', 'PLATELETS')->pluck('alerts')->unique()->all())->toBe([true]);
});

it('writes nothing until Save, then writes every staged combination at once (R5.4)', function (): void {
    actingAsFacilityStaff($this->admin, $this->bank);

    $ids = fn (string $type, string $rh) => BsfScarcityThreshold::query()
        ->where('bsf_verified_id', $this->bank->getKey())
        ->where('type', $type)->where('rh_factor', $rh)
        ->pluck('id')->all();

    // Rendering and reading the page stages nothing server side.
    $page = Livewire::test(ListScarcityThresholds::class);
    expect(storedThresholds($this->bank, 'O', 'POSITIVE'))->toBe([0]);

    $changes = collect($ids('O', 'POSITIVE'))->mapWithKeys(fn ($id) => [$id => 2])
        ->union(collect($ids('A', 'POSITIVE'))->mapWithKeys(fn ($id) => [$id => 1]))
        ->all();

    $page->call('save', $changes);

    expect(storedThresholds($this->bank, 'O', 'POSITIVE'))->toBe([2])
        ->and(storedThresholds($this->bank, 'A', 'POSITIVE'))->toBe([1])
        ->and(storedThresholds($this->bank, 'O', 'NEGATIVE'))->toBe([0])
        ->and(rowFor($this->bank)->updated_by)->toBe($this->admin->getKey());
});

it('saves a staged change to a single combination from the ungrouped view (R5.4)', function (): void {
    actingAsFacilityStaff($this->admin, $this->bank);

    $row = rowFor($this->bank, 'O', 'POSITIVE', 'PLATELETS');

    Livewire::test(ListScarcityThresholds::class)->call('save', [$row->getKey() => 4]);

    expect($row->fresh()->threshold)->toBe(4)
        ->and(rowFor($this->bank, 'O', 'POSITIVE', 'WHOLE_BLOOD')->threshold)->toBe(0);
});

it('refuses a negative threshold on save and writes nothing (R5.4)', function (): void {
    actingAsFacilityStaff($this->admin, $this->bank);

    $row = rowFor($this->bank);

    Livewire::test(ListScarcityThresholds::class)->call('save', [$row->getKey() => -1]);

    expect($row->fresh()->threshold)->toBe(0);
});

it('refuses staged ids that belong to another facility (R5.4)', function (): void {
    actingAsFacilityStaff($this->admin, $this->bank);

    $theirs = rowFor($this->peer);
    $mine = rowFor($this->bank);

    Livewire::test(ListScarcityThresholds::class)->call('save', [$mine->getKey() => 3, $theirs->getKey() => 3]);

    // All or nothing: the foreign id fails the whole save.
    expect($theirs->fresh()->threshold)->toBe(0)
        ->and($mine->fresh()->threshold)->toBe(0);
});

it('shows no plus, minus or Save to a plain staff account and refuses their save (R5.4)', function (): void {
    actingAsFacilityStaff($this->clerk, $this->bank);

    $row = rowFor($this->bank);

    Livewire::test(ListScarcityThresholds::class)
        ->assertDontSee('Save changes')
        ->assertDontSee('step(row, 1)')
        ->assertActionHidden('publicSettings')
        ->call('save', [$row->getKey() => 5]);

    expect($row->fresh()->threshold)->toBe(0);
});

it('offers an administrator the plus, minus and Save controls (R5.4)', function (): void {
    actingAsFacilityStaff($this->admin, $this->bank);

    $page = Livewire::test(ListScarcityThresholds::class)
        ->assertSee('Save changes')
        ->assertSee('step(row, 1)', escape: false)
        ->assertSee('step(row, -1)', escape: false);

    $document = new DOMDocument;
    @$document->loadHTML($page->html());
    $xpath = new DOMXPath($document);
    $region = '//*[@role="region"][@aria-label="Scarcity thresholds"][@tabindex="0"]';

    expect($xpath->query($region.'//table/caption'))->toHaveCount(1)
        ->and($xpath->query($region.'//th[@scope="col"]'))->toHaveCount(4)
        ->and($xpath->query($region.'//th[@scope="row"][@x-text="row.group"]'))->toHaveCount(1)
        ->and($xpath->query('//label[@for="scarcity-group-by"]'))->toHaveCount(1)
        ->and($xpath->query('//select[@id="scarcity-group-by"]'))->toHaveCount(1);
});

it('carries each combination live count for the ungrouped view (R5.4)', function (): void {
    actingAsFacilityStaff($this->admin, $this->bank);

    T::unit($this->bank, $this->admin, BloodUnitStatus::Stored);

    $combinations = collect(Livewire::test(ListScarcityThresholds::class)->instance()->combinations());

    expect($combinations->firstWhere('id', rowFor($this->bank)->getKey())['available'])->toBe(1)
        ->and($combinations->sum('available'))->toBe(1);
});

it('saves the facility-wide public count from the same page (R5.4)', function (): void {
    actingAsFacilityStaff($this->admin, $this->bank);

    Livewire::test(ListScarcityThresholds::class)
        ->callAction('publicSettings', ['is_quantity_public_view' => true])
        ->assertHasNoActionErrors();

    expect(settingFor($this->bank)->is_quantity_public_view)->toBeTrue();
});

it('offers a blood station a public alerts switch per component, and a bank none (R5.4)', function (): void {
    $station = T::facility('Ormoc Station', BsfKind::BloodStation);
    $stationAdmin = T::staff(T::user(T::profile('Head', 'Station')), $station, BsfStaffRole::Administrator->value);
    app(ProvisionScarcityThresholdsAction::class)->handle($station);

    actingAsFacilityStaff($stationAdmin, $station);

    Livewire::test(ListScarcityThresholds::class)
        ->mountAction('publicSettings')
        ->assertSchemaComponentExists('public_alerts.FRESH_FROZEN_PLASMA', 'mountedActionSchema0');

    actingAsFacilityStaff($this->admin, $this->bank);

    Livewire::test(ListScarcityThresholds::class)
        ->mountAction('publicSettings')
        ->assertSchemaComponentDoesNotExist('public_alerts.FRESH_FROZEN_PLASMA', 'mountedActionSchema0');
});

it('shows the public alerts column to a blood station and not to a blood bank (R5.4)', function (): void {
    $station = T::facility('Ormoc Station', BsfKind::BloodStation);
    $stationAdmin = T::staff(T::user(T::profile('Head', 'Station')), $station, BsfStaffRole::Administrator->value);
    app(ProvisionScarcityThresholdsAction::class)->handle($station);

    actingAsFacilityStaff($stationAdmin, $station);
    Livewire::test(ListScarcityThresholds::class)->assertSee('Public alerts');

    actingAsFacilityStaff($this->admin, $this->bank);
    Livewire::test(ListScarcityThresholds::class)->assertDontSee('Public alerts');
});

it('notes the units a station holds of a component before its alerts are turned off (R5.4)', function (): void {
    $station = T::facility('Ormoc Station', BsfKind::BloodStation);
    $stationAdmin = T::staff(T::user(T::profile('Head', 'Station')), $station, BsfStaffRole::Administrator->value);
    app(ProvisionScarcityThresholdsAction::class)->handle($station);
    T::unit($station, $stationAdmin, BloodUnitStatus::Stored, [], 'FRESH_FROZEN_PLASMA');
    T::unit($station, $stationAdmin, BloodUnitStatus::Stored, [], 'FRESH_FROZEN_PLASMA');

    actingAsFacilityStaff($stationAdmin, $station);

    // The note tells the admin what they are about to hide...
    Livewire::test(ListScarcityThresholds::class)
        ->mountAction('publicSettings')
        ->assertSchemaComponentExists(
            'public_alerts.FRESH_FROZEN_PLASMA',
            'mountedActionSchema0',
            fn ($component): bool => str_contains((string) $component->getChildSchema($component::BELOW_CONTENT_SCHEMA_KEY)?->toHtmlString(), 'Currently holds 2 available units of this component'),
        );

    // ...and does not stop them.
    Livewire::test(ListScarcityThresholds::class)
        ->callAction('publicSettings', ['public_alerts' => ['FRESH_FROZEN_PLASMA' => false]])
        ->assertHasNoActionErrors();

    // Allowed, not blocked: the note informs, it does not refuse.
    expect(settingFor($station)->public_alerts_fresh_frozen_plasma)->toBeFalse();
});

it('is not reachable to a user with no staff account', function (): void {
    actingAsFacilityStaff($this->admin, $this->bank);

    expect(BsfScarcityThresholdResource::canViewAny())->toBeTrue();

    $plain = T::user(T::profile('Plain', 'User'));
    Auth::guard('facility')->login($plain);
    Filament::setTenant($this->bank);

    expect(BsfScarcityThresholdResource::canViewAny())->toBeFalse();
});

it('offers no create or delete action, since rows are provisioned at verification', function (): void {
    actingAsFacilityStaff($this->admin, $this->bank);

    expect(BsfScarcityThresholdResource::canCreate())->toBeFalse()
        ->and(BsfScarcityThresholdResource::canDeleteAny())->toBeFalse();
});

it('lists scarcity thresholds in the facility menu for an administrator (R5.4)', function (): void {
    actingAsFacilityStaff($this->admin, $this->bank);

    $items = Filament::getPanel('facility')->getTenantMenuItems();

    expect($items)->toHaveKey('scarcityThresholds')
        ->and($items['scarcityThresholds']->getLabel())->toBe('Scarcity thresholds');
});
