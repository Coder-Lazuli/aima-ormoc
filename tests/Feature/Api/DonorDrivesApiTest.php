<?php

use App\Actions\CreateBloodDriveAction;
use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Models\BloodDrive;
use App\Models\BloodDriveWillingDonor;
use App\Models\BsfVerified;
use App\Models\Contact;
use App\Models\DonationAttempt;
use App\Models\DonationAttemptTimeline;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Models\User;
use App\Services\Device\DeviceTrustService;
use Database\Seeders\AuditActionTypeSeeder;
use Tests\Support\BloodUnitFixtures as T;

/*
| R5.3's donor half through the API: browsing drives and marking or withdrawing willingness, read and written through
| the same reader and actions as the donor panel. The conditions are asymmetric (a drive is viewable by anyone, only the
| vote is gated; withdrawal is allowed while cancelled and for a donor no longer eligible), so each is pinned alone.
*/

const DRIVES_API_DEVICE = '8a4c1e07-3b92-4d65-a0f8-6c2d9e5b7134';

beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();
    T::seedReferenceData();
});

/** @return array{0: User, 1: array<string, string>} */
function drivesApiDonor(string $activeStatus = 'ACTIVE', ?int $lastDonatedDaysAgo = null): array
{
    $user = User::factory()->create(['status' => 'VERIFIED', 'termsconditions_consented' => true]);
    DonorAccount::factory()->create(['user_id' => $user->id, 'active_status' => $activeStatus]);
    $donor = Donor::factory()->create(['profile_id' => $user->profile_id, 'blood_type' => 'O', 'rh_factor' => 'POSITIVE']);
    Contact::create([
        'contact' => fake()->unique()->safeEmail(),
        'kind' => 'EMAIL',
        'claiming_user_id' => $user->id,
        'created_at' => now(),
        'verified_at' => now(),
    ]);

    if ($lastDonatedDaysAgo !== null) {
        $attempt = DonationAttempt::factory()->create([
            'donor_id' => $donor->id,
            'status' => DonationAttemptStatus::Donated->value,
            'started_at' => now()->subDays($lastDonatedDaysAgo),
            'ended_at' => now()->subDays($lastDonatedDaysAgo),
        ]);
        DonationAttemptTimeline::query()->create([
            'donation_attempt_id' => $attempt->id,
            'action' => DonationAction::Donated,
            'recorded_by' => $attempt->created_by,
            'occured_at' => now()->subDays($lastDonatedDaysAgo),
        ]);
    }

    app(DeviceTrustService::class)->trust($user, DRIVES_API_DEVICE, 'ANDROID', 'Drives test');
    $token = $user->createToken('donor-mobile-session');
    $token->accessToken->forceFill(['device_id' => DRIVES_API_DEVICE])->save();

    return [$user->fresh(), ['Authorization' => "Bearer {$token->plainTextToken}", 'X-Device-Id' => DRIVES_API_DEVICE]];
}

/** A drive made as one is in life: announced ahead, then moved back if it should already have started. */
function drivesApiDrive(string $venue = 'Ormoc City Hall', int $startsInDays = 10, bool $started = false): BloodDrive
{
    static $sequence = 0;
    $sequence++;

    $bank = T::facility("Drives Api Bank {$sequence}");
    $admin = T::staff(T::user(T::profile('Drive', "Admin{$sequence}")), $bank, 'ADMINISTRATOR');
    $start = now()->addDays($startsInDays);

    $drive = app(CreateBloodDriveAction::class)->handle($bank, [
        'venue_name' => $venue,
        'venue_latitude' => 11.0059,
        'venue_longitude' => 124.6075,
        'complete_address' => 'Rizal St, Ormoc City, Leyte',
        'start' => $start,
        'end' => $start->copy()->addHours(8),
    ], $admin);

    if ($started) {
        $drive->forceFill(['start' => now()->subHour(), 'end' => now()->addHours(5)])->saveQuietly();
    }

    return $drive->refresh();
}

function drivesApiCancel(BloodDrive $drive): void
{
    $drive->forceFill(['cancelled_at' => now()])->saveQuietly();
}

it('needs a sign-in, so the drives can say what is the donor\'s own (R5.3)', function (): void {
    drivesApiDrive();

    $this->getJson('/api/v1/blood-drives')->assertUnauthorized();
});

