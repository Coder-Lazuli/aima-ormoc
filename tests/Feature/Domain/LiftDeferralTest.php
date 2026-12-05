<?php

use App\Actions\LiftDeferralAction;
use App\Enums\BsfStaffRole;
use App\Enums\DeferralSeverity;
use App\Enums\DonationAction;
use App\Enums\ProfileBlockStatus;
use App\Models\DonationAttempt;
use App\Models\DonationAttemptTimeline;
use App\Models\Donor;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Tests\Support\DonationAttemptTestSupport as T;

/*
| R4.2.4 — lifting a deferral.
|
| The DEFERRED entry belongs to an attempt, and this is the one requirement in
| R4.2.4 that re-opens a decision already recorded: the entry is voided rather
| than deleted, a DEFERRAL_LIFTED row is appended beside it, and the donor's
| three deferral columns are cleared — all in one transaction.
|
| The ADMINISTRATOR gate is the safety-relevant part: judging that someone is
| now safe to give again is deliberately not delegated to a STAFF account.
*/

function deferralFixture(string $role = BsfStaffRole::Administrator->value): array
{
    $bank = T::facility('Ormoc Blood Bank');
    $staffUser = T::user(T::profile('Staff'));
    $staff = T::staff($staffUser, $bank, $role);

    $donor = T::donor(T::profile('Deferred', 'Donor'));
    $attempt = DonationAttempt::factory()->create([
        'donor_id' => $donor->getKey(),
        'blood_bank_id' => $bank->getKey(),
        'status' => 'DONATED',
        'started_at' => now()->subDay(),
        'ended_at' => now()->subDay(),
        'created_by' => $staff->getKey(),
        'created_at' => now()->subDay(),
        'updated_by' => $staff->getKey(),
        'updated_at' => now()->subDay(),
    ]);

    $donor->update([
        'deferral_status' => DeferralSeverity::Indefinite,
        'deferral_source_attempt_id' => $attempt->getKey(),
        'deferred_until' => null,
    ]);

    $attempt->timeline()->create([
        'action' => DonationAction::Deferred,
        'details' => ['severity' => DeferralSeverity::Indefinite->value],
        'recorded_by' => $staff->getKey(),
        'occured_at' => now()->subDay(),
    ]);

    return [$bank, $staff, $donor, $attempt];
}

function deferredEntry(DonationAttempt $attempt): DonationAttemptTimeline
{
    return $attempt->timeline()
        ->where('action', DonationAction::Deferred)
        ->sole();
}

it('voids the original entry and appends the lift beside it', function (): void {
    [$bank, $staff, $donor, $attempt] = deferralFixture();

    app(LiftDeferralAction::class)->handle($donor, [
        'reason' => 'Re-screened on a later visit, non-reactive.',
    ], $staff);

    $deferred = deferredEntry($attempt->refresh());

    // Voided, not deleted: the row survives with the who/when/why of the lift.
    expect(DonationAttemptTimeline::query()->count())->toBe(2)
        ->and($deferred->isVoided())->toBeTrue()
        ->and($deferred->deferral_timeline_voided_by)->toBe($staff->getKey())
        ->and($deferred->deferral_lift_reason)->toBe('Re-screened on a later visit, non-reactive.')
        ->and($attempt->timeline()->where('action', DonationAction::DeferralLifted)->count())->toBe(1);
});

it('lets an administrator lift the deferral of a blocked donor, with a reason (R2.2, R4.2.4, B25)', function (): void {
    [$bank, $staff, $donor, $attempt] = deferralFixture();
    $donor->profile->update(['block_status' => ProfileBlockStatus::Blocked]);

    app(LiftDeferralAction::class)->handle($donor, ['reason' => 'Re-screened on a later visit, non-reactive.'], $staff);

    expect($donor->refresh()->deferral_status)->toBeNull()
        ->and($attempt->timeline()->where('action', DonationAction::DeferralLifted)->count())->toBe(1);
});

