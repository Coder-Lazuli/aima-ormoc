<?php

use App\Actions\CreateBloodRequestAction;
use App\Actions\EditBloodRequestAction;
use App\Actions\PublishBloodRequestAction;
use App\Enums\DeferralSeverity;
use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Enums\DonorAccountStatus;
use App\Enums\DonorNotificationGroup;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\DonationAttempt;
use App\Models\DonationAttemptTimeline;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Models\DonorOperationalNotifBreak;
use App\Models\Notification;
use App\Models\NotificationAudience;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;
use Tests\Support\BloodUnitFixtures as T;

/*
| R6.2 - telling the donors a published blood request actually concerns.
|
| One-shot by construction: the emitter hangs off the published_at
| NULL -> NOT NULL transition, and publishing is one-way, so there is no
| recurring path to test. What these cover is the audience that single
| transition resolves to, plus the one re-entry point v13 names - raising
| is_emergency afterwards.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->staff = T::staff(T::user(T::profile('Clerk', 'Blood')), $this->bank, 'ADMINISTRATOR');
});

/**
 * A donor account in whatever state the test needs. Returned as the user,
 * because the notification audience is keyed by user.
 */
function matchDonor(
    BsfVerified $bank,
    BsfStaffAccount $staff,
    ?string $bloodType = 'O',
    string $rhFactor = 'POSITIVE',
    ?DeferralSeverity $deferral = null,
    ?string $deferredUntil = null,
    DonorAccountStatus $accountStatus = DonorAccountStatus::Active,
    ?CarbonInterface $lastDonatedAt = null,
    ?CarbonInterface $breakUntil = null,
): User {
    $user = T::user(T::profile());

    $donor = Donor::factory()->create([
        'profile_id' => $user->profile_id,
        'blood_type' => $bloodType,
        'rh_factor' => $bloodType === null ? null : $rhFactor,
        'deferral_status' => $deferral?->value,
        'deferred_until' => $deferredUntil,
    ]);

    $account = DonorAccount::factory()->create([
        'id' => (string) Str::uuid(),
        'user_id' => $user->id,
        'active_status' => $accountStatus->value,
        'created_by' => $user->id,
    ]);

    if ($breakUntil !== null) {
        DonorOperationalNotifBreak::create([
            'donor_acc_id' => $account->id,
            'break_until' => $breakUntil,
        ]);
    }

    if ($lastDonatedAt !== null) {
        $attempt = DonationAttempt::factory()->create([
            'donor_id' => $donor->id,
            'blood_bank_id' => $bank->getKey(),
            'status' => DonationAttemptStatus::Donated,
            // The last donation is the attempt's own ended_at, the same moment as its entry's.
            'started_at' => $lastDonatedAt->copy()->subHour(),
            'ended_at' => $lastDonatedAt,
        ]);

        DonationAttemptTimeline::create([
            'donation_attempt_id' => $attempt->id,
            'action' => DonationAction::Donated,
            'recorded_by' => $staff->getKey(),
            'occured_at' => $lastDonatedAt,
        ]);
    }

    return $user;
}

function publishRequest(BsfStaffAccount $staff, string $bloodType = 'O', string $rhFactor = 'POSITIVE', array $slots = [['component' => 'WHOLE_BLOOD', 'quantity' => 2]])
{
    $request = app(CreateBloodRequestAction::class)->handle([
        'physician' => ppl('Dr. Lorna Reyes', physician: true, facilityId: (int) $staff->bsf_verified_id),
        'patient' => ppat('Maria Dela Cruz', facilityId: (int) $staff->bsf_verified_id),
        'blood_type' => $bloodType,
        'rh_factor' => $rhFactor,
        'is_emergency' => false,
        'slots' => $slots,
    ], $staff);

    return app(PublishBloodRequestAction::class)->handle($request, $staff, $request->version);
}

/**
 * The users holding a BLOOD_REQUEST_MATCH for the published request - empty
 * when nobody matched, which is why the exclusion tests read the same way as
 * a positive one rather than needing a "no notification exists" branch.
 */
function matchedUsers(): array
{
    return NotificationAudience::query()
        ->whereIn('notification_id', Notification::query()
            ->whereHas('type', fn ($query) => $query->where('code', 'BLOOD_REQUEST_MATCH'))
            ->select('notifications.id'))
        ->pluck('user_id')
        ->all();
}

it('notifies every active, eligible, compatible donor account once', function (): void {
    $exact = matchDonor($this->bank, $this->staff);
    $untyped = matchDonor($this->bank, $this->staff, bloodType: null);
    matchDonor($this->bank, $this->staff, 'O', 'NEGATIVE');
    matchDonor($this->bank, $this->staff, 'A', 'POSITIVE');

    publishRequest($this->staff);

    expect(matchedUsers())->toEqualCanonicalizing([$exact->id, $untyped->id])
        // One notification row, fanned out to an audience - not one per donor.
        ->and(Notification::query()->count())->toBe(1);
});

