<?php

use App\Models\DonationAttempt;
use Carbon\Carbon;
use Database\Factories\RegisteredLocation;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::create(2026, 9, 22, 12, 0, 0));
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function makeInactiveDonor($updatedAt = null, array $attemptsAt = []): array
{
    // profiles carries a unique index over the whole identity tuple, so two
    // calls in one test need distinct rows. Nudging the birthdate keeps the
    // names stable for anything that asserts on them.
    static $sequence = 0;
    $sequence++;

    $profileId = DB::table('profiles')->insertGetId([
        'profile_img' => null,
        'last_name' => 'Doe',
        'first_name' => 'Jane',
        'middle_name' => 'Marie',
        'suffix' => 'Jr',
        'sex' => 'FEMALE',
        'birthdate' => now()->subYears(30 + $sequence)->toDateString(),
        // NOT NULL FK; the migrations create the registered-location tables but
        // populate none of them, so borrow the shared chain.
        'barangay_id' => RegisteredLocation::barangayId(),
    ]);

    $userId = DB::table('users')->insertGetId([
        'profile_id' => $profileId,
        'password' => bcrypt('password'),
    ]);

    $contactAddress = "jane.doe.{$sequence}@example.com";

    $contactId = DB::table('contacts')->insertGetId([
        // contacts.contact is unique, so two calls in one test need distinct
        // addresses.
        'contact' => $contactAddress,
        'kind' => 'EMAIL',
        'claim_otp' => '123456',
        'claim_otp_expiry' => now()->addMinutes(5),
        'claiming_user_id' => $userId,
        'user_claimed_at' => now(),
        'verified_at' => now(),
    ]);

    $donorId = DB::table('donors')->insertGetId([
        'profile_id' => $profileId,
        'blood_type' => 'O',
        'updated_at' => $updatedAt ?? now(),
    ]);

    foreach ($attemptsAt as $startedAt) {
        // blood_bank_id / created_by / updated_by are NOT NULL FKs, so this
        // needs a real facility and staff account behind it. ended_at is set
        // because a partial unique index allows only one *open* attempt per
        // donor, and these are all historical donations.
        DonationAttempt::factory()->create([
            'donor_id' => $donorId,
            'started_at' => $startedAt,
            'ended_at' => Carbon::parse($startedAt)->addHour(),
        ]);
    }

    return [
        'donor_id' => $donorId,
        'profile_id' => $profileId,
        'user_id' => $userId,
        'contact_id' => $contactId,
        'contact' => $contactAddress,
    ];
}

function withAuditCopy(string $subjectType, int $subjectId, ?string $description = null, ?int $actorId = null): int
{
    $actionId = DB::table('audit_action_types')->insertGetId(['code' => "TYPE_{$subjectType}_{$subjectId}"]);

    return DB::table('audits')->insertGetId([
        // actor_id is a real foreign key to users, so it has to name a user
        // that exists rather than an arbitrary id.
        'actor_id' => $actorId,
        'subject_type' => $subjectType,
        'subject_id' => $subjectId,
        'action_id' => $actionId,
        'description' => $description ?? 'Copied identity record with full name and contact details',
        'details' => json_encode(['profile_id' => $subjectId, 'case_number' => 42]),
        'created_at' => now(),
    ]);
}

it('anonymizes identity of a donor whose last donation is over 10 years old', function (): void {
    $donor = makeInactiveDonor(attemptsAt: [now()->subYears(11), now()->subYears(10)->subMinute()]);

    $this->artisan('donor-data:anonymize')->assertSuccessful();

    $profile = DB::table('profiles')->find($donor['profile_id']);
    $contact = DB::table('contacts')->find($donor['contact_id']);
    expect($profile->last_name)->toBeNull()
        ->and($profile->first_name)->toBeNull()
        ->and($profile->middle_name)->toBeNull()
        ->and($profile->suffix)->toBeNull()
        ->and($profile->birthdate)->toBeNull()
        ->and($contact->contact)->toBeNull()
        ->and($contact->claim_otp)->toBeNull()
        ->and($contact->verified_at)->toBeNull()
        ->and((string) $profile->sex)->toBe('FEMALE');
});

it('keeps a donor with donation activity within the last 10 years', function (): void {
    $donor = makeInactiveDonor(attemptsAt: [now()->subYears(10)->addMinute()]);

    $this->artisan('donor-data:anonymize')->assertSuccessful();

    $profile = DB::table('profiles')->find($donor['profile_id']);
    $contact = DB::table('contacts')->find($donor['contact_id']);
    expect($profile->last_name)->toBe('Doe')
        ->and($contact->contact)->toBe($donor['contact']);
});

it('ages out a donor with no attempts after 10 years without identity updates', function (): void {
    $donor = makeInactiveDonor(updatedAt: now()->subYears(10)->subMinute());

    $this->artisan('donor-data:anonymize')->assertSuccessful();

    $profile = DB::table('profiles')->find($donor['profile_id']);
    expect($profile->last_name)->toBeNull();
});

it('keeps a donor with no attempts whose record was updated recently', function (): void {
    $donor = makeInactiveDonor(updatedAt: now()->subYears(10)->addMinute());

    $this->artisan('donor-data:anonymize')->assertSuccessful();

    $profile = DB::table('profiles')->find($donor['profile_id']);
    expect($profile->last_name)->toBe('Doe');
});

it('does not age out a donor with an older attempt when a newer attempt exists', function (): void {
    $donor = makeInactiveDonor(attemptsAt: [now()->subYears(11), now()->subMonths(6)]);

    $this->artisan('donor-data:anonymize')->assertSuccessful();

    $profile = DB::table('profiles')->find($donor['profile_id']);
    expect($profile->last_name)->toBe('Doe');
});

it('coupled-scrubs audit copies for the anonymized profiles, users, donors, and contacts', function (): void {
    $donor = makeInactiveDonor(attemptsAt: [now()->subYears(12)]);
    $other = makeInactiveDonor(attemptsAt: [now()->subMonths(2)]);

    $scrubbed = [
        'profiles' => withAuditCopy('profiles', $donor['profile_id'], actorId: $donor['user_id']),
        'users' => withAuditCopy('users', $donor['user_id'], actorId: $donor['user_id']),
        'donors' => withAuditCopy('donors', $donor['donor_id'], actorId: $donor['user_id']),
        'contacts' => withAuditCopy('contacts', $donor['contact_id'], actorId: $donor['user_id']),
    ];
    $kept = withAuditCopy('profiles', $other['profile_id'], actorId: $other['user_id']);

    $this->artisan('donor-data:anonymize')->assertSuccessful();

    foreach ($scrubbed as $id) {
        $row = DB::table('audits')->find($id);
        expect($row->description)->toBeNull()
            ->and($row->details)->toBeNull()
            ->and($row->id)->not->toBeNull();
    }
    $keptRow = DB::table('audits')->find($kept);
    expect($keptRow->description)->not->toBeNull()
        ->and(json_decode($keptRow->details, true))->toBe(['profile_id' => $other['profile_id'], 'case_number' => 42]);
});

it('succeeds as a no-op when nothing is eligible', function (): void {
    makeInactiveDonor(attemptsAt: [now()->subMonths(2)]);

    $this->artisan('donor-data:anonymize')->assertSuccessful();

    expect(DB::table('profiles')->whereNull('last_name')->count())->toBe(0);
});