it('clears every deferral column in the same transaction', function (): void {
    [$bank, $staff, $donor] = deferralFixture();

    $donor->update(['deferral_status' => DeferralSeverity::Temporary, 'deferred_until' => now()->addDays(90)->toDateString()]);

    app(LiftDeferralAction::class)->handle($donor, ['reason' => 'Interval elapsed.'], $staff);

    $donor->refresh();

    expect($donor->deferral_status)->toBeNull()
        ->and($donor->deferral_source_attempt_id)->toBeNull()
        ->and($donor->deferred_until)->toBeNull();
});

it('refuses a lift from a plain staff account', function (): void {
    // The whole point of the ADMINISTRATOR restriction: this judgment is not
    // delegated. Checked on the role rather than on a facility, since donors
    // are not facility-owned.
    [, $staff, $donor] = deferralFixture(BsfStaffRole::Staff->value);

    expect(fn () => app(LiftDeferralAction::class)->handle($donor, ['reason' => 'Looks fine to me.'], $staff))
        ->toThrow(AuthorizationException::class);

    expect(Donor::findOrFail($donor->getKey())->deferral_status)->not->toBeNull()
        ->and(DonationAttemptTimeline::query()->count())->toBe(1);
});

it('refuses a lift from an administrator whose account is suspended', function (): void {
    [, $staff, $donor] = deferralFixture();

    $staff->update(['suspended' => true]);

    expect(fn () => app(LiftDeferralAction::class)->handle($donor, ['reason' => 'Suspended account.'], $staff->fresh()))
        ->toThrow(AuthorizationException::class);
});

it('requires a reason, and refuses whitespace for one', function (): void {
    [, $staff, $donor, $attempt] = deferralFixture();

    expect(fn () => app(LiftDeferralAction::class)->handle($donor, [], $staff))
        ->toThrow(ValidationException::class);

    expect(fn () => app(LiftDeferralAction::class)->handle($donor, ['reason' => '   '], $staff))
        ->toThrow(ValidationException::class);

    // Nothing moved: the void and the append are behind the validated write.
    expect(deferredEntry($attempt)->isVoided())->toBeFalse()
        ->and($donor->refresh()->deferral_status)->toBe(DeferralSeverity::Indefinite);
});

it('refuses a lift for a donor who is not deferred', function (): void {
    [, $staff, $donor] = deferralFixture();

    $donor->update([
        'deferral_status' => null,
        'deferral_source_attempt_id' => null,
        'deferred_until' => null,
    ]);

    expect(fn () => app(LiftDeferralAction::class)->handle($donor->fresh(), ['reason' => 'No deferral on file.'], $staff))
        ->toThrow(ValidationException::class);
});

it('writes the lift only to the attempt timeline, never to audits', function (): void {
    // R4.2.4/R7.1-05: an audits row about a donor is eventually disclosed to
    // that donor, which would defeat R4.3. The absence is the assertion.
    [$bank, $staff, $donor, $attempt] = deferralFixture();

    app(LiftDeferralAction::class)->handle($donor, ['reason' => 'Cleared by the blood bank.'], $staff);

    expect(DB::table('audits')->count())->toBe(0)
        ->and($attempt->timeline()->whereNotNull('deferral_lift_reason')->count())->toBe(1);
});

it('lets any administrator of the facility that recorded the deferral lift it, and no one else (R4.2.4)', function (): void {
    [$bank, $staff, $donor, $attempt] = deferralFixture();

    $colleague = T::staff(T::user(T::profile('Colleague')), $bank, BsfStaffRole::Administrator->value);
    $stranger = T::staff(T::user(T::profile('Stranger')), T::facility('Another Blood Bank'), BsfStaffRole::Administrator->value);

    // Another facility's administrator can see the donor is deferred but did not defer them.
    expect(fn () => app(LiftDeferralAction::class)->handle($donor, ['reason' => 'Not mine to lift.'], $stranger))
        ->toThrow(AuthorizationException::class, 'facility that recorded');

    expect($donor->fresh()->deferral_status)->not->toBeNull()
        ->and($stranger->user->can('liftDeferral', $attempt))->toBeFalse()
        ->and($colleague->user->can('liftDeferral', $attempt))->toBeTrue();

    // Not the same person who deferred, just the same facility.
    app(LiftDeferralAction::class)->handle($donor, ['reason' => 'Re-screened.'], $colleague);

    expect($donor->fresh()->deferral_status)->toBeNull();
});
