<?php

use App\Enums\BloodUnitStatus;
use App\Filament\Facility\Resources\BloodUnits\Pages\ListBloodUnits;
use App\Services\BloodUnits\BloodUnitAttention;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
 * R4.2, R7.4 — the Our Units page is one list in tabs. Each held unit is in the tab its state puts
 * it in, a unit reserved for someone else's request or facility is not in Stored (it is in a batch, R4.2.10) and one
 * reserved for the facility's own request stays there, and nothing a facility does not hold is listed.
 */

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->other = T::facility('Other Blood Bank');
    $this->staffUser = T::user(T::profile('Clerk', 'Blood'));
    $this->staff = T::staff($this->staffUser, $this->bank, 'ADMINISTRATOR');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->staffUser, 'facility');
    Filament::setTenant($this->bank);
});

/** The units in a tab, by serial. */
function unitsInTab(string $tab): array
{
    return Livewire::test(ListBloodUnits::class)
        ->set('activeTab', $tab)
        ->instance()
        ->getTableRecords()
        ->pluck('serial_number')
        ->all();
}

it('files each held unit under the tab its state puts it in (R4.2)', function (): void {
    $mine = fn (BloodUnitStatus $status, array $overrides = []) => T::unit($this->bank, $this->staff, $status, $overrides)->serial_number;

    $quarantined = $mine(BloodUnitStatus::Quarantined);
    $processing = $mine(BloodUnitStatus::Processing);
    $stored = $mine(BloodUnitStatus::Stored);
    $inTransit = $mine(BloodUnitStatus::InTransit, ['destination_bsf_id' => $this->other->bsf_id]);
    $reservedForPeer = $mine(BloodUnitStatus::Stored, ['destination_bsf_id' => $this->other->bsf_id]);
    $toDiscard = $mine(BloodUnitStatus::ToDiscard);
    $closed = [
        $mine(BloodUnitStatus::Issued),
        $mine(BloodUnitStatus::IssuedUnreturned),
        $mine(BloodUnitStatus::Discarded),
        $mine(BloodUnitStatus::ProcessedToComponent),
    ];

    // A unit another facility holds is on no tab.
    $theirs = T::unit($this->other, T::staff(T::user(T::profile('Other', 'Clerk')), $this->other), BloodUnitStatus::Stored)->serial_number;

    expect(unitsInTab('quarantined_processing'))->toEqualCanonicalizing([$quarantined, $processing])
        ->and(unitsInTab('stored'))->toBe([$stored])
        ->and(unitsInTab('all'))->toContain($inTransit, $reservedForPeer)
        ->and(unitsInTab('to_discard'))->toBe([$toDiscard])
        ->and(unitsInTab('terminal'))->toEqualCanonicalizing($closed)
        ->and(unitsInTab('all'))->not->toContain($theirs);
});

it('keeps a unit reserved for the facility\'s own request in Stored, and not one for another facility\'s or an unverified facility\'s (R4.2.2, R5.2)', function (): void {
    $own = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $own->update(['request_unit_id' => T::requestUnit(T::request($this->bank, $this->staff))->getKey()]);

    $peer = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $peer->update(['request_unit_id' => T::requestUnit(T::request($this->other, T::staff(T::user(T::profile('Peer', 'Clerk')), $this->other)))->getKey()]);

    $unverified = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $unverified->update(['request_unit_id' => T::requestUnit(T::request($this->bank, $this->staff, forUnverifiedFacility: T::unverifiedFacility()))->getKey()]);

    expect(unitsInTab('stored'))->toBe([$own->serial_number])
        ->and(unitsInTab('all'))->toContain($peer->serial_number, $unverified->serial_number);
});

it('counts for attention the units it holds for discard, and nothing for units coming to it, which Inbound batches counts (R4.2.7, R4.2.10)', function (): void {
    T::unit($this->other, T::staff(T::user(T::profile('Other', 'Clerk')), $this->other), BloodUnitStatus::InTransit, ['destination_bsf_id' => $this->bank->bsf_id]);
    T::unit($this->other, T::staff(T::user(T::profile('Other', 'Two')), $this->other), BloodUnitStatus::TransferredOutOfSystem);
    T::unit($this->bank, $this->staff, BloodUnitStatus::ToDiscard);
    T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);

    expect(app(BloodUnitAttention::class)->counts($this->bank))->toBe(['to_discard' => 1])
        ->and(app(BloodUnitAttention::class)->any($this->other))->toBeFalse();
});
