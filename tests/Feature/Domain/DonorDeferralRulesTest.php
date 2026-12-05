<?php

use App\Actions\StartDonationAttemptAction;
use App\Enums\DeferralSeverity;
use App\Models\Donor;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.4 - a deferral blocks collection, and a milder finding never weakens a
| deferral already in force.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->staff = T::staff(T::user(T::profile()), $this->bank);
});

/** A real attempt row, because the donor's source-attempt column is a foreign key. */
function sourceAttempt(): int
{
    return app(StartDonationAttemptAction::class)
        ->handle(T::donor(T::profile('Source', 'Donor'.uniqid())), test()->bank, test()->staff)
        ->getKey();
}

it('refuses to start an attempt for a donor under an active deferral (R4.2.4)', function (DeferralSeverity $severity): void {
    $donor = T::donor(T::profile('Deferred', 'Donor'));
    $donor->update([
        'deferral_status' => $severity,
        'deferred_until' => $severity->isTemporary() ? now()->addDays(10)->toDateString() : null,
    ]);

    expect(fn () => app(StartDonationAttemptAction::class)->handle($donor, $this->bank, $this->staff))
        ->toThrow(ValidationException::class);
})->with([DeferralSeverity::Temporary, DeferralSeverity::Indefinite, DeferralSeverity::Permanent]);

it('lets a donor whose temporary deferral has lapsed start an attempt (R4.2.4)', function (): void {
    $donor = T::donor(T::profile('Lapsed', 'Donor'));
    $donor->update(['deferral_status' => DeferralSeverity::Temporary, 'deferred_until' => now()->subDay()->toDateString()]);

    $attempt = app(StartDonationAttemptAction::class)->handle($donor, $this->bank, $this->staff);

    expect($attempt->donor_id)->toBe($donor->getKey());
});

it('never lets a milder deferral replace a stronger one in force (R4.2.4)', function (DeferralSeverity $existing, DeferralSeverity $incoming): void {
    $donor = T::donor(T::profile('Strong', 'Donor'));
    $donor->update(['deferral_status' => $existing, 'deferral_source_attempt_id' => null]);

    $donor->applyDeferral($incoming, 99, now());

    expect($donor->refresh()->deferral_status)->toBe($existing)
        ->and($donor->deferral_source_attempt_id)->toBeNull();
})->with([
    'permanent over temporary' => [DeferralSeverity::Permanent, DeferralSeverity::Temporary],
    'permanent over indefinite' => [DeferralSeverity::Permanent, DeferralSeverity::Indefinite],
    'indefinite over temporary' => [DeferralSeverity::Indefinite, DeferralSeverity::Temporary],
]);

it('lets a stronger deferral replace a milder one, and a lapsed one be replaced by anything (R4.2.4)', function (): void {
    $donor = T::donor(T::profile('Weak', 'Donor'));
    $donor->update(['deferral_status' => DeferralSeverity::Temporary, 'deferred_until' => now()->addDays(5)->toDateString()]);

    $donor->applyDeferral(DeferralSeverity::Permanent, $seven = sourceAttempt(), now());
    expect($donor->refresh()->deferral_status)->toBe(DeferralSeverity::Permanent)
        ->and($donor->deferral_source_attempt_id)->toBe($seven)
        ->and($donor->deferred_until)->toBeNull();

    $lapsed = T::donor(T::profile('Lapsed', 'Again'));
    $lapsed->update(['deferral_status' => DeferralSeverity::Temporary, 'deferred_until' => now()->subDay()->toDateString()]);

    $lapsed->applyDeferral(DeferralSeverity::Temporary, sourceAttempt(), now());
    expect($lapsed->refresh()->deferred_until->toDateString())
        ->toBe(now()->addDays(DeferralSeverity::TEMPORARY_DAYS)->toDateString());
});

it('extends a temporary deferral but never shortens it (R4.2.4)', function (): void {
    Carbon::setTestNow(Carbon::create(2026, 10, 10, 9));

    $donor = T::donor(T::profile('Extend', 'Donor'));
    $donor->update(['deferral_status' => DeferralSeverity::Temporary, 'deferred_until' => '2026-12-01']);

    // A later finding runs 90 days from now (2027-01-08) and extends it...
    $donor->applyDeferral(DeferralSeverity::Temporary, $five = sourceAttempt(), now());
    expect($donor->refresh()->deferred_until->toDateString())->toBe('2027-01-08');

    // ...while one that would end sooner leaves it alone.
    $donor->applyDeferral(DeferralSeverity::Temporary, sourceAttempt(), now()->subDays(60));
    expect($donor->refresh()->deferred_until->toDateString())->toBe('2027-01-08')
        ->and($donor->deferral_source_attempt_id)->toBe($five);

    Carbon::setTestNow();
});

it('reads a deferral as in force only until its date passes (R4.2.4)', function (): void {
    $donor = new Donor(['deferral_status' => DeferralSeverity::Temporary, 'deferred_until' => now()->toDateString()]);

    // The date itself is the first day the donor is eligible again (R6.3).
    expect($donor->isDeferred())->toBeFalse();

    $donor->deferred_until = now()->addDay();
    expect($donor->isDeferred())->toBeTrue();
});
