<?php

use App\Enums\FacilityDecommissionStatus;
use App\Filament\Resources\BloodServiceFacilities\Decommissioned\Pages\ViewBsfDecommissioned;
use App\Filament\Resources\BloodServiceFacilities\Verified\BsfVerifiedResource;
use App\Jobs\DecommissionFacilityJob;
use App\Jobs\DeliverNotificationContact;
use App\Models\FacilityDecommission;
use App\Models\User;
use App\Services\Facilities\DecommissionProgress;
use Database\Seeders\AuditActionTypeSeeder;
use Database\Seeders\NotificationTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R3.1: a decommissioned facility's page says where its decommission stands. The standing of each step is worked out from
| the run, so a stopped run is shown stopped at the right step; Resume and Reinstate work from the page.
*/

beforeEach(function (): void {
    Queue::fake([DecommissionFacilityJob::class, DeliverNotificationContact::class]);

    T::seedReferenceData();
    (new AuditActionTypeSeeder)->run();
    (new NotificationTypeSeeder)->run();

    $this->adminUser = User::factory()->withAppAdmin()->create();
    $this->actingAs($this->adminUser);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $this->facility = T::facility('Closing Bank');
    $this->facility->update(['status' => 'DECOMMISSIONED']);

    $this->makeRun = fn (array $attributes = []): FacilityDecommission => FacilityDecommission::query()->create($attributes + [
        'bsf_verified_id' => $this->facility->getKey(),
        'started_by' => $this->adminUser->appAdminAccount->getKey(),
        'status' => FacilityDecommissionStatus::Running,
    ]);
});

it('works out each step\'s standing from the run: done, under way, waiting, or stopped where it failed (R3.1)', function (): void {
    $progress = app(DecommissionProgress::class);
    $standing = fn (FacilityDecommission $run): array => collect($progress->steps($run))->pluck('state', 'key')->all();

    $run = ($this->makeRun)(['step' => 'requests', 'totals' => ['attempts' => ['attempts_cancelled' => 3], 'targets' => ['attempts_retargeted' => 0]]]);
    expect($standing($run))->toBe(['attempts' => 'Done', 'targets' => 'Done', 'requests' => 'Under way', 'units' => 'Waiting', 'drives' => 'Waiting']);

    $run->update(['status' => FacilityDecommissionStatus::Failed, 'step' => 'units', 'totals' => ['attempts' => [], 'targets' => [], 'requests' => []]]);
    expect($standing($run->fresh()))->toBe(['attempts' => 'Done', 'targets' => 'Done', 'requests' => 'Done', 'units' => 'Stopped here', 'drives' => 'Waiting']);

    $run->update(['status' => FacilityDecommissionStatus::Completed, 'finished_at' => now(), 'step' => null]);
    expect(array_values(array_unique($standing($run->fresh()))))->toBe(['Done']);
});

it('resumes a stopped run from its page, and reinstates a finished one and goes to its verified page (R3.1)', function (): void {
    $run = ($this->makeRun)(['status' => FacilityDecommissionStatus::Failed, 'step' => 'units', 'last_error' => 'boom']);

    Livewire::test(ViewBsfDecommissioned::class, ['record' => $this->facility->getRouteKey()])
        ->callAction('resume');

    expect($run->fresh()->status)->toBe(FacilityDecommissionStatus::Running);
    Queue::assertPushed(DecommissionFacilityJob::class, fn (DecommissionFacilityJob $job): bool => $job->runId === $run->getKey());

    $run->update(['status' => FacilityDecommissionStatus::Completed, 'finished_at' => now()]);

    Livewire::test(ViewBsfDecommissioned::class, ['record' => $this->facility->getRouteKey()])
        ->callAction('reinstate')
        ->assertRedirect(BsfVerifiedResource::getUrl('view', ['record' => $this->facility]));

    expect($this->facility->fresh()->status->value)->toBe('ACTIVE');
});
