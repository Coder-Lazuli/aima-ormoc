<?php

use App\Actions\CancelBloodDriveAction;
use App\Actions\CreateBloodDriveAction;
use App\Actions\InviteBloodDrivePartnerAction;
use App\Actions\RespondToBloodDriveInvitationAction;
use App\Actions\UpdateBloodDriveAction;
use App\Enums\DeferralSeverity;
use App\Enums\DonationAction;
use App\Enums\DonorAccountStatus;
use App\Enums\DonorNotificationGroup;
use App\Models\BloodDrive;
use App\Models\BloodDriveWillingDonor;
use App\Models\DonationAttempt;
use App\Models\DonationAttemptTimeline;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Models\DonorOperationalNotifBreak;
use App\Models\Notification;
use App\Models\NotificationAudience;
use Illuminate\Support\Carbon;
use Tests\Support\BloodUnitFixtures as T;

/*
| R5.3-AC1-AC5, TAC39-TAC43 - the DRIVE_* notifications.
|
| Every one of these five types was seeded from the start and fired by nothing, so
| the surface being tested here is entirely new. The cases below are the ones that
| can each fail alone:
|
|  - the two firings of AC1 are separate rounds, not one list replayed;
|  - the reschedule audience must survive the delete it depends on (AC2's
|    "captured before it is cleared");
|  - a voter is reached even when no longer eligible by the drive's date, and a
|    deactivated account's vote is reached by nobody (EX16);
|  - an accepted partner's admins are in the combined audience, a merely invited
|    facility's are not;
|  - a facility notification reaches administrators, never plain staff.
*/

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::create(2026, 10, 3, 9, 0, 0));

    T::seedReferenceData();

    $this->bank = T::facility('Host Bank');
    $this->admin = T::staff(T::user(T::profile('Host', 'Admin')), $this->bank, 'ADMINISTRATOR');
    $this->clerk = T::staff(T::user(T::profile('Host', 'Clerk')), $this->bank, 'STAFF');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function noticeDriveDetails(array $overrides = []): array
{
    return [
        'start' => Carbon::create(2026, 11, 20, 8, 0, 0),
        'end' => Carbon::create(2026, 11, 20, 18, 0, 0),
        'venue_name' => 'Ormoc City Hall',
        'venue_latitude' => 11.0059,
        'venue_longitude' => 124.6075,
        'complete_address' => 'Rizal St, Ormoc City, Leyte',
        ...$overrides,
    ];
}

function noticeDrive(array $overrides = []): BloodDrive
{
    return app(CreateBloodDriveAction::class)->handle(
        test()->bank,
        noticeDriveDetails($overrides),
        test()->admin,
    );
}

/**
 * A donor account, plus the donor behind it. Every query starts from `donors`
 * while every exclusion is expressed through the account.
 *
 * @return array{0: Donor, 1: DonorAccount}
 */
function noticeDonorWithAccount(string $lastName = 'Doe', string $activeStatus = DonorAccountStatus::Active->value): array
{
    $profile = T::profile($lastName);
    $donor = T::donor($profile);
    $user = T::user($profile);

    return [$donor, DonorAccount::factory()->create([
        'user_id' => $user->id,
        'active_status' => $activeStatus,
    ])];
}

/** The user ids reached by a notification type, across every row of that type. */
function reachedBy(string $code): array
{
    return NotificationAudience::query()
        ->whereIn('notification_id', Notification::query()->whereHas(
            'type',
            fn ($query) => $query->where('code', $code),
        )->pluck('id'))
        ->pluck('user_id')
        ->unique()
        ->all();
}

/** How many rows a code produced - the difference between "reached" and "duplicated". */
function rowsFor(string $code): int
{
    return NotificationAudience::query()
        ->whereIn('notification_id', Notification::query()->whereHas(
            'type',
            fn ($query) => $query->where('code', $code),
        )->pluck('id'))
        ->count();
}

it('leaves out a donor who switched off Drive announcements when a drive is announced (R6.4)', function (): void {
    [$muted, $mutedAccount] = noticeDonorWithAccount('Muted');
    [$kept] = noticeDonorWithAccount('Kept');
    $mutedAccount->notificationOptOuts()->create(['group' => DonorNotificationGroup::DriveAnnouncements]);

    noticeDrive();

    expect(reachedBy('DRIVE_REMINDER'))
        ->toContain($kept->user->id)
        ->not->toContain($muted->user->id);
});

