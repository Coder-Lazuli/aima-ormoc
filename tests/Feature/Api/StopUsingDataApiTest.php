<?php

use App\Enums\DonationAttemptStatus;
use App\Enums\DonorAccountStatus;
use App\Enums\ProfileBlockStatus;
use App\Models\AppAdminAccount;
use App\Models\Audit;
use App\Models\Contact;
use App\Models\DonationAttempt;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Models\Notification;
use App\Models\Profile;
use App\Models\User;
use App\Services\Device\DeviceTrustService;
use Database\Seeders\AuditActionTypeSeeder;
use Database\Seeders\NotificationTypeSeeder;
use Illuminate\Support\Facades\Cache;

const PRIVACY_API_DEVICE = '2b7e9c41-5d03-4a68-b1f4-8e6a0d3c7f95';

beforeEach(function (): void {
    Cache::flush();
    (new AuditActionTypeSeeder)->run();
    (new NotificationTypeSeeder)->run();
});

/** @return array{0: User, 1: array<string, string>} */
function privacyApiDonor(array $profile = []): array
{
    $user = User::factory()->create([
        'password' => bcrypt('password'),
        'status' => 'VERIFIED',
        'termsconditions_consented' => true,
    ]);
    if ($profile !== []) {
        $user->profile->update($profile);
    }
    DonorAccount::factory()->create(['user_id' => $user->id, 'active_status' => 'ACTIVE']);
    Donor::factory()->create(['profile_id' => $user->profile_id]);
    Contact::create([
        'contact' => fake()->unique()->safeEmail(),
        'kind' => 'EMAIL',
        'claiming_user_id' => $user->id,
        'created_at' => now(),
        'verified_at' => now(),
    ]);

    app(DeviceTrustService::class)->trust($user, PRIVACY_API_DEVICE, 'ANDROID', 'Privacy test');
    $token = $user->createToken('donor-mobile-session');
    $token->accessToken->forceFill(['device_id' => PRIVACY_API_DEVICE])->save();

    return [$user, ['Authorization' => "Bearer {$token->plainTextToken}", 'X-Device-Id' => PRIVACY_API_DEVICE]];
}

it("gives the donor's own recorded details, as the Account page shows them, and nobody else's (R4.3)", function (): void {
    [, $headers] = privacyApiDonor(['sex' => 'FEMALE', 'birthdate' => '1999-04-02']);
    [$other] = privacyApiDonor(['sex' => 'MALE', 'birthdate' => '1980-01-01']);

    $response = $this->withHeaders($headers)->getJson('/api/v1/donor/personal-information')->assertOk();

    expect($response->json('sex'))->toBe('FEMALE')
        ->and($response->json('birthdate'))->toBe('1999-04-02')
        ->and($response->json('full_name'))->not->toBe('')
        ->and($response->json('address'))->not->toBeNull()
        ->and(json_encode($response->json()))->not->toContain($other->profile->last_name);
});

it('leaves a birthdate that was never recorded empty instead of failing (R4.3)', function (): void {
    [, $headers] = privacyApiDonor(['birthdate' => null]);

    $this->withHeaders($headers)->getJson('/api/v1/donor/personal-information')
        ->assertOk()
        ->assertJsonPath('birthdate', null);
});

it('blocks the donor\'s own profile with the right password: every access suspended, the visit ended, the app signed out (R2.11, R2.2)', function (): void {
    [$user, $headers] = privacyApiDonor();
    $other = privacyApiDonor();
    $attempt = DonationAttempt::factory()->create([
        'donor_id' => Donor::query()->where('profile_id', $user->profile_id)->value('id'),
        'status' => DonationAttemptStatus::WaitingExamination,
        'ended_at' => null,
    ]);
    $version = $user->donorAccount->version;

    $this->withHeaders($headers)->postJson('/api/v1/donor/stop-using-data', ['password' => 'password'])
        ->assertOk()
        ->assertJsonStructure(['message']);

    $user = $user->fresh();
    $audit = Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'PROFILE_BLOCKED'))->sole();

    expect($user->profile->block_status)->toBe(ProfileBlockStatus::Blocked)
        ->and($user->donorAccount->active_status)->toBe(DonorAccountStatus::Suspended)
        ->and($user->donorAccount->version)->toBeGreaterThan($version)
        ->and($attempt->fresh()->ended_at)->not->toBeNull()
        ->and($audit->actor_id)->toBe($user->id)
        ->and($audit->details['self'])->toBeTrue()
        ->and(Notification::query()->count())->toBeGreaterThan(0)
        // Signed out at once: every app session is gone, not only on the next request.
        ->and($user->tokens()->count())->toBe(0)
        // Another donor is untouched.
        ->and($other[0]->fresh()->profile->block_status)->toBe(ProfileBlockStatus::Active)
        ->and($other[0]->tokens()->count())->toBe(1);
});

it('blocks nothing when the password is wrong, and says so under the password (R2.11)', function (): void {
    [$user, $headers] = privacyApiDonor();

    $this->withHeaders($headers)->postJson('/api/v1/donor/stop-using-data', ['password' => 'incorrect-password'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['password']);

    expect($user->profile->fresh()->block_status)->toBe(ProfileBlockStatus::Active)
        ->and($user->tokens()->count())->toBe(1)
        ->and(Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'PROFILE_BLOCKED'))->count())->toBe(0);
});

it('counts wrong guesses with the web\'s five a minute, so even the right password is then refused (R2.11)', function (): void {
    [$user, $headers] = privacyApiDonor();

    foreach (range(1, 5) as $_) {
        $this->withHeaders($headers)->postJson('/api/v1/donor/stop-using-data', ['password' => 'incorrect-password'])
            ->assertUnprocessable();
    }

    $this->withHeaders($headers)->postJson('/api/v1/donor/stop-using-data', ['password' => 'password'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['password']);

    expect($user->profile->fresh()->block_status)->toBe(ProfileBlockStatus::Active);
});

it('refuses the last active App Administrator, who would leave nobody to lift the block, and changes nothing (R2.11)', function (): void {
    [$user, $headers] = privacyApiDonor();
    AppAdminAccount::create(['user_id' => $user->id, 'suspended' => false]);

    $this->withHeaders($headers)->postJson('/api/v1/donor/stop-using-data', ['password' => 'password'])
        ->assertStatus(409)
        ->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'last active App Administrator'));

    expect($user->profile->fresh()->block_status)->toBe(ProfileBlockStatus::Active)
        ->and($user->donorAccount->fresh()->active_status)->toBe(DonorAccountStatus::Active)
        ->and($user->tokens()->count())->toBe(1);
});

it('holds both until the Terms are accepted, as the web does (R1.15)', function (): void {
    [$user, $headers] = privacyApiDonor();
    $user->forceFill(['termsconditions_consented' => false])->save();

    $this->withHeaders($headers)->getJson('/api/v1/donor/personal-information')->assertForbidden();
    $this->withHeaders($headers)->postJson('/api/v1/donor/stop-using-data', ['password' => 'password'])->assertForbidden();

    expect(Profile::query()->whereKey($user->profile_id)->value('block_status'))->not->toBe(ProfileBlockStatus::Blocked->value);
});
