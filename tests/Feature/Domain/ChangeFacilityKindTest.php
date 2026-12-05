<?php

use App\Actions\ChangeFacilityKindAction;
use App\Enums\BloodRequestStatus;
use App\Enums\BsfKind;
use App\Enums\BsfStatus;
use App\Enums\DonationAttemptStatus;
use App\Enums\FacilityDecommissionStatus;
use App\Enums\RequestUnitStatus;
use App\Jobs\DeliverNotificationContact;
use App\Models\Audit;
use App\Models\BsfScarcitySetting;
use App\Models\DonationAttempt;
use App\Models\FacilityDecommission;
use App\Models\Notification;
use App\Models\NotificationAudience;
use App\Models\User;
use App\Services\BloodRequests\UnverifiedRequestSettler;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R3.1: changing a verified facility's kind. A bank that becomes a station has its open attempts cancelled and their
| paper requests released, in one transaction with the change; a station that becomes a bank has every public alert
| turned on. A decommissioned facility, one being decommissioned and a wrong typed name are refused.
*/

beforeEach(function (): void {
    T::seedReferenceData();
    Queue::fake([DeliverNotificationContact::class]);

    $this->facility = T::facility('Changing Bank');
    $this->administrator = T::staff(T::user(T::profile('Changing', 'Admin')), $this->facility, 'ADMINISTRATOR');
    $this->clerk = T::staff(T::user(T::profile('Changing', 'Clerk')), $this->facility);

    // The facility row stamps who changed it, so the admin is signed in as in the panel.
    $user = User::factory()->withAppAdmin()->create();
    $this->actingAs($user);
    $this->admin = $user->appAdminAccount;
});

function openAttemptAt(object $bank, object $staff, array $overrides = []): DonationAttempt
{
    return DonationAttempt::factory()->create([
        'blood_bank_id' => $bank->getKey(),
        'donor_id' => T::donor(T::profile('Donor'.fake()->unique()->numberBetween(1, 99999)))->id,
        'status' => DonationAttemptStatus::WaitingExamination,
        'created_by' => $staff->getKey(),
        'updated_by' => $staff->getKey(),
        ...$overrides,
    ]);
}

it('cancels the bank\'s open attempts, releases their paper requests, clears the hours and leaves its own requests alone (R3.1)', function (): void {
    $this->facility->update(['donation_days_and_hrs' => [['day' => 'MONDAY', 'is_24h' => false, 'open' => '08:00', 'close' => '17:00']]]);

    $paper = T::request($this->facility, $this->clerk, forUnverifiedFacility: T::unverifiedFacility());
    $slot = T::requestUnit($paper);
    $withPaper = openAttemptAt($this->facility, $this->clerk, ['request_id' => $paper->getKey()]);
    $plain = openAttemptAt($this->facility, $this->clerk);
    $done = openAttemptAt($this->facility, $this->clerk, ['status' => DonationAttemptStatus::Donated, 'ended_at' => now()]);
    $own = T::request($this->facility, $this->clerk);

    expect($this->clerk->fresh()->canPerformBankOnlyActions())->toBeTrue();

    $result = app(ChangeFacilityKindAction::class)->handle($this->facility, $this->admin, ' changing bank ');

    $facility = $this->facility->fresh();

    expect($result['to'])->toBe(BsfKind::BloodStation)
        ->and($facility->kind)->toBe(BsfKind::BloodStation)
        ->and($facility->donation_days_and_hrs)->toBeNull()
        ->and($withPaper->fresh()->status)->toBe(DonationAttemptStatus::BloodBankCancelled)
        ->and($plain->fresh()->status)->toBe(DonationAttemptStatus::BloodBankCancelled)
        ->and($done->fresh()->status)->toBe(DonationAttemptStatus::Donated)
        ->and($slot->fresh()->status)->toBe(RequestUnitStatus::Cancelled)
        ->and($own->fresh()->status)->toBe(BloodRequestStatus::Pending)
        ->and($this->clerk->fresh()->canPerformBankOnlyActions())->toBeFalse();

    $audit = Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'FACILITY_KIND_CHANGED'))->sole();

    expect($audit->details)->toMatchArray([
        'from_kind' => 'BLOOD_BANK',
        'to_kind' => 'BLOOD_STATION',
        'attempts_cancelled' => 2,
        'paper_requests_released' => 1,
    ]);

    $notice = Notification::query()->sole();

    expect($notice->type()->value('code'))->toBe('FACILITY_KIND_CHANGED')
        ->and(NotificationAudience::query()->pluck('user_id')->all())->toBe([$this->administrator->user_id]);
});

