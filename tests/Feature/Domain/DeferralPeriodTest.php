<?php

use App\Actions\RecordDonationStageAction;
use App\Actions\StartDonationAttemptAction;
use App\Enums\DeferralSeverity;
use App\Enums\DonationAction;
use App\Models\Donor;
use App\Support\DeferralPeriod;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\Support\DonationAttemptTestSupport as T;

/*
| R4.2.4 (drafted) - how long a temporary deferral runs is staff's to state: any number of days,
| weeks, months or years from one day, up to ten years. It becomes the date the donor row holds,
| and eligibility reads that date alone.
*/

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::create(2026, 10, 15, 14, 0, 0));

    $this->bank = T::facility('Deferral Bank');
    $this->staff = T::staff(T::user(T::profile('Deferral', 'Staff')), $this->bank);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function deferWith(array $data): Donor
{
    $donor = T::donor(T::profile('Deferred'.uniqid()));
    $attempt = app(StartDonationAttemptAction::class)->handle($donor, test()->bank, test()->staff);

    app(RecordDonationStageAction::class)->handle(
        $attempt,
        DonationAction::Deferred,
        $data + ['outcome_notes' => 'Low hemoglobin', 'interviewed_by' => ppl('Dr I')],
        test()->staff,
        baseVersion: $attempt->version,
    );

    return $donor->refresh();
}

it('counts the period from the day it is made', function (string $unit, int $amount, string $ends): void {
    expect(DeferralPeriod::until(now(), $amount, $unit)->toDateString())->toBe($ends);
})->with([
    'one day' => ['days', 1, '2026-10-16'],
    'ten days' => ['days', 10, '2026-10-25'],
    'two weeks' => ['weeks', 2, '2026-10-29'],
    'three months' => ['months', 3, '2027-01-15'],
    'a year' => ['years', 1, '2027-10-15'],
]);

it('does not overflow a month: the end of a long month stays in the month', function (): void {
    $from = Carbon::create(2026, 8, 31, 9, 0, 0);

    expect(DeferralPeriod::until($from, 1, 'months')->toDateString())->toBe('2026-09-30');
});

it('refuses an amount that is not a whole number of at least one, an unknown unit, and more than ten years', function (): void {
    expect(fn () => DeferralPeriod::until(now(), 0, 'days'))->toThrow(ValidationException::class)
        ->and(fn () => DeferralPeriod::until(now(), -3, 'days'))->toThrow(ValidationException::class)
        ->and(fn () => DeferralPeriod::until(now(), 1.5, 'days'))->toThrow(ValidationException::class)
        ->and(fn () => DeferralPeriod::until(now(), 'abc', 'days'))->toThrow(ValidationException::class)
        ->and(fn () => DeferralPeriod::until(now(), 2, 'fortnights'))->toThrow(ValidationException::class)
        ->and(fn () => DeferralPeriod::until(now(), 11, 'years'))->toThrow(ValidationException::class, 'at most 10 years')
        ->and(DeferralPeriod::until(now(), 10, 'years')->toDateString())->toBe('2036-10-15');
});

it('defers a donor for as long as staff state, down to one day', function (): void {
    $donor = deferWith(['severity' => 'TEMPORARY', 'amount' => 1, 'unit' => 'days']);

    expect($donor->deferral_status)->toBe(DeferralSeverity::Temporary)
        ->and($donor->deferred_until->toDateString())->toBe('2026-10-16')
        // deferred today, eligible from the date it ends
        ->and($donor->standing()->isEligibleOn(now()))->toBeFalse()
        ->and($donor->standing()->isEligibleOn(now()->addDay()))->toBeTrue();

    $long = deferWith(['severity' => 'TEMPORARY', 'amount' => 6, 'unit' => 'months']);

    expect($long->deferred_until->toDateString())->toBe('2027-04-15');
});

it('keeps the stated end date on the deferral entry', function (): void {
    $donor = T::donor(T::profile('Entry'));
    $attempt = app(StartDonationAttemptAction::class)->handle($donor, $this->bank, $this->staff);

    $after = app(RecordDonationStageAction::class)->handle(
        $attempt, DonationAction::Deferred,
        ['severity' => 'TEMPORARY', 'amount' => 2, 'unit' => 'weeks', 'outcome_notes' => 'Cold', 'interviewed_by' => ppl('Dr I')],
        $this->staff, baseVersion: $attempt->version,
    );

    $entry = $after->timeline()->where('action', DonationAction::Deferred)->firstOrFail();

    expect($entry->details)->toEqual(['severity' => 'TEMPORARY', 'deferred_until' => '2026-10-29', 'stage' => 'interview']);
});

it('uses the default length when a temporary deferral states none, as the screening failure does', function (): void {
    $donor = deferWith(['severity' => 'TEMPORARY']);

    expect($donor->deferred_until->toDateString())
        ->toBe(now()->addDays(DeferralSeverity::TEMPORARY_DAYS)->toDateString());
});

it('ignores a length for a lasting deferral, which has no end date', function (): void {
    $donor = deferWith(['severity' => 'INDEFINITE', 'amount' => 3, 'unit' => 'months']);

    expect($donor->deferral_status)->toBe(DeferralSeverity::Indefinite)
        ->and($donor->deferred_until)->toBeNull();
});

it('refuses a temporary deferral with a bad length, writing nothing', function (): void {
    $donor = T::donor(T::profile('Bad'));
    $attempt = app(StartDonationAttemptAction::class)->handle($donor, $this->bank, $this->staff);

    expect(fn () => app(RecordDonationStageAction::class)->handle(
        $attempt, DonationAction::Deferred,
        ['severity' => 'TEMPORARY', 'amount' => 0, 'unit' => 'days', 'outcome_notes' => 'x'],
        $this->staff, baseVersion: $attempt->version,
    ))->toThrow(ValidationException::class);

    expect($donor->fresh()->deferral_status)->toBeNull()
        ->and($attempt->fresh()->status->isOpen())->toBeTrue();
});
