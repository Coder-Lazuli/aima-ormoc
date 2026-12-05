<?php

use App\Console\Commands\SendDonorEligibilityReminders;
use App\Enums\DeferralSeverity;
use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Models\BloodDrive;
use App\Models\DonationAttempt;
use App\Models\DonationAttemptTimeline;
use App\Models\DonorAccount;
use App\Models\Notification;
use App\Services\BloodDrives\BloodDriveNotifier;
use App\Services\Donors\EligibilityReminderService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\BloodUnitFixtures as T;

/*
| R5.3-AC1 and R6.3 - the 5 PM reminders run as one entry: tomorrow's drives, then donation eligibility.
| A donor told about a drive on the day they become eligible is not sent a second message about it.
|
| The donor below donated on 2025-12-26, so the 90-day mark is 2026-03-26 and the reminder is due at
| 5 PM on 2026-03-25.
*/

beforeEach(function (): void {
    T::seedReferenceData();
    $this->travelTo(Carbon::parse('2026-03-25 17:00:00', 'Asia/Manila'));
});

/** A donor with an active account and a completed donation on $donatedAt. */
function eveningDonor(string $donatedAt = '2025-12-26 22:00:00', ?DeferralSeverity $deferral = null, bool $donated = true): array
{
    $user = T::user(T::profile());
    $donor = T::donor($user->profile);
    DonorAccount::factory()->create(['user_id' => $user->id]);

    if ($deferral !== null) {
        $donor->update(['deferral_status' => $deferral]);
    }

    if ($donated) {
        $attempt = DonationAttempt::factory()->create([
            'donor_id' => $donor->id,
            'status' => DonationAttemptStatus::Donated,
            'ended_at' => $donatedAt,
        ]);
        DonationAttemptTimeline::create([
            'donation_attempt_id' => $attempt->id,
            'action' => DonationAction::Donated,
            'recorded_by' => $attempt->created_by,
            'occured_at' => $donatedAt,
        ]);
    }

    return [$user, $donor];
}

function eveningDrive(string $start): BloodDrive
{
    return BloodDrive::factory()->create([
        'start' => Carbon::parse($start),
        'end' => Carbon::parse($start)->addHours(8),
    ]);
}

function noticesOf(string $code, int $userId): int
{
    return Notification::query()
        ->whereHas('type', fn ($query) => $query->where('code', $code))
        ->whereHas('audience', fn ($query) => $query->where('user_id', $userId))
        ->count();
}

it('sends one notice, the drive reminder, to a donor eligible on the day of tomorrow\'s drive (R6.3)', function (): void {
    [$user, $donor] = eveningDonor();
    eveningDrive('2026-03-26 08:00:00');

    $this->artisan('reminders:evening')->assertSuccessful();

    expect(noticesOf('DRIVE_REMINDER', $user->id))->toBe(1)
        ->and(noticesOf('DONATION_ELIGIBLE', $user->id))->toBe(0);

    // The cycle is still recorded, against the drive notice, so it counts as reminded.
    $ledger = DB::table('donor_eligibility_reminders')->where('donor_id', $donor->id)->sole();
    $drive = Notification::query()->whereHas('type', fn ($query) => $query->where('code', 'DRIVE_REMINDER'))->sole();

    expect($ledger->eligible_on)->toBe('2026-03-26')
        ->and((int) $ledger->notification_id)->toBe($drive->id);

    // The eligibility round again the same evening (the drive round is one firing a day) sends nothing more.
    $this->artisan('donors:remind-eligibility')->assertSuccessful();

    expect(Notification::query()->count())->toBe(1);
});

it('still sends the eligibility reminder when there is no drive on the day they become eligible (R6.3)', function (): void {
    [$user] = eveningDonor();
    eveningDrive('2026-03-31 08:00:00');

    $this->artisan('reminders:evening')->assertSuccessful();

    expect(noticesOf('DONATION_ELIGIBLE', $user->id))->toBe(1)
        ->and(noticesOf('DRIVE_REMINDER', $user->id))->toBe(0);
});

it('runs the drive round before the eligibility round, and keeps going when the first fails (R5.3-AC1, R6.3)', function (): void {
    [$user] = eveningDonor();
    eveningDrive('2026-03-26 08:00:00');

    $this->mock(BloodDriveNotifier::class, fn ($mock) => $mock->shouldReceive('remindEligibleDonors')->andThrow(new RuntimeException('drive round failed')));

    // The drive round failed, so the command reports failure, yet the eligibility round ran:
    // with no drive notice to rely on, the donor is sent their own reminder.
    $this->artisan('reminders:evening')->assertFailed();

    expect(noticesOf('DONATION_ELIGIBLE', $user->id))->toBe(1);
});

it('visits only donors who can be due, not every active donor (R6.3)', function (): void {
    [, $due] = eveningDonor('2025-12-26 22:00:00');
    eveningDonor('2026-03-20 10:00:00');                         // not eligible until June
    eveningDonor(donated: false);                                 // first-time donor, left out by R6.3
    eveningDonor('2025-12-26 22:00:00', DeferralSeverity::Permanent); // no date applies

    $reminders = Mockery::mock(EligibilityReminderService::class);
    $reminders->shouldReceive('remind')->once()->with($due->id)->andReturn(false);
    $reminders->shouldReceive('dispatchPendingContacts')->once();
    app()->instance(EligibilityReminderService::class, $reminders);

    $this->artisan(SendDonorEligibilityReminders::class)->assertSuccessful();
});