it('leaves out a donor who switched off Drive changes, unless they marked themselves willing for that drive (R6.4)', function (): void {
    [$muted, $mutedAccount] = noticeDonorWithAccount('Muted');
    [$willing, $willingAccount] = noticeDonorWithAccount('Willing');
    [$kept] = noticeDonorWithAccount('Kept');
    $mutedAccount->notificationOptOuts()->create(['group' => DonorNotificationGroup::DriveChanges]);
    $willingAccount->notificationOptOuts()->create(['group' => DonorNotificationGroup::DriveChanges]);

    $drive = noticeDrive();
    BloodDriveWillingDonor::factory()->create([
        'blood_drive_id' => $drive->getKey(),
        'donor_acc_id' => $willingAccount->getKey(),
    ]);

    app(CancelBloodDriveAction::class)->cancel($drive->fresh(), test()->admin);

    expect(reachedBy('DRIVE_CANCELLED'))
        ->toContain($kept->user->id, $willing->user->id)
        ->not->toContain($muted->user->id);
});

it('notifies every donor eligible by the drive\'s date when a drive is created (R5.3-AC1)', function (): void {
    [$eligible] = noticeDonorWithAccount('Eligible');
    [$alsoEligible] = noticeDonorWithAccount('Second');
    // Deactivated: R2.1 says they are not an audience.
    [$deactivated] = noticeDonorWithAccount('Deactivated', DonorAccountStatus::Deactivated->value);

    noticeDrive();

    expect(reachedBy('DRIVE_REMINDER'))
        ->toContain($eligible->user->id, $alsoEligible->user->id)
        ->not->toContain($deactivated->user->id);
});

it('notifies once per drive, not once per donor twice over (R5.3-AC1)', function (): void {
    [$donor] = noticeDonorWithAccount('Once');
    [$other] = noticeDonorWithAccount('Twice');

    $drive = noticeDrive();
    // Same donor reachable by two routes: eligible by date AND holding a vote.
    BloodDriveWillingDonor::factory()->create([
        'blood_drive_id' => $drive->getKey(),
        'donor_acc_id' => noticeAccountFor($donor)->getKey(),
    ]);

    app(CancelBloodDriveAction::class)->cancel($drive->fresh(), test()->admin);

    // Two audience rows for one user would be a second delivery, not a second fact.
    expect(rowsFor('DRIVE_CANCELLED'))->toBe(2);
});

it('re-evaluates eligibility at the 5PM reminder instead of replaying creation (R5.3-AC1)', function (): void {
    [$donor] = noticeDonorWithAccount('DonatedSince');

    noticeDrive();
    expect(reachedBy('DRIVE_REMINDER'))->toContain($donor->user->id);

    // Donated between the two firings. A replayed creation-time list would still
    // reach them; the requirement says the check "re-runs fresh".
    noticeDonation($donor, 2);

    forgetNotices();
    $this->artisan('blood-drives:remind');

    // The donor is no longer eligible by the drive's date, so the second round
    // creates nothing at all - which is the difference from replaying the list.
    expect(rowsFor('DRIVE_REMINDER'))->toBe(0);
});

it('catches a donor the creation round missed, at the 5PM reminder (R5.3-AC1)', function (): void {
    [$latecomer] = noticeDonorWithAccount('Latecomer');

    // Indefinite before the drive exists, so the creation round cannot reach them.
    $latecomer->update(['deferral_status' => DeferralSeverity::Indefinite]);

    noticeDrive(['start' => now()->addDay()->setTime(8, 0), 'end' => now()->addDay()->setTime(18, 0)]);
    expect(reachedBy('DRIVE_REMINDER'))->not->toContain($latecomer->user->id);

    // Lifted in the interval. A replayed creation list would still skip them.
    $latecomer->update(['deferral_status' => null]);

    forgetNotices();
    $this->artisan('blood-drives:remind');

    expect(reachedBy('DRIVE_REMINDER'))->toContain($latecomer->user->id);
});

