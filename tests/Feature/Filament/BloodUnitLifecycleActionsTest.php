<?php

use App\Actions\RecordCrossmatchResultAction;
use App\Enums\BloodComponent;
use App\Enums\BloodUnitStatus;
use App\Enums\DerivationType;
use App\Enums\RequestUnitStatus;
use App\Filament\Facility\Resources\BloodRequests\Pages\ViewBloodRequest;
use App\Filament\Facility\Resources\BloodUnits\Pages\ViewBloodUnit;
use App\Models\BloodRequest;
use App\Models\BloodRequestUnit;
use App\Models\BloodUnit;
use App\Models\DonationAttempt;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.2 / R4.2.3 / R4.2.4 / R4.2.5 — the lifecycle actions on the unit page.
|
| These four are the breaks in the request/fulfilment chain. A unit collected
| for immediate processing can only leave PROCESSING by having its yield
| recorded (R4.2.2); a unit can only be split into an aliquot from a stored or
| quarantined holding (R4.2.3); a QUARANTINED unit can only reach STORED by a
| recorded screening result (R4.2.4); and only a recorded crossmatch pass can
| satisfy R4.2.6's issuance gate (R4.2.5). All four actions existed with no way
| to reach them, so the chain was dead from the app.
|
| What is asserted here is the surface and the gates around it, plus the
| Lineage section that makes the write-once parent_id/root_id visible. The
| yield, cascade and pairing semantics are owned by ProcessComponentTest,
| AliquotUnitTest, RecordScreeningResultTest and RecordCrossmatchResultTest, and
| are deliberately not repeated.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->staffUser = T::user(T::profile('Clerk', 'Blood'));
    $this->staff = T::staff($this->staffUser, $this->bank, 'ADMINISTRATOR');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->staffUser, 'facility');
    Filament::setTenant($this->bank);
});

/** A whole-blood unit held by the acting facility, at the given status. */
function processingUnit(BloodUnitStatus $status = BloodUnitStatus::Processing): BloodUnit
{
    $staff = Filament::auth()->user()->bsfStaffAccount;

    return T::unit($staff->bsfVerified, $staff, $status);
}

/** @return array{0: BloodRequest, 1: BloodRequestUnit, 2: BloodUnit} */
function lifecycleUnitOnSlot(BloodUnitStatus $status = BloodUnitStatus::Stored): array
{
    $staff = Filament::auth()->user()->bsfStaffAccount;
    $request = T::request($staff->bsfVerified, $staff);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD', RequestUnitStatus::OnSite->value);

    $unit = T::unit($staff->bsfVerified, $staff, $status, [
        'request_id' => $request->getKey(),
        'request_unit_id' => $slot->getKey(),
    ]);

    return [$request, $slot, $unit];
}

it('opens Record processing on a line for each component the request still needs, and says where each will go (R4.2.2)', function (): void {
    $staff = Filament::auth()->user()->bsfStaffAccount;
    $request = T::request($staff->bsfVerified, $staff);
    T::requestUnit($request, 'PLATELETS');
    T::requestUnit($request, 'PACKED_RBC');
    T::requestUnit($request, 'PACKED_RBC');
    // A slot that already has its unit no longer needs one.
    T::requestUnit($request, 'FRESH_FROZEN_PLASMA', RequestUnitStatus::ScreeningUnit->value);

    $unit = T::unit($staff->bsfVerified, $staff, BloodUnitStatus::Processing, ['request_id' => $request->getKey()]);

    $page = Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])->mountAction('processComponents');

    // The components the request still needs, in the usual order; plasma is not among them.
    $page->assertActionDataSet(fn (array $data): bool => $data['lines'] === 2
        && $data['component_1'] === 'PACKED_RBC'
        && $data['component_2'] === 'PLATELETS');

    // What each line's component will do, said for all three and shown by the browser for the one chosen.
    $state = (new ReflectionProperty(Testable::class, 'lastState'))->getValue($page);
    $text = html_entity_decode(strip_tags(implode(' ', $state->getEffects()['partials'] ?? [])), ENT_QUOTES, 'UTF-8');

    expect($text)->toContain('2 open slots')
        ->and($text)->toContain('1 open slot')
        ->and($text)->toContain('no open slot of the request wants this component');
});