it('notifies only the donors of exactly the request\'s blood type and Rh, whatever it asks for (R6.2)', function (): void {
    $sameType = matchDonor($this->bank, $this->staff, 'A', 'POSITIVE');
    matchDonor($this->bank, $this->staff, 'O', 'NEGATIVE');
    matchDonor($this->bank, $this->staff, 'A', 'NEGATIVE');
    matchDonor($this->bank, $this->staff, 'B', 'POSITIVE');

    publishRequest($this->staff, 'A', 'POSITIVE', [['component' => 'PACKED_RBC', 'quantity' => 1]]);

    expect(matchedUsers())->toEqualCanonicalizing([$sameType->id]);
});
it('notifies only the same type for a whole blood request, whatever the chart allows for red cells (R6.2, B89)', function (): void {
    $sameType = matchDonor($this->bank, $this->staff, 'A', 'POSITIVE');
    matchDonor($this->bank, $this->staff, 'O', 'NEGATIVE');

    publishRequest($this->staff, 'A', 'POSITIVE');

    expect(matchedUsers())->toEqualCanonicalizing([$sameType->id]);
});

it('carries the request reference and no patient identity', function (): void {
    matchDonor($this->bank, $this->staff);
    $request = publishRequest($this->staff);

    $payload = Notification::query()->sole()->notification;

    expect($payload['request_id'])->toBe($request->getKey())
        ->and(collect($payload)->keys()->filter(fn ($key) => str_contains($key, 'patient'))->all())->toBe([])
        ->and(json_encode($payload))->not->toContain('Dela Cruz')
        ->and(json_encode($payload))->not->toContain('Maria');
});

it('excludes a hard-deferred donor', function (DeferralSeverity $deferral): void {
    matchDonor($this->bank, $this->staff, deferral: $deferral);

    publishRequest($this->staff);

    expect(matchedUsers())->toBe([]);
})->with([DeferralSeverity::Indefinite, DeferralSeverity::Permanent]);

it('excludes a donor whose temporary deferral has not lapsed', function (): void {
    matchDonor($this->bank, $this->staff, deferral: DeferralSeverity::Temporary, deferredUntil: '2999-01-01');

    publishRequest($this->staff);

    expect(matchedUsers())->toBe([]);
});

it('includes a donor whose temporary deferral has lapsed', function (): void {
    matchDonor($this->bank, $this->staff, deferral: DeferralSeverity::Temporary, deferredUntil: now()->subDay()->toDateString());

    publishRequest($this->staff);

    expect(matchedUsers())->toHaveCount(1);
});

it('excludes a donor still inside the 90-day interval', function (): void {
    // Pinned before 17:00 on purpose. R6.2-TAC2 widens the match window by a
    // day from 17:00, because the donor's own R6.3 reminder has already gone
    // out by then — so a donor 89 days out is *correctly* matched after 17:00.
    // Without this the test only passed when the suite happened to run in the
    // morning. The 17:00 boundary is covered on purpose by the two tests below.
    $this->travelTo(now()->setTime(10, 0));
    matchDonor($this->bank, $this->staff, lastDonatedAt: now()->subDays(89));

    publishRequest($this->staff);

    expect(matchedUsers())->toBe([]);
});

it('includes a donor whose 90-day mark is tomorrow, once 17:00 has passed', function (): void {
    $this->travelTo(now()->setTime(17, 0));
    matchDonor($this->bank, $this->staff, lastDonatedAt: now()->subDays(89)->startOfDay());

    publishRequest($this->staff);

    expect(matchedUsers())->toHaveCount(1);
});

it('excludes that same donor before 17:00, when no reminder has fired yet', function (): void {
    $this->travelTo(now()->setTime(16, 59));
    matchDonor($this->bank, $this->staff, lastDonatedAt: now()->subDays(89)->startOfDay());

    publishRequest($this->staff);

    expect(matchedUsers())->toBe([]);
});

it('excludes a suspended account and one with an operational notification break', function (): void {
    matchDonor($this->bank, $this->staff, accountStatus: DonorAccountStatus::Suspended);
    matchDonor($this->bank, $this->staff, breakUntil: now()->addDay());

    publishRequest($this->staff);

    expect(matchedUsers())->toBe([]);
});

it('includes a donor whose break has already expired', function (): void {
    matchDonor($this->bank, $this->staff, breakUntil: now()->subMinute());

    publishRequest($this->staff);

    expect(matchedUsers())->toHaveCount(1);
});

it('leaves out a donor who switched off Blood requests (R6.4)', function (): void {
    $muted = matchDonor($this->bank, $this->staff);
    $kept = matchDonor($this->bank, $this->staff);
    $muted->donorAccount->notificationOptOuts()->create(['group' => DonorNotificationGroup::BloodRequests]);

    publishRequest($this->staff);

    expect(matchedUsers())->toBe([$kept->id]);
});

it('re-notifies nobody when the emergency flag is raised afterwards', function (): void {
    matchDonor($this->bank, $this->staff);
    $request = publishRequest($this->staff);

    app(EditBloodRequestAction::class)->handle($request, $this->staff, ['is_emergency' => true]);

    expect(Notification::query()->count())->toBe(1);
});
