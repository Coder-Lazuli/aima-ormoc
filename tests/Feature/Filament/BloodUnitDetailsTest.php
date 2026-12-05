<?php

use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\DerivationType;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\BloodUnits\Pages\ViewBloodUnit;
use App\Filament\Facility\Resources\BloodUnits\RelationManagers\TimelineRelationManager;
use App\Filament\Infolist\Components\UnitProgressionEntry;
use Filament\Facades\Filament;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs\Tab;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
 * R4.2, R7.4 — a unit's page names the request a reserved unit belongs to, but opens that request only
 * for the facility that made it; to anyone else it is a reference.
 */

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->other = T::facility('Other Blood Bank');
    $this->staff = T::staff(T::user(T::profile('Clerk', 'Blood')), $this->bank, 'ADMINISTRATOR');
    $this->otherStaff = T::staff(T::user(T::profile('Other', 'Clerk')), $this->other, 'ADMINISTRATOR');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->staff->user, 'facility');
    Filament::setTenant($this->bank);
});

/** The named tab is a recorded navigation contract; its internal section tree is not. */
function bloodUnitDetailsTab(ViewBloodUnit $page, string $label): Tab
{
    $tab = collect($page->getSchema('infolist')->getFlatComponents())
        ->first(fn ($component): bool => $component instanceof Tab && $component->getLabel() === $label);

    expect($tab)->not->toBeNull("Missing blood unit tab [{$label}].");

    return $tab;
}

it('shows the facility history on the unit page (R4.2, R7.4)', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $event = $unit->timeline()->create([
        'action' => BloodUnitAction::Collected,
        'recorded_by' => $this->staff->getKey(),
        'bsf_verified_id_at_time' => $this->bank->getKey(),
        'description' => 'Collected.',
        'notes' => 'Unit received in cold box HISTORY-123.',
        'occured_at' => now(),
    ]);

    Livewire::withoutLazyLoading()->test(ViewBloodUnit::class, ['record' => $unit->getKey()])
        ->assertSee('History')
        ->assertSeeLivewire(TimelineRelationManager::class)
        ->assertSee($event->notes);
});

it('shows lineage only where it applies, with links to the held parent and child (R4.2, R7.4)', function (): void {
    $standalone = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $parent = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $child = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, [
        'parent_id' => $parent->getKey(),
    ]);

    Livewire::test(ViewBloodUnit::class, ['record' => $standalone->getKey()])
        ->assertDontSee('Derived units');

    Livewire::test(ViewBloodUnit::class, ['record' => $child->getKey()])
        ->assertSee('Derived units')
        ->assertSeeHtml(BloodUnitResource::getUrl('view', ['record' => $parent]));

    Livewire::test(ViewBloodUnit::class, ['record' => $parent->getKey()])
        ->assertSee('Derived units')
        ->assertSeeHtml(BloodUnitResource::getUrl('view', ['record' => $child]));
});

it('keeps identity and storage in Overview and the outside identifiers in Key metadata', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, [
        'external_din' => 'DIN-OVERVIEW-123',
        'external_product_code' => 'E0000',
        'external_serial_number' => 'OUTSIDE-OVERVIEW-123',
    ]);

    $page = Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])->instance();
    $overview = bloodUnitDetailsTab($page, 'Overview')->toHtml();
    $metadata = bloodUnitDetailsTab($page, 'Key metadata')->toHtml();

    expect($overview)->toContain($unit->getKey(), 'O+', 'Whole blood', $this->bank->display_name, '2 to 6')
        ->not->toContain('DIN-OVERVIEW-123', 'OUTSIDE-OVERVIEW-123');
    expect($metadata)->toContain('DIN-OVERVIEW-123', 'E0000', 'OUTSIDE-OVERVIEW-123');
});

it('makes the unit, request and outside identifiers copyable without changing their values', function (): void {
    $request = T::request($this->bank, $this->staff);
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, [
        'request_unit_id' => T::requestUnit($request)->getKey(),
        'external_din' => 'DIN-COPY-123',
        'external_product_code' => 'E0000',
        'external_serial_number' => 'OUTSIDE-COPY-123',
    ]);

    $page = Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])->instance();
    $entries = collect($page->getSchema('infolist')->getFlatComponents())
        ->filter(fn ($component): bool => $component instanceof TextEntry)
        ->keyBy->getName();

    foreach ([
        'serial_number' => $unit->getKey(),
        'request' => $request->getKey(),
        'external_din' => 'DIN-COPY-123',
        'external_product_code' => 'E0000',
        'external_serial_number' => 'OUTSIDE-COPY-123',
    ] as $name => $value) {
        expect($entries[$name]->getState())->toBe($value);
        expect($entries[$name]->isCopyable($value))->toBeTrue();
    }
});