it('does nothing at all when cancelling one of the attempts fails, so a station never keeps open attempts (R3.1)', function (): void {
    $first = openAttemptAt($this->facility, $this->clerk);
    $second = openAttemptAt($this->facility, $this->clerk);

    $calls = 0;
    $settler = Mockery::mock(UnverifiedRequestSettler::class);
    $settler->shouldReceive('releaseFor')->andReturnUsing(function () use (&$calls): void {
        if (++$calls === 2) {
            throw new RuntimeException('The second attempt could not be settled.');
        }
    });
    app()->instance(UnverifiedRequestSettler::class, $settler);

    expect(fn () => app(ChangeFacilityKindAction::class)->handle($this->facility, $this->admin, 'Changing Bank'))
        ->toThrow(RuntimeException::class);

    expect($this->facility->fresh()->kind)->toBe(BsfKind::BloodBank)
        ->and($first->fresh()->status)->toBe(DonationAttemptStatus::WaitingExamination)
        ->and($second->fresh()->status)->toBe(DonationAttemptStatus::WaitingExamination)
        ->and($first->timeline()->count())->toBe(0)
        ->and(Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'FACILITY_KIND_CHANGED'))->count())->toBe(0)
        ->and(Notification::query()->count())->toBe(0);
});

it('turns every public alert on when a station becomes a bank (R3.1)', function (): void {
    $station = T::facility('Changing Station', BsfKind::BloodStation);
    $settings = BsfScarcitySetting::create([
        'bsf_verified_id' => $station->getKey(),
        'updated_at' => now(),
        'public_alerts_platelets' => false,
        'public_alerts_fresh_frozen_plasma' => false,
    ]);

    $result = app(ChangeFacilityKindAction::class)->handle($station, $this->admin, 'Changing Station');

    $settings = $settings->fresh();

    expect($result['to'])->toBe(BsfKind::BloodBank)
        ->and($station->fresh()->kind)->toBe(BsfKind::BloodBank)
        ->and([$settings->public_alerts_whole_blood, $settings->public_alerts_packed_rbc, $settings->public_alerts_platelets, $settings->public_alerts_fresh_frozen_plasma])
        ->each->toBeTrue();
});

it('can change a suspended facility, which stays suspended (R3.1)', function (): void {
    $this->facility->update(['status' => BsfStatus::Suspended]);

    app(ChangeFacilityKindAction::class)->handle($this->facility->fresh(), $this->admin, 'Changing Bank');

    $facility = $this->facility->fresh();

    expect($facility->kind)->toBe(BsfKind::BloodStation)
        ->and($facility->status)->toBe(BsfStatus::Suspended);
});

it('refuses a wrong name, a decommissioned facility and one being decommissioned, and changes nothing (R3.1)', function (): void {
    $attempt = openAttemptAt($this->facility, $this->clerk);

    expect(fn () => app(ChangeFacilityKindAction::class)->handle($this->facility, $this->admin, 'Changing'))
        ->toThrow(ValidationException::class, 'exactly');

    FacilityDecommission::query()->create([
        'bsf_verified_id' => $this->facility->getKey(),
        'started_by' => $this->admin->getKey(),
        'status' => FacilityDecommissionStatus::Running,
    ]);

    expect(fn () => app(ChangeFacilityKindAction::class)->handle($this->facility, $this->admin, 'Changing Bank'))
        ->toThrow(ValidationException::class, 'under way');

    $this->facility->update(['status' => BsfStatus::Decommissioned]);

    expect(fn () => app(ChangeFacilityKindAction::class)->handle($this->facility->fresh(), $this->admin, 'Changing Bank'))
        ->toThrow(ValidationException::class, 'decommissioned');

    expect($this->facility->fresh()->kind)->toBe(BsfKind::BloodBank)
        ->and($attempt->fresh()->status)->toBe(DonationAttemptStatus::WaitingExamination)
        ->and(Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'FACILITY_KIND_CHANGED'))->count())->toBe(0);
});

it('refuses a suspended app administrator (R3.1)', function (): void {
    $this->admin->update(['suspended' => true]);

    expect(fn () => app(ChangeFacilityKindAction::class)->handle($this->facility, $this->admin->fresh(), 'Changing Bank'))
        ->toThrow(AuthorizationException::class);

    expect($this->facility->fresh()->kind)->toBe(BsfKind::BloodBank);
});
