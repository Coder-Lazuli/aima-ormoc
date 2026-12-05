<?php

use App\Enums\RequestUnitAction;
use App\Enums\RequestUnitStatus;
use App\Filament\Facility\Resources\BloodRequests\Pages\EditBloodRequest;
use App\Filament\Facility\Resources\BloodRequests\Pages\ViewBloodRequest;
use App\Filament\Facility\Resources\BloodRequests\RelationManagers\TimelineRelationManager;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R5.1, R7.4, R7.5, B68 — a request's own history: its slots' events and its own (published, emergency flag, patient
| details corrected), for the requesting facility only. The entries say it happened and never carry a name.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->peer = T::facility('Maasin Blood Bank');
    $this->adminUser = T::user(T::profile('Head', 'Bank'));
    $this->admin = T::staff($this->adminUser, $this->bank, 'ADMINISTRATOR');
    $this->peerUser = T::user(T::profile('Peer', 'Clerk'));
    T::staff($this->peerUser, $this->peer, 'STAFF');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->adminUser, 'facility');
    Filament::setTenant($this->bank);

    $this->request = T::request($this->bank, $this->admin);
    $this->slot = T::requestUnit($this->request, 'WHOLE_BLOOD', RequestUnitStatus::Pending->value);
});

it('records the request\'s own events in its history, with no name in them (R5.1, R2.7, B68)', function (array $form, RequestUnitAction $recorded): void {
    // A request that names no physician asks for one on the edit form, whatever is edited.
    $form = ['physician' => ppl('Dr. Lorna Reyes', physician: true), ...($form === ['patient' => '__patient__'] ? ['patient' => ppat('Rewritten Rewritten')] : $form)];

    if ($recorded === RequestUnitAction::Published) {
        Livewire::test(ViewBloodRequest::class, ['record' => $this->request->getKey()])
            ->callAction('publish')
            ->assertHasNoActionErrors();
    } else {
        Livewire::withQueryParams(['request' => $this->request->getKey()])->test(EditBloodRequest::class)
            ->fillForm($form)
            ->call('submit')
            ->assertHasNoFormErrors();
    }

    $entry = $this->request->timeline()->where('action', $recorded->value)->sole();

    expect($entry->request_unit_id)->toBeNull()
        ->and($entry->recorded_by)->toBe($this->admin->getKey())
        ->and($entry->description)->not->toContain('Rewritten');
})->with([
    'publish' => [[], RequestUnitAction::Published],
    'emergency flag' => [['is_emergency' => true], RequestUnitAction::EmergencyMarked],
    'patient correction' => [['patient' => '__patient__'], RequestUnitAction::PatientCorrected],
    'blood type' => [['blood_type' => 'AB|NEGATIVE'], RequestUnitAction::BloodTypeChanged],
]);

it('lists the request\'s history newest first for the requesting facility (R7.5, B68)', function (): void {
    // A slot's entry names its request without being told to.
    $this->slot->timeline()->create([
        'action' => RequestUnitAction::RequestMade,
        'recorded_by' => $this->admin->getKey(),
        'description' => 'WHOLE_BLOOD requested.',
        'occured_at' => now(),
    ]);
    $this->request->timeline()->create([
        'action' => RequestUnitAction::Published,
        'recorded_by' => $this->admin->getKey(),
        'description' => 'Published to the network.',
        'occured_at' => now()->addMinute(),
    ]);

    $rows = Livewire::test(TimelineRelationManager::class, [
        'ownerRecord' => $this->request,
        'pageClass' => ViewBloodRequest::class,
    ])->instance()->getTableRecords();

    // The slot's "request made" row and the request's own, the later one first.
    expect($rows->pluck('action')->all())->toBe([RequestUnitAction::Published, RequestUnitAction::RequestMade]);
});

it('shows the history to the requesting facility only (R7.4)', function (): void {
    $this->actingAs($this->peerUser, 'facility');
    Filament::setTenant($this->peer);

    expect(TimelineRelationManager::canViewForRecord($this->request, ViewBloodRequest::class))->toBeFalse();

    $this->actingAs($this->adminUser, 'facility');
    Filament::setTenant($this->bank);

    expect(TimelineRelationManager::canViewForRecord($this->request, ViewBloodRequest::class))->toBeTrue();
});
