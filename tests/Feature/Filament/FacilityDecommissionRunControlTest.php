<?php

use App\Enums\BloodUnitStatus;
use App\Enums\FacilityDecommissionStatus;
use App\Filament\Resources\BloodServiceFacilities\Decommissioned\Pages\ListBsfDecommissioned;
use App\Jobs\DecommissionFacilityJob;
use App\Jobs\DeliverNotificationContact;
use App\Models\FacilityDecommission;
use App\Models\Notification;
use App\Models\NotificationAudience;
use App\Models\User;
use App\Services\Facilities\FacilityDecommissioner;
use Database\Seeders\AuditActionTypeSeeder;
use Database\Seeders\NotificationTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R3.1: how a decommission is followed and controlled. The admin who started it is told when it finishes and when it stops;
| a stopped run can be resumed; and the facility cannot be reinstated until the run has finished.
*/

beforeEach(function (): void {
    Queue::fake([DecommissionFacilityJob::class, DeliverNotificationContact::class]);

    T::seedReferenceData();
    (new AuditActionTypeSeeder)->run();
    (new NotificationTypeSeeder)->run();

    // The facility row stamps who changed it, so the admin is signed in before anything changes it.
    $this->adminUser = User::factory()->withAppAdmin()->create();
    $this->actingAs($this->adminUser);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $this->facility = T::facility('Closing Bank');
    $this->facility->update(['status' => 'DECOMMISSIONED']);

    $this->run = FacilityDecommission::query()->create([
        'bsf_verified_id' => $this->facility->getKey(),
        'started_by' => $this->adminUser->appAdminAccount->getKey(),
        'status' => FacilityDecommissionStatus::Running,
    ]);
});

function noticeTo(User $user): ?Notification
{
    $audience = NotificationAudience::query()->where('user_id', $user->getKey())->latest('id')->first();

    return $audience?->notification;
}

it('tells the admin who started it when a decommission finishes, with what was settled (R3.1)', function (): void {
    T::screenedUnit($this->facility, T::staff(T::user(T::profile('Closing', 'Staff')), $this->facility), BloodUnitStatus::Stored);

    app(FacilityDecommissioner::class)->run($this->run);

    $notice = noticeTo($this->adminUser);

    expect($notice->type()->value('code'))->toBe('FACILITY_DECOMMISSION_FINISHED')
        ->and($notice->notification['message'])->toContain('Closing Bank')
        ->and($notice->notification['message'])->toContain('1 transferred out');
});

it('marks a run stopped when its attempts are used up, and tells the admin where and what is left (R3.1)', function (): void {
    $this->run->update(['step' => 'units']);

    (new DecommissionFacilityJob($this->run->getKey()))->failed(new RuntimeException('The database went away.'));

    $run = $this->run->fresh();
    $notice = noticeTo($this->adminUser);

    expect($run->status)->toBe(FacilityDecommissionStatus::Failed)
        ->and($run->last_error)->toBe('The database went away.')
        ->and($notice->type()->value('code'))->toBe('FACILITY_DECOMMISSION_STOPPED')
        ->and($notice->notification['message'])->toContain('units step')
        ->and($notice->notification['message'])->toContain('The database went away')
        ->and($notice->notification['message'])->toContain('Resume');
});

it('offers Resume, not Reinstate, while the run is unfinished: disabled while it is under way, enabled once stopped, and it carries on from where it stopped (R3.1)', function (): void {
    Livewire::test(ListBsfDecommissioned::class)
        ->assertTableActionVisible('resume', $this->facility->id)
        ->assertTableActionDisabled('resume', $this->facility->id)
        ->assertTableActionHidden('reinstate', $this->facility->id);

    $this->run->update(['status' => FacilityDecommissionStatus::Failed, 'last_error' => 'boom']);

    Livewire::test(ListBsfDecommissioned::class)
        ->assertTableActionEnabled('resume', $this->facility->id)
        ->callTableAction('resume', $this->facility->id);

    expect($this->run->fresh()->status)->toBe(FacilityDecommissionStatus::Running)
        ->and($this->run->fresh()->last_error)->toBeNull();

    Queue::assertPushed(DecommissionFacilityJob::class, fn (DecommissionFacilityJob $job): bool => $job->runId === $this->run->getKey());
});

it('offers Reinstate, not Resume, only once its decommission has finished (R3.1)', function (): void {
    Livewire::test(ListBsfDecommissioned::class)
        ->assertTableActionHidden('reinstate', $this->facility->id);

    $this->run->update(['status' => FacilityDecommissionStatus::Completed, 'finished_at' => now()]);

    Livewire::test(ListBsfDecommissioned::class)
        ->assertTableActionHidden('resume', $this->facility->id)
        ->assertTableActionEnabled('reinstate', $this->facility->id)
        ->callTableAction('reinstate', $this->facility->id);

    expect($this->facility->fresh()->status->value)->toBe('ACTIVE');
});
