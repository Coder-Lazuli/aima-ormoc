<?php

use App\Actions\SetProfilePhotoAction;
use App\Enums\ProfileBlockStatus;
use App\Models\Audit;
use Illuminate\Validation\ValidationException;
use Tests\Support\DonationAttemptTestSupport as T;

/*
 * R4.1, R2.2 — a profile with no photo is given one at the desk; a stored photo
 * is never replaced here, and a blocked profile is read-only.
 */

beforeEach(function (): void {
    $this->actor = T::user(T::profile('Staff'));
});

it('sets the photo on a profile without one and records that one was added (R4.1)', function (): void {
    $profile = T::profile('Snapped', 'Sol');
    $version = $profile->fresh()->version;

    $set = app(SetProfilePhotoAction::class)->handle($profile, 'profiles/sol.jpg', $this->actor, 'BLOOD_BANK_STAFF', 'donation_attempt');

    $audit = Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'PROFILE_UPDATED'))->where('subject_id', $profile->id)->firstOrFail();

    expect($set)->toBeTrue()
        ->and($profile->fresh()->profile_img)->toBe('profiles/sol.jpg')
        ->and($profile->fresh()->version)->toBe($version + 1)
        ->and($audit->details['changes']['photo']['to'])->toBe('added')
        ->and(json_encode($audit->details))->not->toContain('sol.jpg')
        ->and($audit->details['source'])->toBe('donation_attempt');
});

it('never replaces a stored photo (R4.1)', function (): void {
    $profile = T::profile('Keeps', 'Kim');
    $profile->forceFill(['profile_img' => 'profiles/kim.jpg'])->save();

    $set = app(SetProfilePhotoAction::class)->handle($profile, 'profiles/other.jpg', $this->actor, 'BLOOD_BANK_STAFF', 'donation_attempt');

    expect($set)->toBeFalse()
        ->and($profile->fresh()->profile_img)->toBe('profiles/kim.jpg')
        ->and(Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'PROFILE_UPDATED'))->exists())->toBeFalse();
});

it('refuses a blocked profile, which is read-only (R2.2)', function (): void {
    $profile = T::profile('Barred', 'Bay');
    $profile->forceFill(['block_status' => ProfileBlockStatus::Blocked->value])->save();

    expect(fn () => app(SetProfilePhotoAction::class)->handle($profile, 'profiles/bay.jpg', $this->actor, 'BLOOD_BANK_STAFF', 'donation_attempt'))
        ->toThrow(ValidationException::class);

    expect($profile->fresh()->profile_img)->toBeNull();
});
