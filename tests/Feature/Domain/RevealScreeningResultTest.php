<?php

use App\Actions\RevealScreeningResultAction;
use App\Enums\BloodUnitStatus;
use App\Enums\BsfStaffRole;
use App\Enums\DonationAction;
use App\Enums\ScreeningResult;
use App\Models\Audit;
use App\Models\BloodUnit;
use App\Models\DonationAttempt;
use App\Models\ScreeningReveal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.4, B76: a donation's screening is passed or failed to everyone, and only an administrator of the blood bank that
| recorded the donation can reveal the five markers, for 15 minutes, after a reason. The reveal is a domain-log entry on
| the attempt, never an `audits` row.
*/

beforeEach(function (): void {
    T::seedReferenceData();
});

/** A donation recorded at a blood bank, screened and failed on one marker, with an administrator and a plain staff member there. */
function revealFixture(): array
{
    $bank = T::facility('Recording Bank');
    $admin = T::staff(T::user(T::profile('Admin')), $bank, BsfStaffRole::Administrator->value);
    $staff = T::staff(T::user(T::profile('Staff')), $bank, BsfStaffRole::Staff->value);

    $unit = T::screenedUnit($bank, $admin, BloodUnitStatus::ToDiscard, ['hiv_ag_ab' => true]);
    $attempt = DonationAttempt::factory()->create([
        'donor_id' => T::donor(T::profile('Donor'))->id,
        'blood_bank_id' => $bank->getKey(),
        'status' => 'DONATED',
        'collected_blood_id' => $unit->root_id,
    ]);

    return [$bank, $admin, $staff, $attempt, $unit];
}

it('lets an administrator of the recording bank reveal the markers for 15 minutes, with one log entry and no audit (R4.2.4, B76)', function (): void {
    [, $admin, , $attempt] = revealFixture();
    $audits = Audit::query()->count();

    $reveal = app(RevealScreeningResultAction::class)->handle($attempt, ['reason' => 'Follow-up with the donor.'], $admin);

    $entry = $attempt->timeline()->where('action', DonationAction::ScreeningRevealed)->sole();

    expect((int) $reveal->requested_at->diffInMinutes($reveal->expires_at))->toBe(ScreeningReveal::WINDOW_MINUTES)
        ->and(ScreeningReveal::isActiveFor($attempt, $admin))->toBeTrue()
        ->and($entry->details)->toBe(['reason' => 'Follow-up with the donor.'])
        ->and($entry->recorded_by)->toBe($admin->getKey())
        ->and(Audit::query()->count())->toBe($audits);
});

it('lets the reveal lapse after 15 minutes (R4.2.4, B76)', function (): void {
    [, $admin, , $attempt] = revealFixture();

    app(RevealScreeningResultAction::class)->handle($attempt, ['reason' => 'Follow-up.'], $admin);

    $this->travel(ScreeningReveal::WINDOW_MINUTES + 1)->minutes();

    expect(ScreeningReveal::isActiveFor($attempt, $admin))->toBeFalse();
});

it('refuses a reveal by plain staff, and by an administrator of another blood bank (R4.2.4, B76)', function (): void {
    [, , $staff, $attempt] = revealFixture();

    $otherBank = T::facility('Other Bank');
    $otherAdmin = T::staff(T::user(T::profile('OtherAdmin')), $otherBank, BsfStaffRole::Administrator->value);

    foreach ([$staff, $otherAdmin] as $actor) {
        expect(fn () => app(RevealScreeningResultAction::class)->handle($attempt, ['reason' => 'Curious.'], $actor))
            ->toThrow(AuthorizationException::class);
    }

    expect(ScreeningReveal::query()->count())->toBe(0)
        ->and($attempt->timeline()->where('action', DonationAction::ScreeningRevealed)->count())->toBe(0);
});

it('needs a reason, and a donation that has been screened (R4.2.4, B76)', function (): void {
    [, $admin, , $attempt, $unit] = revealFixture();

    expect(fn () => app(RevealScreeningResultAction::class)->handle($attempt, ['reason' => '   '], $admin))
        ->toThrow(ValidationException::class);

    // Not yet screened: nothing to reveal.
    BloodUnit::query()->whereKey($unit->getKey())->update(['final_screened_at' => null]);

    expect(fn () => app(RevealScreeningResultAction::class)->handle($attempt, ['reason' => 'Follow-up.'], $admin))
        ->toThrow(ValidationException::class);

    expect(ScreeningReveal::query()->count())->toBe(0);
});

it('keeps a reveal row as it was written (R4.2.4, B76)', function (): void {
    [, $admin, , $attempt] = revealFixture();
    $reveal = app(RevealScreeningResultAction::class)->handle($attempt, ['reason' => 'Follow-up.'], $admin);

    expect(fn () => $reveal->update(['reason' => 'Changed.']))->toThrow(LogicException::class)
        ->and(fn () => $reveal->delete())->toThrow(LogicException::class);
});

it('reads a screening as passed or failed from the screened time and the five markers (R4.2.4, B76)', function (): void {
    $screened = now();
    $clear = ['malaria' => false, 'syphilis_tpha' => false, 'hbsag' => false, 'hiv_ag_ab' => false, 'anti_hcv' => false];

    expect(ScreeningResult::of(null, $clear))->toBeNull()
        ->and(ScreeningResult::of($screened, $clear))->toBe(ScreeningResult::Passed)
        ->and(ScreeningResult::of($screened, [...$clear, 'hbsag' => true]))->toBe(ScreeningResult::Failed)
        // A failure recorded without naming a test leaves the markers null.
        ->and(ScreeningResult::of($screened, ['malaria' => null, 'syphilis_tpha' => null, 'hbsag' => null, 'hiv_ag_ab' => null, 'anti_hcv' => null]))->toBe(ScreeningResult::Failed);
});