it('shows unit identity in the native page header and Overview', function (string $type, string $rh, string $label): void {
    $this->travelTo(now()->setDate(2026, 11, 8)->setTime(12, 0));

    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, [
        'type' => $type,
        'rh_factor' => $rh,
        'expiration' => '2026-11-08 12:10:00',
    ], component: 'PLATELETS');

    $page = Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])->instance();

    expect($page->getHeading())->toBe($label.' · Platelets');
    expect($page->getSubheading())->toBe('Expires Nov 8, 2026 12:10 PM');
    expect(bloodUnitDetailsTab($page, 'Overview')->toHtml())->toContain($label, 'Platelets', $unit->getKey());
})->with([
    'positive' => ['O', 'POSITIVE', 'O+'],
    'negative' => ['AB', 'NEGATIVE', 'AB-'],
]);

it('shows the lifecycle badge in the Overview header and keeps reservation out of the page header', function (BloodUnitStatus $status, bool $reserved): void {
    $unit = T::unit($this->bank, $this->staff, $status, [
        'destination_bsf_id' => $reserved ? $this->other->bsf_id : null,
    ]);

    $page = Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])->instance();

    expect($page->getHeading())->not->toContain($status->getLabel());
    expect($page->getSubheading())->not->toContain($unit->getKey())
        ->not->toMatch('/reserved|Not yet stored/i');

    $section = collect(bloodUnitDetailsTab($page, 'Overview')->getChildSchema()->getFlatComponents())
        ->first(fn ($component): bool => $component instanceof Section && $component->getHeading() === 'Overview');
    $badge = collect($section->getChildSchema(Section::AFTER_HEADER_SCHEMA_KEY)->getFlatComponents())
        ->first(fn ($component): bool => $component instanceof TextEntry && $component->getName() === 'status');

    // R4.2.2: a stored unit that is spoken for reads Reserved here as on the list; any other unit reads its own status.
    $expected = $reserved && $status === BloodUnitStatus::Stored ? 'Reserved' : $status;

    expect($badge)->not->toBeNull();
    expect($badge->isBadge())->toBeTrue();
    expect($badge->getState())->toBe($expected);
    expect($badge->toHtml())->toContain($expected instanceof BloodUnitStatus ? $expected->getLabel() : $expected);
})->with([
    'stored unreserved' => [BloodUnitStatus::Stored, false],
    'quarantined unreserved' => [BloodUnitStatus::Quarantined, false],
    'held for discard' => [BloodUnitStatus::ToDiscard, false],
    'stored reserved' => [BloodUnitStatus::Stored, true],
]);

it('marks an aliquot in the Overview, and no other unit (R4.2.3)', function (?DerivationType $derivation, bool $marked): void {
    $parent = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, $derivation === null ? [] : [
        'derivation_type' => $derivation,
        'parent_id' => $parent->serial_number,
    ]);

    $page = Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])->instance();
    $overview = bloodUnitDetailsTab($page, 'Overview')->toHtml();

    $marked ? expect($overview)->toContain('Aliquot') : expect($overview)->not->toContain('Aliquot');
})->with([
    'an aliquot' => [DerivationType::Aliquot, true],
    'a processed component' => [DerivationType::ComponentProcessing, false],
    'a unit that was not derived' => [null, false],
]);

it('links a reserved unit to its request when the facility made it, and only names it when another facility did (R7.4)', function (): void {
    $own = T::request($this->bank, $this->staff);
    $ownUnit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $ownUnit->update(['request_unit_id' => T::requestUnit($own)->getKey()]);

    $theirs = T::request($this->other, $this->otherStaff);
    $theirUnit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $theirUnit->update(['request_unit_id' => T::requestUnit($theirs)->getKey()]);

    Livewire::test(ViewBloodUnit::class, ['record' => $ownUnit->getKey()])
        ->assertSeeHtml(BloodRequestResource::getUrl('view', ['record' => $own]));

    Livewire::test(ViewBloodUnit::class, ['record' => $theirUnit->getKey()])
        ->assertSee($theirs->getKey())
        ->assertDontSeeHtml(BloodRequestResource::getUrl('view', ['record' => $theirs]));
});

it('draws the unit\'s progression on its Overview tab from this facility\'s own history (R4.2.11)', function (): void {
    $unit = T::screenedUnit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $unit->timeline()->create([
        'action' => BloodUnitAction::Collected,
        'recorded_by' => $this->staff->getKey(),
        'bsf_verified_id_at_time' => $this->bank->getKey(),
        'description' => 'Collected.',
        'occured_at' => now()->subHours(2),
    ]);

    $page = Livewire::withoutLazyLoading()->test(ViewBloodUnit::class, ['record' => $unit->getKey()])->instance();
    $entry = collect($page->getSchema('infolist')->getFlatComponents())->first(fn ($component): bool => $component instanceof UnitProgressionEntry);

    expect($entry)->not->toBeNull()
        ->and(collect($entry->progression()->steps)->pluck('label')->all())->toBe(['Collected', 'Reserve for patient', 'Crossmatch', 'Issue']);
});