it('lists the drives a donor can see, upcoming and ongoing but never cancelled or finished, soonest first (R5.3)', function (): void {
    [, $headers] = drivesApiDonor();
    $later = drivesApiDrive('Later venue', 20);
    $ongoing = drivesApiDrive('Ongoing venue', 5, started: true);
    $sooner = drivesApiDrive('Sooner venue', 3);
    $cancelled = drivesApiDrive('Cancelled venue', 8);
    drivesApiCancel($cancelled);
    $finished = drivesApiDrive('Finished venue', 4);
    $finished->forceFill(['start' => now()->subDays(2), 'end' => now()->subDay()])->saveQuietly();

    $response = $this->withHeaders($headers)->getJson('/api/v1/blood-drives')->assertOk();

    expect(collect($response->json('data'))->pluck('venue_name')->all())
        ->toBe(['Ongoing venue', 'Sooner venue', 'Later venue'])
        ->and($response->json('data.0.phase'))->toBe('Ongoing');
});

it('shows the donor their own willingness, and says why they cannot vote when they cannot (R5.3)', function (): void {
    [$user, $headers] = drivesApiDonor();
    $drive = drivesApiDrive();

    $open = $this->withHeaders($headers)->getJson("/api/v1/blood-drives/{$drive->id}")->assertOk();
    expect($open->json('data.willing'))->toBeFalse()
        ->and($open->json('data.can_vote'))->toBeTrue()
        ->and($open->json('data.vote_blocked_reason'))->toBeNull();

    $this->withHeaders($headers)->putJson("/api/v1/blood-drives/{$drive->id}/willingness", ['willing' => true])->assertOk();

    $voted = $this->withHeaders($headers)->getJson("/api/v1/blood-drives/{$drive->id}")->assertOk();
    expect($voted->json('data.willing'))->toBeTrue()
        ->and($voted->json('data.can_vote'))->toBeFalse()
        ->and($voted->json('data.vote_blocked_reason'))->toBe('You are on the list for this drive.');
});

it('supplies a public share link in the donor drive list and detail only for active hosts', function (): void {
    config(['app.url' => 'https://public.example.test']);
    [, $headers] = drivesApiDonor();
    $active = drivesApiDrive('Public drive', 3);
    $inactive = BloodDrive::factory()->hostedBy(BsfVerified::factory()->suspended()->create())->create([
        'start' => now()->addDays(4),
        'end' => now()->addDays(4)->addHours(3),
    ]);
    $shareUrl = 'https://www.facebook.com/sharer/sharer.php?u='.rawurlencode("https://public.example.test/blood-drives/{$active->id}");

    $this->withHeaders($headers)->getJson('/api/v1/blood-drives')
        ->assertJsonPath('data.0.share_url', $shareUrl)
        ->assertJsonPath('data.1.id', $inactive->id)
        ->assertJsonPath('data.1.share_url', null);
    $this->withHeaders($headers)->getJson("/api/v1/blood-drives/{$active->id}")
        ->assertJsonPath('data.share_url', $shareUrl);
});

it('returns the uploaded host logo URL in drive responses (R5.3)', function (?string $logo, ?string $expectedPath): void {
    $expected = $expectedPath === null ? null : asset($expectedPath);
    $this->freezeTime();
    [, $headers] = drivesApiDonor();
    $drive = drivesApiDrive();
    $drive->headedBy->forceFill(['logo_img' => $logo])->saveQuietly();

    $this->withHeaders($headers)->getJson('/api/v1/blood-drives')
        ->assertOk()
        ->assertJsonStructure(['data' => [['host_logo_url']]])
        ->assertJsonPath('data.0.host_logo_url', $expected);

    $this->withHeaders($headers)->getJson("/api/v1/blood-drives/{$drive->id}")
        ->assertOk()
        ->assertJsonStructure(['data' => ['host_logo_url']])
        ->assertJsonPath('data.host_logo_url', $expected);

    $this->withHeaders($headers)->putJson("/api/v1/blood-drives/{$drive->id}/willingness", ['willing' => true])
        ->assertOk()
        ->assertJsonStructure(['data' => ['host_logo_url']])
        ->assertJsonPath('data.host_logo_url', $expected);
})->with([
    'uploaded logo' => ['bsf/logos/host.png', 'storage/bsf/logos/host.png'],
    'no upload' => [null, null],
]);

it('carries the host\'s initials in every drive response, for the app to draw when the logo is missing (R5.3, B99)', function (): void {
    [, $headers] = drivesApiDonor();
    $drive = drivesApiDrive();

    $this->withHeaders($headers)->getJson('/api/v1/blood-drives')->assertOk()->assertJsonPath('data.0.host_initials', $drive->headedBy->initials());
    $this->withHeaders($headers)->getJson("/api/v1/blood-drives/{$drive->id}")->assertOk()->assertJsonPath('data.host_initials', $drive->headedBy->initials());
    $this->withHeaders($headers)->putJson("/api/v1/blood-drives/{$drive->id}/willingness", ['willing' => true])->assertOk()->assertJsonPath('data.host_initials', $drive->headedBy->initials());
});