it('opens Record processing on the components the request still needs, and says the rest are stored (R4.2.2)', function (): void {
    $staff = Filament::auth()->user()->bsfStaffAccount;
    $request = T::request($staff->bsfVerified, $staff, 'A', 'POSITIVE');
    T::requestUnit($request, 'PACKED_RBC');
    T::requestUnit($request, 'PLATELETS');

    $unit = T::unit($staff->bsfVerified, $staff, BloodUnitStatus::Processing, ['request_id' => $request->getKey(), 'type' => 'A', 'rh_factor' => 'POSITIVE']);

    $page = Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])->mountAction('processComponents');

    $page->assertActionDataSet(fn (array $data): bool => $data['lines'] === 2 && $data['component_1'] === 'PACKED_RBC' && $data['component_2'] === 'PLATELETS');

    $state = (new ReflectionProperty(Testable::class, 'lastState'))->getValue($page);
    $text = html_entity_decode(strip_tags(implode(' ', $state->getEffects()['partials'] ?? [])), ENT_QUOTES, 'UTF-8');

    expect($text)->toContain('it will fill one of the 1 open slot for it')
        ->and($text)->toContain('Stored: no open slot of the request wants this component');
});

it('records the processing yield and closes the whole-blood unit', function (): void {
    $unit = processingUnit();

    Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])
        ->callAction('processComponents', [
            'lines' => 2,
            'component_1' => 'PACKED_RBC',
            'volume_1' => 250,
            'additive_solution_1' => 'SAGM',
            'component_2' => 'PLATELETS',
            'volume_2' => 60,
        ])
        ->assertHasNoActionErrors()
        // The page follows the unit's new state at once: nothing left to record on a closed unit.
        ->assertActionHidden('processComponents');

    $children = BloodUnit::query()
        ->where('root_id', $unit->root_id)
        ->whereNotNull('parent_id')
        ->get();

    // R4.2.2: the root is terminal and stays put; each produced component is its
    // own row awaiting the shared result, carrying the root it came from.
    expect($unit->fresh()->status)->toBe(BloodUnitStatus::ProcessedToComponent)
        ->and($children)->toHaveCount(2)
        ->and($children->pluck('component')->sort()->values()->all())
        ->toBe(['PACKED_RBC', 'PLATELETS'])
        ->and($children->every(fn (BloodUnit $child): bool => $child->status === BloodUnitStatus::Quarantined))->toBeTrue()
        ->and($children->every(fn (BloodUnit $child): bool => $child->root_id === $unit->root_id))->toBeTrue();
});

it('records a processing yield of nothing and still closes the unit', function (): void {
    // R4.2.2: "one, several, or zero components" — an empty yield is a valid
    // and final outcome, not an abandoned record.
    $unit = processingUnit();

    Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])
        ->callAction('processComponents', ['lines' => 0])
        ->assertHasNoActionErrors();

    expect($unit->fresh()->status)->toBe(BloodUnitStatus::ProcessedToComponent)
        ->and(BloodUnit::query()->whereNotNull('parent_id')->count())->toBe(0);
});

it('hides processing from a unit that is not being processed', function (): void {
    // PROCESSED_TO_COMPONENT is the only status that takes the event, so the
    // button would only ever appear on a unit the domain will refuse.
    $stored = processingUnit(BloodUnitStatus::Stored);
    $done = processingUnit(BloodUnitStatus::ProcessedToComponent);

    Livewire::test(ViewBloodUnit::class, ['record' => $stored->getKey()])
        ->assertActionHidden('processComponents');

    Livewire::test(ViewBloodUnit::class, ['record' => $done->getKey()])
        ->assertActionHidden('processComponents');
});

it('starts the split on half of the volume the unit holds, rounded down (R4.2.3)', function (): void {
    $staff = Filament::auth()->user()->bsfStaffAccount;
    $unit = T::unit($staff->bsfVerified, $staff, BloodUnitStatus::Stored, ['current_approx_volume_ml' => 301]);

    Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])
        ->mountAction('aliquot')
        ->assertActionDataSet(fn (array $data): bool => (int) $data['volume_ml'] === 150);
});

