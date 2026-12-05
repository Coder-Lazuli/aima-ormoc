<?php

use App\Enums\BloodUnitStatus;
use App\Services\InventoryAvailability;
use Tests\Support\BloodUnitFixtures as T;

/*
 * R7.4 — one verified facility sees another's real available quantities. The page that shows
 * the network reads them for several facilities at once, on the one definition of "available"
 * (R5.4), so the two can never count differently.
 */

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->peer = T::facility('Peer Bank');
    $this->empty = T::facility('Empty Bank');
    $this->staff = T::staff(T::user(T::profile('Clerk', 'Bank')), $this->bank, 'ADMINISTRATOR');
    $this->peerStaff = T::staff(T::user(T::profile('Clerk', 'Peer')), $this->peer, 'ADMINISTRATOR');
});

it('counts several facilities in one call, each on the same rule as the single-facility count (R7.4, R5.4)', function (): void {
    foreach (range(1, 3) as $_) {
        T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    }
    T::unit($this->peer, $this->peerStaff, BloodUnitStatus::Stored);

    // Not available: another status, and reserved for a facility.
    T::unit($this->bank, $this->staff, BloodUnitStatus::Quarantined);
    T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['destination_bsf_id' => T::sourceFacility('Elsewhere')->getKey()]);

    $service = app(InventoryAvailability::class);
    $counts = $service->countsForFacilities([$this->bank->id, $this->peer->id, $this->empty->id]);

    expect($counts->keys()->all())->toBe([$this->bank->id, $this->peer->id, $this->empty->id])
        ->and($counts[$this->bank->id]->sum())->toBe(3)
        ->and($counts[$this->peer->id]->sum())->toBe(1)
        ->and($counts[$this->empty->id]->all())->toBe([])
        ->and($counts[$this->bank->id]->all())->toBe($service->countsByCombination($this->bank->id)->all());
});

it('does not count an expired unit in the network view either (R4.2.8)', function (): void {
    T::unit($this->peer, $this->peerStaff, BloodUnitStatus::Stored, ['expiration' => now()->subDay()]);

    expect(app(InventoryAvailability::class)->countsForFacilities([$this->peer->id])[$this->peer->id]->all())->toBe([]);
});