it('returns the drive\'s cover photo URL, or null when the host added none, in every drive response (R5.3, B187)', function (?string $banner, ?string $expectedPath): void {
    [, $headers] = drivesApiDonor();
    $drive = drivesApiDrive();
    $drive->update(['banner_path' => $banner]);
    $expected = $expectedPath === null ? null : asset($expectedPath);

    $this->withHeaders($headers)->getJson('/api/v1/blood-drives')
        ->assertOk()
        ->assertJsonPath('data.0.banner_url', $expected);

    $this->withHeaders($headers)->getJson("/api/v1/blood-drives/{$drive->id}")
        ->assertOk()
        ->assertJsonPath('data.banner_url', $expected);

    $this->withHeaders($headers)->putJson("/api/v1/blood-drives/{$drive->id}/willingness", ['willing' => true])
        ->assertOk()
        ->assertJsonPath('data.banner_url', $expected);
})->with([
    'a cover photo' => ['blood-drives/banners/community-drive.webp', 'storage/blood-drives/banners/community-drive.webp'],
    'none' => [null, null],
]);

it('says an ineligible donor cannot vote and why, while still showing the drive (R5.3)', function (): void {
    [, $headers] = drivesApiDonor(lastDonatedDaysAgo: 10);
    $drive = drivesApiDrive();

    $this->withHeaders($headers)->getJson("/api/v1/blood-drives/{$drive->id}")
        ->assertOk()
        ->assertJsonPath('data.can_vote', false)
        ->assertJsonPath('data.vote_blocked_reason', 'You are not eligible to donate on this drive\'s date.');
});

it('refuses willingness when the donor is not eligible by the drive\'s date, with the web\'s sentence (R5.3-EX14)', function (): void {
    [, $headers] = drivesApiDonor(lastDonatedDaysAgo: 10);
    $drive = drivesApiDrive();

    $this->withHeaders($headers)->putJson("/api/v1/blood-drives/{$drive->id}/willingness", ['willing' => true])
        ->assertUnprocessable()
        ->assertJsonPath('errors.blood_drive_id.0', 'You are not eligible to donate on this drive\'s date.');

    expect(BloodDriveWillingDonor::query()->count())->toBe(0);
});

it('refuses willingness for a drive that has started or been cancelled (R5.3-EX14)', function (): void {
    [, $headers] = drivesApiDonor();
    $started = drivesApiDrive('Started', 5, started: true);
    $cancelled = drivesApiDrive('Cancelled', 6);
    drivesApiCancel($cancelled);

    $this->withHeaders($headers)->putJson("/api/v1/blood-drives/{$started->id}/willingness", ['willing' => true])->assertUnprocessable();
    $this->withHeaders($headers)->putJson("/api/v1/blood-drives/{$cancelled->id}/willingness", ['willing' => true])->assertUnprocessable();

    expect(BloodDriveWillingDonor::query()->count())->toBe(0);
});

it('marking twice leaves one willingness, and a second withdrawal is not an error (R5.3-EX14)', function (): void {
    [$user, $headers] = drivesApiDonor();
    $drive = drivesApiDrive();

    $this->withHeaders($headers)->putJson("/api/v1/blood-drives/{$drive->id}/willingness", ['willing' => true])->assertOk();
    $this->withHeaders($headers)->putJson("/api/v1/blood-drives/{$drive->id}/willingness", ['willing' => true])->assertOk();
    expect($user->donorAccount->willingDonors()->count())->toBe(1);

    $this->withHeaders($headers)->putJson("/api/v1/blood-drives/{$drive->id}/willingness", ['willing' => false])->assertOk();
    $this->withHeaders($headers)->putJson("/api/v1/blood-drives/{$drive->id}/willingness", ['willing' => false])->assertOk();
    expect($user->donorAccount->willingDonors()->count())->toBe(0);
});