it('splits a unit into an aliquot and shows the lineage it inherits', function (): void {
    // R4.2.3: the parent is untouched apart from the event, the child inherits
    // expiration and root_id, and both are visible on the page afterwards.
    $unit = processingUnit(BloodUnitStatus::Stored);

    Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])
        ->callAction('aliquot', [
            'volume_ml' => 100,
        ])
        ->assertHasNoActionErrors();

    $aliquot = BloodUnit::query()->whereNotNull('parent_id')->sole();

    expect($unit->fresh()->status)->toBe(BloodUnitStatus::Stored)
        ->and($aliquot->expiration->toDateTimeString())->toBe($unit->expiration->toDateTimeString())
        ->and($aliquot->root_id)->toBe($unit->root_id);
});

it('hides splitting from a unit that cannot be split again', function (): void {
    // PROCESSING, TO_DISCARD and an existing aliquot all refuse in the domain,
    // so the button is absent rather than present and failing.
    $staff = Filament::auth()->user()->bsfStaffAccount;

    $processing = processingUnit(BloodUnitStatus::Processing);
    $discarding = processingUnit(BloodUnitStatus::ToDiscard);

    $aliquot = T::unit($staff->bsfVerified, $staff, BloodUnitStatus::Stored, [
        'derivation_type' => DerivationType::Aliquot,
        'parent_id' => $processing->getKey(),
        'root_id' => $processing->root_id,
        'max_approx_volume_ml' => 100,
        'current_approx_volume_ml' => 100,
    ]);

    Livewire::test(ViewBloodUnit::class, ['record' => $processing->getKey()])
        ->assertActionHidden('aliquot');

    Livewire::test(ViewBloodUnit::class, ['record' => $discarding->getKey()])
        ->assertActionHidden('aliquot');

    Livewire::test(ViewBloodUnit::class, ['record' => $aliquot->getKey()])
        ->assertActionHidden('aliquot');
});

it('shows on the unit page what a unit was made from and what was made from it', function (): void {
    // The only place staff can see who a unit came from, which collection the whole family shares, and
    // what a unit produced. Asserted on the rendered page, so losing the section fails here.
    $staff = Filament::auth()->user()->bsfStaffAccount;

    $source = processingUnit(BloodUnitStatus::Stored);

    $child = T::unit($staff->bsfVerified, $staff, BloodUnitStatus::Quarantined, [
        'component' => 'PACKED_RBC',
        'derivation_type' => DerivationType::ComponentProcessing,
        'parent_id' => $source->getKey(),
        'root_id' => $source->root_id,
    ], 'PACKED_RBC');

    Livewire::test(ViewBloodUnit::class, ['record' => $child->getKey()])
        ->assertSee('Made from')
        // The parent's own serial.
        ->assertSee($source->getKey());

    Livewire::test(ViewBloodUnit::class, ['record' => $source->getKey()])
        ->assertSee('Units made from this one')
        ->assertSee($child->getKey());
});

it('offers whole blood nowhere in the processing yield', function (): void {
    // R4.2.2: whole blood is the source, never a product. The action rejects it
    // too, so this is the whole rule stated once from each side.
    $unit = processingUnit();

    Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])
        ->mountAction('processComponents')
        ->assertActionMounted('processComponents');

    expect(BloodComponent::yieldableOptions())->not->toHaveKey('WHOLE_BLOOD');

    Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])
        ->callAction('processComponents', [
            'lines' => 1,
            'component_1' => 'WHOLE_BLOOD',
            'volume_1' => 500,
        ])
        ->assertHasActionErrors(['component_1']);

    expect($unit->fresh()->status)->toBe(BloodUnitStatus::Processing);
});

it('records a screening pass and moves the unit into storage', function (): void {
    [, $slot, $unit] = lifecycleUnitOnSlot(BloodUnitStatus::Quarantined);

    Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])
        ->callAction('recordScreening', ['result' => 'PASSED'])
        ->assertHasNoActionErrors();

    // R5.2: a passed result is what carries the slot forward.
    expect($unit->fresh()->status)->toBe(BloodUnitStatus::Stored)
        ->and($slot->fresh()->status)->toBe(RequestUnitStatus::OnSite);
});

