<?php

use App\Actions\AutoClaimDonorContactsAction;
use App\Actions\DonorContactIntake;
use App\Models\Audit;
use App\Models\Contact;
use App\Models\Donor;
use App\Models\DonorClaimedContact;
use App\Support\DonationIntakeSteps;
use Database\Seeders\AuditActionTypeSeeder;
use Illuminate\Validation\ValidationException;
use Tests\Support\DonationAttemptTestSupport as T;

/*
 * R1.10, R4.5 - a donor with an account holds no contact of their own, and a contact verified to a user
 * belongs to no donor's record.
 */

beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();
});

function claimedBy(Donor $donor, ?Contact $contact = null): Contact
{
    $contact ??= Contact::factory()->create(['claiming_user_id' => null, 'verified_at' => null]);
    DonorClaimedContact::create(['contact_id' => $contact->id, 'donor_id' => $donor->id]);

    return $contact;
}

it('ends every donor\'s claim on a contact the moment it is verified to a user, and audits each (R4.5)', function (): void {
    $first = T::donor(T::profile('Verified', 'First'));
    $second = T::donor(T::profile('Verified', 'Second'));
    $contact = claimedBy($first);
    claimedBy($second, $contact);
    $other = claimedBy($first);

    $contact->update(['claiming_user_id' => T::user(T::profile('Owner'))->id, 'verified_at' => now()]);

    expect(DonorClaimedContact::query()->where('contact_id', $contact->id)->count())->toBe(0)
        // A contact nobody verified keeps the donor's claim.
        ->and(DonorClaimedContact::query()->where('contact_id', $other->id)->count())->toBe(1)
        ->and(Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'DONOR_CONTACT_UNCLAIMED'))->count())->toBe(2);
});

it('leaves a donor with no contact when theirs was the one verified; they are asked again at the next visit (R4.5)', function (): void {
    $profile = T::profile('Only', 'Contact');
    $donor = T::donor($profile);
    $contact = claimedBy($donor);

    $contact->update(['claiming_user_id' => T::user(T::profile('Elsewhere'))->id, 'verified_at' => now()]);

    expect($donor->claimedContacts()->count())->toBe(0)
        ->and(DonationIntakeSteps::contactNeeded($profile))->toBeTrue();
});

it('hands a donor\'s contacts to their new account and removes every claim the donor held (R1.10, R4.5)', function (): void {
    $profile = T::profile('Registering', 'Donor');
    $donor = T::donor($profile);
    $other = T::donor(T::profile('Sharing', 'Donor'));

    $handedOver = claimedBy($donor);
    $shared = claimedBy($donor);
    claimedBy($other, $shared);

    $user = T::user($profile);
    app(AutoClaimDonorContactsAction::class)->handle($user);

    expect($handedOver->fresh()->claiming_user_id)->toBe($user->id)
        // Shared with another donor, so not handed over, but the donor with an account no longer claims it.
        ->and($shared->fresh()->claiming_user_id)->toBeNull()
        ->and($donor->claimedContacts()->count())->toBe(0)
        // The other donor, still without an account, keeps theirs.
        ->and($other->claimedContacts()->count())->toBe(1);
});

it('puts a contact captured for a person with an account on the account, checked as Create account checks it (R4.5, R1.2)', function (): void {
    $profile = T::profile('Holder', 'Nocontact');
    $donor = T::donor($profile);
    $user = T::user($profile);
    $intake = app(DonorContactIntake::class);

    $given = $intake->parse(['phone' => '09171234567'], $profile);
    $intake->claim($donor, $given[0], null);

    $contact = Contact::query()->where('contact', '+639171234567')->firstOrFail();

    expect($contact->claiming_user_id)->toBe($user->id)
        ->and($contact->verified_at)->toBeNull()
        ->and($donor->claimedContacts()->count())->toBe(0);

    // Another user's unverified claim is a conflict to settle first, and a verified one is not available.
    Contact::factory()->create(['contact' => 'claimed@example.com', 'claiming_user_id' => T::user(T::profile('Other', 'One'))->id, 'verified_at' => null]);
    Contact::factory()->create(['contact' => 'verified@example.com', 'claiming_user_id' => T::user(T::profile('Other', 'Two'))->id, 'verified_at' => now()]);

    expect(fn () => $intake->parse(['email' => 'claimed@example.com'], $profile))->toThrow(ValidationException::class, 'unsettled claim')
        ->and(fn () => $intake->parse(['email' => 'verified@example.com'], $profile))->toThrow(ValidationException::class, 'already verified');
});