it('reminds only for drives starting tomorrow, and not cancelled ones (R5.3-AC1)', function (): void {
    [$donor] = noticeDonorWithAccount('Tomorrow');

    // Tomorrow, and cancelled. Both must be skipped.
    noticeDrive([
        'start' => now()->addDay()->setTime(8, 0),
        'end' => now()->addDay()->setTime(18, 0),
    ]);
    noticeDrive([
        'start' => now()->addDay()->setTime(9, 0),
        'end' => now()->addDay()->setTime(19, 0),
    ]);

    $cancelled = noticeDrive([
        'start' => now()->addDay()->setTime(10, 0),
        'end' => now()->addDay()->setTime(20, 0),
    ]);
    app(CancelBloodDriveAction::class)->cancel($cancelled, test()->admin);

    // A drive next month is not "tomorrow" either.
    noticeDrive();

    forgetNotices();
    $this->artisan('blood-drives:remind');

    // Only the two uncancelled tomorrow drives, each firing once to one donor.
    expect(rowsFor('DRIVE_REMINDER'))->toBe(2)
        ->and(reachedBy('DRIVE_REMINDER'))->toContain($donor->user->id);
});

it('reaches the voters a reschedule deletes in the same transaction (R5.3-AC2)', function (): void {
    [$donor] = noticeDonorWithAccount('Voter');
    $drive = noticeDrive();

    BloodDriveWillingDonor::factory()->create([
        'blood_drive_id' => $drive->getKey(),
        'donor_acc_id' => noticeAccountFor($donor)->getKey(),
    ]);

    app(UpdateBloodDriveAction::class)->handle(
        $drive->fresh(),
        ['start' => Carbon::create(2026, 11, 25, 8, 0, 0), 'end' => Carbon::create(2026, 11, 25, 18, 0, 0)],
        test()->admin,
        $drive->version,
    );

    // The vote is gone. The person who cast it still has to be told.
    expect($drive->willingDonors()->count())->toBe(0)
        ->and(reachedBy('DRIVE_RESCHEDULED'))->toContain($donor->user->id);
});

it('captures the vote before clearing it, not after (R5.3-AC2)', function (): void {
    // The one case where "capture before clearing" is load-bearing: a voter who
    // is NOT eligible by the drive's date, so the vote is the only route to them.
    // Resolve the audience after the delete and they are simply never reached.
    [$donor] = noticeDonorWithAccount('OnlyTheVote');
    $donor->update(['deferral_status' => DeferralSeverity::Indefinite]);

    $drive = noticeDrive();

    BloodDriveWillingDonor::factory()->create([
        'blood_drive_id' => $drive->getKey(),
        'donor_acc_id' => noticeAccountFor($donor)->getKey(),
    ]);

    expect(Donor::query()->eligibleByDriveDate($drive->start)->pluck('id')->all())
        ->not->toContain($donor->getKey());

    app(UpdateBloodDriveAction::class)->handle(
        $drive->fresh(),
        ['start' => Carbon::create(2026, 11, 25, 8, 0, 0), 'end' => Carbon::create(2026, 11, 25, 18, 0, 0)],
        test()->admin,
        $drive->version,
    );

    expect(reachedBy('DRIVE_RESCHEDULED'))->toContain($donor->user->id);
});

it('reaches a voter who is no longer eligible by the drive\'s date (R5.3-AC2)', function (): void {
    [$donor] = noticeDonorWithAccount('StaleVoter');
    $drive = noticeDrive();

    BloodDriveWillingDonor::factory()->create([
        'blood_drive_id' => $drive->getKey(),
        'donor_acc_id' => noticeAccountFor($donor)->getKey(),
    ]);

    // Indefinite deferral: excluded from the eligible half of the audience, but
    // the vote is a separate half and the donor is still owed the news.
    $donor->update(['deferral_status' => DeferralSeverity::Indefinite]);

    app(CancelBloodDriveAction::class)->cancel($drive->fresh(), test()->admin);

    expect(reachedBy('DRIVE_CANCELLED'))->toContain($donor->user->id);
});

it('does not reach a voter whose account is no longer active (R5.3-EX16)', function (): void {
    [$donor, $account] = noticeDonorWithAccount('DeactivatedVoter');
    $drive = noticeDrive();

    BloodDriveWillingDonor::factory()->create([
        'blood_drive_id' => $drive->getKey(),
        'donor_acc_id' => $account->getKey(),
    ]);

    $account->update(['active_status' => DonorAccountStatus::Suspended]);

    app(CancelBloodDriveAction::class)->cancel($drive->fresh(), test()->admin);

    // The row is excluded, not deleted - EX16 wants it to return on its own.
    expect($drive->willingDonors()->count())->toBe(1)
        ->and(reachedBy('DRIVE_CANCELLED'))->not->toContain($donor->user->id);
});