it('starts the screening on the blood type the unit carries, and a different one is stored and frees the slot (R4.2.4, B167)', function (): void {
    [, $slot, $unit] = lifecycleUnitOnSlot(BloodUnitStatus::Quarantined);

    $page = Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])
        ->mountAction('recordScreening')
        ->assertSchemaStateSet(['blood_group' => $unit->type.($unit->rh_factor === 'POSITIVE' ? '+' : '-')]);

    $page->unmountAction();

    Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])
        ->callAction('recordScreening', ['result' => 'PASSED', 'blood_group' => 'AB-'])
        ->assertHasNoActionErrors();

    expect($unit->fresh()->type)->toBe('AB')->and($unit->fresh()->rh_factor)->toBe('NEGATIVE')
        ->and($unit->fresh()->status)->toBe(BloodUnitStatus::Stored)
        ->and($unit->fresh()->request_unit_id)->toBeNull()
        ->and($slot->fresh()->status)->toBe(RequestUnitStatus::Pending);
});

it('offers the screening result on the whole-blood unit only, and on it once the units are gone as a record on the donation (R4.2.4, B167)', function (): void {
    $root = processingUnit(BloodUnitStatus::ProcessedToComponent);
    $component = T::unit($this->bank, $this->staff, BloodUnitStatus::Quarantined, [
        'root_id' => $root->serial_number,
        'parent_id' => $root->serial_number,
        'derivation_type' => DerivationType::ComponentProcessing,
    ], 'PACKED_RBC');

    // Units are waiting: the button is on the whole-blood unit and not on the component.
    Livewire::test(ViewBloodUnit::class, ['record' => $root->getKey()])->assertActionVisible('recordScreening');
    Livewire::test(ViewBloodUnit::class, ['record' => $component->getKey()])->assertActionHidden('recordScreening');

    // The component expires and is held for discard: nothing waits, and the whole-blood unit still takes the result, as a record.
    $component->update(['status' => BloodUnitStatus::ToDiscard]);
    $attempt = DonationAttempt::factory()->create([
        'donor_id' => T::donor(T::profile('Donor', 'Late'))->id,
        'blood_bank_id' => $this->bank->getKey(),
        'status' => 'DONATED',
        'started_at' => now()->subDay(),
        'ended_at' => now()->subDay(),
        'created_by' => $this->staff->getKey(),
        'updated_by' => $this->staff->getKey(),
    ]);
    $attempt->update(['collected_blood_id' => $root->serial_number]);

    Livewire::test(ViewBloodUnit::class, ['record' => $root->getKey()])
        ->mountAction('recordScreening')
        ->assertSchemaStateSet(['blood_group' => 'NONE']);

    Livewire::test(ViewBloodUnit::class, ['record' => $root->getKey()])
        ->callAction('recordScreening', ['reactive' => ['hbsag'], 'blood_group' => 'NONE'])
        ->assertHasNoActionErrors();

    expect($root->fresh()->hbsag)->toBeTrue()
        ->and($component->fresh()->status)->toBe(BloodUnitStatus::ToDiscard)
        ->and($attempt->donor->fresh()->deferral_status)->not->toBeNull();

    // Recorded once: it is not offered again.
    Livewire::test(ViewBloodUnit::class, ['record' => $root->getKey()])->assertActionHidden('recordScreening');
});

it('records a screening failure from the ticked tests alone, with no deferral to choose', function (): void {
    [, , $unit] = lifecycleUnitOnSlot(BloodUnitStatus::Quarantined);

    Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])
        ->callAction('recordScreening', [
            'reactive' => ['hbsag', 'anti_hcv'],
        ])
        ->assertHasNoActionErrors();

    // The ticked tests are reactive and the rest are non-reactive, on the unit as the page shows them.
    expect($unit->fresh()->status)->toBe(BloodUnitStatus::ToDiscard)
        ->and($unit->fresh()->only(['hbsag', 'anti_hcv', 'malaria', 'hiv_ag_ab', 'syphilis_tpha']))
        ->toBe(['hbsag' => true, 'anti_hcv' => true, 'malaria' => false, 'hiv_ag_ab' => false, 'syphilis_tpha' => false]);
});

it('offers the split only on a stored unit (R4.2.3)', function (): void {
    $stored = processingUnit(BloodUnitStatus::Stored);
    $quarantined = processingUnit(BloodUnitStatus::Quarantined);

    Livewire::test(ViewBloodUnit::class, ['record' => $stored->getKey()])->assertActionVisible('aliquot');
    Livewire::test(ViewBloodUnit::class, ['record' => $quarantined->getKey()])->assertActionHidden('aliquot');
});

