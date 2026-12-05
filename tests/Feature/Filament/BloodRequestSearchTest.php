<?php

use App\Filament\Facility\Resources\BloodRequests\Pages\ListBloodRequests;
use App\Filament\Facility\Resources\BloodRequests\Pages\ListNetworkBloodRequests;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R5.1, R7.4, B152 — Our Requests is searched by reference and by the patient's name, among the facility's own requests only.
| Network Requests stays by reference alone: a by-name search over other facilities' published requests would say whether a
| stranger's patient goes by that name.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->staffUser = T::user(T::profile('Clerk', 'Blood'));
    $this->staff = T::staff($this->staffUser, $this->bank, 'ADMINISTRATOR');
    $this->peer = T::facility('Peer Blood Bank');
    $this->peerStaff = T::staff(T::user(T::profile('Peer', 'Clerk')), $this->peer, 'ADMINISTRATOR');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->staffUser, 'facility');
    Filament::setTenant($this->bank);
});

it('finds our own request by any part of the patient\'s name (R5.1)', function (): void {
    $maria = T::request($this->bank, $this->staff);
    $maria->update(['patient_name' => 'Maria Santos Cruz']);
    $juan = T::request($this->bank, $this->staff);
    $juan->update(['patient_name' => 'Juan Reyes']);

    foreach (['Santos', 'maria santos', 'Cruz'] as $search) {
        Livewire::test(ListBloodRequests::class)
            ->set('activeTab', 'all')
            ->searchTable($search)
            ->assertCanSeeTableRecords([$maria])
            ->assertCanNotSeeTableRecords([$juan]);
    }

    // The reference still finds it.
    Livewire::test(ListBloodRequests::class)
        ->set('activeTab', 'all')
        ->searchTable(substr((string) $juan->getKey(), 0, 8))
        ->assertCanSeeTableRecords([$juan])
        ->assertCanNotSeeTableRecords([$maria]);
});

it('finds our own request by any part of the physician\'s name (R5.1, B163)', function (): void {
    $reyes = T::request($this->bank, $this->staff);
    $reyes->update(['physician' => 'Dr. Ana Reyes']);
    $lim = T::request($this->bank, $this->staff);
    $lim->update(['physician' => 'Dr. Ben Lim']);

    foreach (['Reyes', 'ana reyes', 'Ana'] as $search) {
        Livewire::test(ListBloodRequests::class)
            ->set('activeTab', 'all')
            ->searchTable($search)
            ->assertCanSeeTableRecords([$reyes])
            ->assertCanNotSeeTableRecords([$lim]);
    }
});

it('never finds another facility\'s patient or physician by name, on Our Requests or on Network Requests (R7.4)', function (): void {
    $theirs = T::request($this->peer, $this->peerStaff, published: true);
    $theirs->update(['patient_name' => 'Zacarias Stranger', 'physician' => 'Dr. Zacarias Outsider']);
    T::requestUnit($theirs);
    $ours = T::request($this->bank, $this->staff);
    $ours->update(['patient_name' => 'Zacarias Mine', 'physician' => 'Dr. Zacarias Ours']);

    Livewire::test(ListBloodRequests::class)
        ->set('activeTab', 'all')
        ->searchTable('Zacarias')
        ->assertCanSeeTableRecords([$ours])
        ->assertCanNotSeeTableRecords([$theirs]);

    foreach (['Stranger', 'Outsider'] as $search) {
        Livewire::test(ListNetworkBloodRequests::class)
            ->set('activeTab', 'all')
            ->searchTable($search)
            ->assertCanNotSeeTableRecords([$theirs, $ours]);
    }
});