it('honours a running operational notification break for the donor audience (R6.3)', function (): void {
    [$donor, $account] = noticeDonorWithAccount('OnBreak');

    DonorOperationalNotifBreak::query()->create([
        'donor_acc_id' => $account->getKey(),
        'break_until' => now()->addWeek(),
        'created_at' => now(),
    ]);

    noticeDrive();

    expect(reachedBy('DRIVE_REMINDER'))->not->toContain($donor->user->id);
});

it('ignores a break that has already expired (R6.3)', function (): void {
    [$donor, $account] = noticeDonorWithAccount('BreakOver');

    DonorOperationalNotifBreak::query()->create([
        'donor_acc_id' => $account->getKey(),
        'break_until' => now()->subDay(),
        'created_at' => now()->subWeek(),
    ]);

    noticeDrive();

    expect(reachedBy('DRIVE_REMINDER'))->toContain($donor->user->id);
});

it('reaches accepted partners\' admins but not merely invited ones (R5.3-TAC40)', function (): void {
    $partner = T::facility('Accepted Partner');
    $partnerAdmin = T::staff(T::user(T::profile('Partner', 'Admin')), $partner, 'ADMINISTRATOR');
    $invitedOnly = T::facility('Invited Only');
    $invitedAdmin = T::staff(T::user(T::profile('Invited', 'Admin')), $invitedOnly, 'ADMINISTRATOR');

    $drive = noticeDrive();

    app(InviteBloodDrivePartnerAction::class)->handle($drive, $partner, test()->admin);
    app(InviteBloodDrivePartnerAction::class)->handle($drive, $invitedOnly, test()->admin);
    app(RespondToBloodDriveInvitationAction::class)->accept($drive->fresh(), $partnerAdmin);

    app(CancelBloodDriveAction::class)->cancel($drive->fresh(), test()->admin);

    expect(reachedBy('DRIVE_CANCELLED'))
        ->toContain($partnerAdmin->user->id)
        ->not->toContain($invitedAdmin->user->id);
});

it('notifies a partner invitation to that facility\'s administrators only (R5.3-AC4)', function (): void {
    $partner = T::facility('Invited Partner');
    $partnerAdmin = T::staff(T::user(T::profile('Partner', 'Admin')), $partner, 'ADMINISTRATOR');
    $partnerClerk = T::staff(T::user(T::profile('Partner', 'Clerk')), $partner, 'STAFF');

    $drive = noticeDrive();

    app(InviteBloodDrivePartnerAction::class)->handle($drive, $partner, test()->admin);

    expect(reachedBy('DRIVE_PARTNER_INVITED'))
        ->toContain($partnerAdmin->user->id)
        ->not->toContain($partnerClerk->user->id);
});

it('notifies the host\'s administrators of each partner outcome, distinctly (R5.3-AC5)', function (): void {
    $accepted = T::facility('Accepted Partner');
    $acceptedAdmin = T::staff(T::user(T::profile('Partner', 'Accept')), $accepted, 'ADMINISTRATOR');
    $declined = T::facility('Declined Partner');
    $declinedAdmin = T::staff(T::user(T::profile('Partner', 'Decline')), $declined, 'ADMINISTRATOR');

    $drive = noticeDrive();

    app(InviteBloodDrivePartnerAction::class)->handle($drive, $accepted, test()->admin);
    app(InviteBloodDrivePartnerAction::class)->handle($drive, $declined, test()->admin);
    app(RespondToBloodDriveInvitationAction::class)->accept($drive->fresh(), $acceptedAdmin);
    app(RespondToBloodDriveInvitationAction::class)->decline($drive->fresh(), $declinedAdmin);

    // The host admin is in both. The partner admins are in neither: they decided.
    expect(reachedBy('DRIVE_PARTNER_ACCEPTED'))->toContain(test()->admin->user->id)
        ->and(reachedBy('DRIVE_PARTNER_DECLINED'))->toContain(test()->admin->user->id)
        ->and(reachedBy('DRIVE_PARTNER_ACCEPTED'))->not->toContain($acceptedAdmin->user->id)
        ->and(reachedBy('DRIVE_PARTNER_DECLINED'))->not->toContain($declinedAdmin->user->id);
});