it('hides screening from a unit that is already in storage', function (): void {
    [, , $unit] = lifecycleUnitOnSlot();

    // A screening result is only legal out of QUARANTINED (or the terminal
    // root's traceability-only row), so offering it here would only ever fail.
    Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])
        ->assertActionHidden('recordScreening');
});

it('leaves issuing to the request once a crossmatch pass is on file (R4.2.6, B162)', function (): void {
    [$request, , $unit] = lifecycleUnitOnSlot();

    // R4.2.5 lets issuance skip the crossmatch for an emergency, so the button is
    // reachable without a pass — but only as an explicit assertion, which is
    // asserted in BloodUnitIssuanceActionsTest. What matters here is that the
    // pass is what makes it issuable outright.
    app(RecordCrossmatchResultAction::class)->handle($unit, $request->patient_id, 'PASSED', $this->staff);

    Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])
        ->assertActionVisible('recordCrossmatch')
        ->assertActionDoesNotExist('issue');
});

it('hides crossmatch from a unit that is not in storage', function (): void {
    [, , $unit] = lifecycleUnitOnSlot(BloodUnitStatus::Quarantined);

    Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])
        ->assertActionHidden('recordCrossmatch');
});

it('refuses to crossmatch a unit another facility holds', function (): void {
    [$request, , $unit] = lifecycleUnitOnSlot();

    $intruder = T::staff(T::user(T::profile()), T::facility('Other Blood Bank'));

    expect(fn () => app(RecordCrossmatchResultAction::class)
        ->handle($unit, $request->patient_id, 'PASSED', $intruder))
        ->toThrow(AuthorizationException::class);

    expect($unit->fresh()->timeline()->count())->toBe(0);
});

it('settles an expired unit the moment its page is opened (R4.2.8)', function (): void {
    [, $slot, $unit] = lifecycleUnitOnSlot();
    $unit->update(['expiration' => now()->subMinute()]);

    Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])
        ->assertSee('past its expiration');

    expect($unit->refresh()->status)->toBe(BloodUnitStatus::ToDiscard)
        ->and($unit->request_unit_id)->toBeNull()
        ->and($slot->refresh()->status)->toBe(RequestUnitStatus::Pending);
});

it('settles linked expired units when a request is opened (R4.2.8)', function (): void {
    [$request, $slot, $unit] = lifecycleUnitOnSlot();
    $unit->update(['expiration' => now()->subMinute()]);

    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()]);

    expect($unit->refresh()->status)->toBe(BloodUnitStatus::ToDiscard)
        ->and($slot->refresh()->status)->toBe(RequestUnitStatus::Pending);
});

it('records only the component lines the form showed, not what was left in the hidden ones (R4.2.2)', function (): void {
    $unit = processingUnit();

    Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])
        ->callAction('processComponents', [
            'lines' => 1,
            'component_1' => 'PACKED_RBC',
            'volume_1' => 300,
            'additive_solution_1' => 'SAGM',
            'component_2' => 'PLATELETS',
            'volume_2' => 60,
            'component_3' => 'FRESH_FROZEN_PLASMA',
            'volume_3' => 250,
        ])
        ->assertHasNoActionErrors();

    expect(BloodUnit::query()->where('parent_id', $unit->serial_number)->pluck('component')->all())->toBe(['PACKED_RBC']);
});

it('holds a donation\'s waiting units for discard when the page of its expired whole-blood unit is opened, and offers no screening (R4.2.4, B79)', function (): void {
    $root = processingUnit(BloodUnitStatus::ProcessedToComponent);
    $root->update(['expiration' => now()->subDay()]);
    $waiting = T::unit($this->bank, $this->staff, BloodUnitStatus::Quarantined, [
        'root_id' => $root->serial_number,
        'parent_id' => $root->serial_number,
        'expiration' => now()->addDays(300),
    ], 'FRESH_FROZEN_PLASMA');

    Livewire::test(ViewBloodUnit::class, ['record' => $root->getKey()])
        ->assertOk()
        ->assertActionHidden('recordScreening');

    expect($waiting->fresh()->status)->toBe(BloodUnitStatus::ToDiscard);
});
