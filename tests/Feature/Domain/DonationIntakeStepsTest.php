<?php

use App\Actions\DonorContactIntake;
use App\Models\Contact;
use App\Models\DonorClaimedContact;
use App\Support\DonationIntakeSteps;
use Illuminate\Validation\ValidationException;
use Tests\Support\DonationAttemptTestSupport as T;

/*
 * R4.1, R4.5 — which steps of "Record donation attempt" a person still needs
 * after the profile step, and the rules for the contacts given at intake.
 */

it('needs a contact and a photo for a person with no profile yet (R4.1)', function (): void {
    expect(DonationIntakeSteps::for(null))->toBe(['contact' => true, 'photo' => true]);
});

it('needs a contact from a profile with nothing that can reach them (R4.5)', function (): void {
    $profile = T::profile('Unreachable');
    T::donor($profile);

    expect(DonationIntakeSteps::contactNeeded($profile))->toBeTrue();
});

it('needs no contact from a person whose account holds one, verified or not (R4.5)', function (): void {
    $profile = T::profile('Reachable');
    $user = T::user($profile);
    Contact::factory()->claimedBy($user->id)->create(['verified_at' => null]);

    expect(DonationIntakeSteps::contactNeeded($profile))->toBeFalse();
});

it('needs a contact from a user whose contacts were all revoked (R1.12, R4.5)', function (): void {
    $profile = T::profile('Revoked');
    T::user($profile);

    expect(DonationIntakeSteps::contactNeeded($profile))->toBeTrue();
});

it('needs a photo from a profile without one, and not from one with a stored photo (R4.1)', function (): void {
    $without = T::profile('Photo', 'None');
    $with = T::profile('Photo', 'Has');
    $with->forceFill(['profile_img' => 'profiles/has.jpg'])->save();

    expect(DonationIntakeSteps::photoNeeded($without))->toBeTrue()
        ->and(DonationIntakeSteps::photoNeeded($with))->toBeFalse();
});

it('requires the photo in production and not in development or testing (R4.1)', function (): void {
    expect(DonationIntakeSteps::photoRequired())->toBeFalse();

    app()->detectEnvironment(fn (): string => 'production');

    expect(DonationIntakeSteps::photoRequired())->toBeTrue();

    app()->detectEnvironment(fn (): string => 'local');

    expect(DonationIntakeSteps::photoRequired())->toBeFalse();

    app()->detectEnvironment(fn (): string => 'testing');
});

it('asks for a contact when one is needed and none is given (R4.5)', function (): void {
    expect(fn () => app(DonorContactIntake::class)->assertReachable(null, []))
        ->toThrow(ValidationException::class, 'email address or a phone number');
});

it('asks for none from someone already reachable (R4.5)', function (): void {
    $profile = T::profile('Reachable', 'Already');
    $user = T::user($profile);
    Contact::factory()->claimedBy($user->id)->create();

    expect(app(DonorContactIntake::class)->parse([], $profile))->toBe([]);
});

it('does not claim a contact the persons own account already holds (R4.5)', function (): void {
    $profile = T::profile('Own', 'Account');
    $user = T::user($profile);
    Contact::factory()->claimedBy($user->id)->create(['contact' => 'own@example.com', 'kind' => 'EMAIL']);

    expect(app(DonorContactIntake::class)->parse(['email' => 'own@example.com'], $profile))->toBe([]);
});

it('claims the same contact for the same donor only once (R4.5)', function (): void {
    $donor = T::donor(T::profile('Twice', 'Claim'));
    $intake = app(DonorContactIntake::class);
    $parsed = $intake->parse(['email' => 'twice@example.com'], null);

    $intake->claim($donor, $parsed[0], null);
    $intake->claim($donor, $parsed[0], null);

    expect($donor->claimedContacts()->count())->toBe(1);
});

it('asks a donor with no account about their claimed contacts at every attempt, and a person with an account only when nothing reaches them (R2.5, R4.5)', function (): void {
    $walkIn = T::profile('Claimed', 'Walkin');
    DonorClaimedContact::create(['contact_id' => Contact::factory()->create()->id, 'donor_id' => T::donor($walkIn)->id]);

    $holder = T::profile('Claimed', 'Holder');
    $holderDonor = T::donor($holder);
    T::user($holder);
    DonorClaimedContact::create(['contact_id' => Contact::factory()->create()->id, 'donor_id' => $holderDonor->id]);

    expect(DonationIntakeSteps::contactNeeded($walkIn))->toBeTrue()
        ->and(DonationIntakeSteps::claimsToReconfirm($walkIn))->toHaveCount(1)
        ->and(DonationIntakeSteps::contactNeeded($holder))->toBeTrue()
        ->and(DonationIntakeSteps::claimsToReconfirm($holder))->toBeEmpty();
});