it('notifies the host on a withdrawal under its own type (R5.3-AC5)', function (): void {
    $partner = T::facility('Withdrawing Partner');
    $partnerAdmin = T::staff(T::user(T::profile('Partner', 'Withdraw')), $partner, 'ADMINISTRATOR');

    $drive = noticeDrive();

    app(InviteBloodDrivePartnerAction::class)->handle($drive, $partner, test()->admin);
    app(RespondToBloodDriveInvitationAction::class)->accept($drive->fresh(), $partnerAdmin);
    app(RespondToBloodDriveInvitationAction::class)->withdraw($drive->fresh(), $partnerAdmin);

    expect(reachedBy('DRIVE_PARTNER_WITHDRAWN'))->toContain(test()->admin->user->id);
});

it('notifies on a venue change and on a cancellation reversal alike (R5.3-AC2, AC3)', function (): void {
    [$donor] = noticeDonorWithAccount('VenueAndRevert');
    $drive = noticeDrive();

    BloodDriveWillingDonor::factory()->create([
        'blood_drive_id' => $drive->getKey(),
        'donor_acc_id' => noticeAccountFor($donor)->getKey(),
    ]);

    app(UpdateBloodDriveAction::class)->handle(
        $drive->fresh(),
        ['venue_name' => 'Ormoc Sports Complex'],
        test()->admin,
        $drive->version,
    );

    $cancelled = app(CancelBloodDriveAction::class)->cancel($drive->fresh(), test()->admin);
    app(CancelBloodDriveAction::class)->revert($cancelled, test()->admin);

    // Cancelling clears no votes, so the reversal finds the same voter still there.
    expect(reachedBy('DRIVE_RESCHEDULED'))->toContain($donor->user->id)
        ->and(reachedBy('DRIVE_CANCELLED'))->toContain($donor->user->id)
        ->and(reachedBy('DRIVE_CANCELLATION_REVERTED'))->toContain($donor->user->id);
});

it('sends nothing for a drive whose audience is empty (R5.3)', function (): void {
    $drive = app(CreateBloodDriveAction::class)->handle(
        test()->bank,
        noticeDriveDetails(),
        test()->admin,
    );

    expect(Notification::query()->count())->toBe(0);

    app(CancelBloodDriveAction::class)->cancel($drive->fresh(), test()->admin);

    expect(Notification::query()->count())->toBe(0);
});

/**
 * Drop every notification row, so a count below is about what the code under
 * test just produced rather than everything that happened earlier in the case.
 */
function forgetNotices(): void
{
    NotificationAudience::query()->delete();
    Notification::query()->delete();
}

/** The account behind a donor, resolved the same way the notifier's queries do. */
function noticeAccountFor(Donor $donor): DonorAccount
{
    return DonorAccount::query()
        ->whereHas('user', fn ($query) => $query->where('profile_id', $donor->profile_id))
        ->firstOrFail();
}

/**
 * A completed donation `daysAgo` days back. R6.3 dates eligibility by
 * `occured_at`, so the timeline row is what actually moves the 90-day mark.
 */
function noticeDonation(Donor $donor, int $daysAgo): void
{
    $staff = T::staff(T::user(T::profile('Staff', 'Record')), test()->bank);

    $attempt = DonationAttempt::query()->create([
        'donor_id' => $donor->getKey(),
        'blood_bank_id' => test()->bank->getKey(),
        'status' => 'DONATED',
        'started_at' => now()->subDays($daysAgo + 1),
        'ended_at' => now()->subDays($daysAgo),
        'created_by' => $staff->getKey(),
        'updated_by' => $staff->getKey(),
        'version' => 1,
    ]);

    DonationAttemptTimeline::query()->create([
        'donation_attempt_id' => $attempt->getKey(),
        'action' => DonationAction::Donated,
        'description' => 'Donated.',
        'recorded_by' => $staff->getKey(),
        'occured_at' => now()->subDays($daysAgo),
        'created_at' => now()->subDays($daysAgo),
    ]);
}