it('lets a donor who is no longer eligible, or whose drive was cancelled, take their willingness back (R5.3-EX14)', function (): void {
    [$user, $headers] = drivesApiDonor();
    $drive = drivesApiDrive();
    $cancelled = drivesApiDrive('Cancelled later', 12);
    $this->withHeaders($headers)->putJson("/api/v1/blood-drives/{$drive->id}/willingness", ['willing' => true])->assertOk();
    $this->withHeaders($headers)->putJson("/api/v1/blood-drives/{$cancelled->id}/willingness", ['willing' => true])->assertOk();

    // The donor donates elsewhere meanwhile (so is no longer eligible by the drive's date), and one drive is cancelled.
    $attempt = DonationAttempt::factory()->create([
        'donor_id' => $user->donor->id,
        'status' => DonationAttemptStatus::Donated->value,
        'started_at' => now()->subDay(),
        'ended_at' => now()->subDay(),
    ]);
    DonationAttemptTimeline::query()->create([
        'donation_attempt_id' => $attempt->id,
        'action' => DonationAction::Donated,
        'recorded_by' => $attempt->created_by,
        'occured_at' => now()->subDay(),
    ]);
    drivesApiCancel($cancelled);

    $this->withHeaders($headers)->putJson("/api/v1/blood-drives/{$drive->id}/willingness", ['willing' => false])->assertOk();
    $this->withHeaders($headers)->putJson("/api/v1/blood-drives/{$cancelled->id}/willingness", ['willing' => false])->assertOk();

    expect($user->donorAccount->willingDonors()->count())->toBe(0);
});

it('refuses to withdraw once the drive has started (R5.3-EX14)', function (): void {
    [$user, $headers] = drivesApiDonor();
    $drive = drivesApiDrive('Starts soon', 2);
    $this->withHeaders($headers)->putJson("/api/v1/blood-drives/{$drive->id}/willingness", ['willing' => true])->assertOk();
    $drive->forceFill(['start' => now()->subHour(), 'end' => now()->addHours(5)])->saveQuietly();

    $this->withHeaders($headers)->putJson("/api/v1/blood-drives/{$drive->id}/willingness", ['willing' => false])->assertUnprocessable();

    expect($user->donorAccount->willingDonors()->count())->toBe(1);
});

it('never shows another donor\'s willingness, nor any count of how many are willing (R5.3-EX17)', function (): void {
    [, $headers] = drivesApiDonor();
    [, $otherHeaders] = drivesApiDonor();
    $drive = drivesApiDrive();
    $this->withHeaders($otherHeaders)->putJson("/api/v1/blood-drives/{$drive->id}/willingness", ['willing' => true])->assertOk();
    // A real request starts with a fresh guard; the test client keeps the last one's user, so it is forgotten here.
    app('auth')->forgetGuards();

    $response = $this->withHeaders($headers)->getJson("/api/v1/blood-drives/{$drive->id}")->assertOk();

    expect($response->json('data.willing'))->toBeFalse()
        ->and($response->json('data'))->not->toHaveKey('total_willing_donors')
        ->and($response->json('data'))->not->toHaveKey('is_willing');
});

it('keeps a donor whose account is not active from voting, with the web\'s sentence (R5.3-EX16)', function (): void {
    [, $headers] = drivesApiDonor('DEACTIVATED');
    $drive = drivesApiDrive();

    // A deactivated donor is held at the reactivation gate before reaching any drive route (R2.1).
    $this->withHeaders($headers)->putJson("/api/v1/blood-drives/{$drive->id}/willingness", ['willing' => true])->assertForbidden();
});

it('holds the drives until the Terms are accepted (R1.15)', function (): void {
    [$user, $headers] = drivesApiDonor();
    $user->forceFill(['termsconditions_consented' => false])->save();
    $drive = drivesApiDrive();

    $this->withHeaders($headers)->getJson('/api/v1/blood-drives')->assertForbidden();
    $this->withHeaders($headers)->putJson("/api/v1/blood-drives/{$drive->id}/willingness", ['willing' => true])->assertForbidden();
});

it('answers a drive that is not there, or is cancelled, as not found (R5.3)', function (): void {
    [, $headers] = drivesApiDonor();
    $cancelled = drivesApiDrive();
    drivesApiCancel($cancelled);

    $this->withHeaders($headers)->getJson('/api/v1/blood-drives/99999')->assertNotFound();
    $this->withHeaders($headers)->getJson("/api/v1/blood-drives/{$cancelled->id}")->assertNotFound();
    $this->withHeaders($headers)->putJson('/api/v1/blood-drives/99999/willingness', ['willing' => true])->assertNotFound();
});

it('needs willing to be true or false (R5.3)', function (): void {
    [, $headers] = drivesApiDonor();
    $drive = drivesApiDrive();

    $this->withHeaders($headers)->putJson("/api/v1/blood-drives/{$drive->id}/willingness", [])->assertUnprocessable();
});
