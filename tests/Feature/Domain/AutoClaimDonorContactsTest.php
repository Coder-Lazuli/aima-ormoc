<?php

use App\Actions\AutoClaimDonorContactsAction;
use App\Models\Audit;
use App\Models\Contact;
use App\Models\Donor;
use App\Models\DonorClaimedContact;
use App\Models\Profile;
use App\Models\User;
use Database\Seeders\AuditActionTypeSeeder;

beforeEach(function (): void {

    (new AuditActionTypeSeeder)->run();
});
function autoClaimDonor(array $contactValues = []): Donor
{
    $profile = Profile::factory()->create(['first_name' => 'Juan', 'last_name' => 'Dela Cruz']);

    $donor = Donor::factory()->create(['profile_id' => $profile->id]);

    foreach ($contactValues as $value) {
        $contact = Contact::create(['contact' => $value, 'kind' => 'EMAIL']);
        DonorClaimedContact::create(['contact_id' => $contact->id, 'donor_id' => $donor->id]);
    }

    return $donor;
}

function autoClaimUser(Donor $donor): User
{
    return User::factory()->create([
        'profile_id' => $donor->profile_id,
        'password' => 'password',
        'status' => 'UNVERIFIED',
    ]);
}

it('auto-claims donor-only contacts for the newly registered user', function (): void {
    $donor = autoClaimDonor(['solo@example.com', 'other@example.com']);
    $user = autoClaimUser($donor);

    $claimed = app(AutoClaimDonorContactsAction::class)->handle($user);

    expect($claimed->pluck('contact')->all())->toBe(['solo@example.com', 'other@example.com']);

    foreach ($claimed as $contact) {
        expect($contact->fresh()->claiming_user_id)->toBe($user->id)
            ->and($contact->fresh()->user_claimed_at)->not->toBeNull()
            ->and($contact->fresh()->verified_at)->toBeNull();
    }
});

it('audits each auto-claim as a system event against the user', function (): void {
    $donor = autoClaimDonor(['solo@example.com']);
    $user = autoClaimUser($donor);
    $contact = Contact::query()->where('contact', 'solo@example.com')->firstOrFail();

    app(AutoClaimDonorContactsAction::class)->handle($user);

    $audit = Audit::query()
        ->whereHas('action', fn ($query) => $query->where('code', 'CONTACT_CLAIMED'))
        ->where('subject_type', 'users')
        ->where('subject_id', $user->id)
        ->firstOrFail();

    expect($audit->is_system)->toBeTrue()
        ->and($audit->actor_id)->toBeNull()
        ->and($audit->details)->toEqualCanonicalizing(['contact_id' => $contact->id, 'kind' => 'EMAIL', 'donor_id' => $donor->id]);
});

it('excludes a contact also claimed by a different donor', function (): void {
    $donor = autoClaimDonor(['shared@example.com', 'solo@example.com']);
    $otherDonorProfile = Profile::factory()->create(['first_name' => 'Other', 'last_name' => 'Donor']);
    $otherDonor = Donor::factory()->create(['profile_id' => $otherDonorProfile->id]);

    $shared = Contact::query()->where('contact', 'shared@example.com')->firstOrFail();
    DonorClaimedContact::create(['contact_id' => $shared->id, 'donor_id' => $otherDonor->id]);

    $user = autoClaimUser($donor);

    $claimed = app(AutoClaimDonorContactsAction::class)->handle($user);

    expect($claimed->pluck('contact')->all())->toBe(['solo@example.com'])
        ->and($shared->fresh()->claiming_user_id)->toBeNull();
});

it('excludes a contact already claimed by a different user even when verified', function (): void {
    $donor = autoClaimDonor(['verified-taken@example.com', 'solo@example.com']);
    $otherProfile = Profile::factory()->create(['first_name' => 'Other', 'last_name' => 'Owner']);
    $otherUser = User::factory()->create(['profile_id' => $otherProfile->id, 'password' => 'password', 'status' => 'UNVERIFIED']);

    $taken = Contact::query()->where('contact', 'verified-taken@example.com')->firstOrFail();
    $taken->update(['claiming_user_id' => $otherUser->id, 'verified_at' => now()]);

    $user = autoClaimUser($donor);

    $claimed = app(AutoClaimDonorContactsAction::class)->handle($user);

    expect($claimed->pluck('contact')->all())->toBe(['solo@example.com'])
        ->and($taken->fresh()->claiming_user_id)->toBe($otherUser->id);
});

it('excludes a contact with an unsettled unverified claim by a different user', function (): void {
    $donor = autoClaimDonor(['pending-taken@example.com', 'solo@example.com']);
    $otherProfile = Profile::factory()->create(['first_name' => 'Pending', 'last_name' => 'Claimant']);
    $otherUser = User::factory()->create(['profile_id' => $otherProfile->id, 'password' => 'password', 'status' => 'UNVERIFIED']);

    $taken = Contact::query()->where('contact', 'pending-taken@example.com')->firstOrFail();
    $taken->update(['claiming_user_id' => $otherUser->id]);

    $user = autoClaimUser($donor);

    $claimed = app(AutoClaimDonorContactsAction::class)->handle($user);

    expect($claimed->pluck('contact')->all())->toBe(['solo@example.com'])
        ->and($taken->fresh()->claiming_user_id)->toBe($otherUser->id)
        ->and($taken->fresh()->verified_at)->toBeNull();
});

it('excludes contacts the staff already claimed during this registration', function (): void {
    $donor = autoClaimDonor(['already@example.com', 'solo@example.com']);
    $user = autoClaimUser($donor);
    $already = Contact::query()->where('contact', 'already@example.com')->firstOrFail();
    $already->update(['claiming_user_id' => $user->id, 'user_claimed_at' => now()]);

    $claimed = app(AutoClaimDonorContactsAction::class)->handle($user, [$already->id]);

    expect($claimed->pluck('contact')->all())->toBe(['solo@example.com'])
        ->and($already->fresh()->user_claimed_at)->not->toBeNull();
});

it('claims nothing when the registered profile has no donor record', function (): void {
    $profile = Profile::factory()->create(['first_name' => 'No', 'last_name' => 'Donor']);
    $user = User::factory()->create(['profile_id' => $profile->id, 'password' => 'password', 'status' => 'UNVERIFIED']);

    $claimed = app(AutoClaimDonorContactsAction::class)->handle($user);

    expect($claimed)->toBeEmpty()
        ->and(Audit::query()->count())->toBe(0);
});

it('claims nothing when the donor has no claimed contacts', function (): void {
    $donor = autoClaimDonor();
    $user = autoClaimUser($donor);

    $claimed = app(AutoClaimDonorContactsAction::class)->handle($user);

    expect($claimed)->toBeEmpty()
        ->and(Audit::query()->count())->toBe(0);
});
