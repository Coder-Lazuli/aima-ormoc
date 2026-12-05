<?php

use App\Models\DonorAccount;
use App\Models\DonorOperationalNotifBreak;
use App\Services\Donors\DonorNotificationChoices;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/*
| R6.4: a donor chooses how long a break lasts as a number and a unit (days, weeks or months), up to a year from now. The
| rules live in DonorNotificationChoices, for the donor panel's Notifications page and the donor API alike.
*/

beforeEach(function (): void {
    // 2026 to 2027 has no leap day, so a year is exactly 365 days here.
    $this->travelTo(Carbon::parse('2026-03-15 10:00:00'));
    $this->account = DonorAccount::factory()->create();
});

function breakEnds(DonorAccount $account): ?Carbon
{
    return DonorOperationalNotifBreak::query()->where('donor_acc_id', $account->getKey())->first()?->break_until;
}

it('ends the break that many days, weeks or months from now (R6.4)', function (int $amount, string $unit, string $ends): void {
    app(DonorNotificationChoices::class)->startBreak($this->account, $amount, $unit);

    expect(breakEnds($this->account)->toDateTimeString())->toBe($ends);
})->with([
    'one day' => [1, 'days', '2026-03-16 10:00:00'],
    'ten days' => [10, 'days', '2026-03-25 10:00:00'],
    'one week' => [1, 'weeks', '2026-03-22 10:00:00'],
    'two weeks' => [2, 'weeks', '2026-03-29 10:00:00'],
    'one month' => [1, 'months', '2026-04-15 10:00:00'],
    'three months' => [3, 'months', '2026-06-15 10:00:00'],
    'six months, the suggestion' => [6, 'months', '2026-09-15 10:00:00'],
]);

it('counts a month as a calendar month and never runs over into the one after (R6.4)', function (): void {
    $this->travelTo(Carbon::parse('2026-01-31 10:00:00'));

    app(DonorNotificationChoices::class)->startBreak($this->account, 1, 'months');

    // Not 3 March: the end of February.
    expect(breakEnds($this->account)->toDateString())->toBe('2026-02-28');
});

it('allows a break up to a year from now and not a day more (R6.4)', function (int $amount, string $unit): void {
    app(DonorNotificationChoices::class)->startBreak($this->account, $amount, $unit);

    expect(breakEnds($this->account))->not->toBeNull()
        ->and(breakEnds($this->account)->lte(now()->addYear()))->toBeTrue();
})->with([
    '365 days' => [365, 'days'],
    '52 weeks' => [52, 'weeks'],
    '12 months' => [12, 'months'],
]);

it('refuses a break longer than a year, whatever the unit, and stores nothing (R6.4)', function (int $amount, string $unit): void {
    expect(fn () => app(DonorNotificationChoices::class)->startBreak($this->account, $amount, $unit))
        ->toThrow(ValidationException::class, 'A break can last up to 1 year.');

    expect(breakEnds($this->account))->toBeNull();
})->with([
    '366 days' => [366, 'days'],
    '53 weeks' => [53, 'weeks'],
    '13 months' => [13, 'months'],
    'a huge number' => [PHP_INT_MAX, 'days'],
]);

it('refuses a number below one and a unit it does not know (R6.4)', function (int $amount, string $unit, string $field): void {
    $refused = null;

    try {
        app(DonorNotificationChoices::class)->startBreak($this->account, $amount, $unit);
    } catch (ValidationException $exception) {
        $refused = $exception;
    }

    // Refused, and on the field that was wrong.
    expect($refused)->not->toBeNull()
        ->and(array_keys($refused->errors()))->toBe([$field])
        ->and(breakEnds($this->account))->toBeNull();
})->with([
    'zero' => [0, 'days', 'amount'],
    'negative' => [-3, 'weeks', 'amount'],
    'years' => [1, 'years', 'unit'],
    'hours' => [5, 'hours', 'unit'],
    'a capital' => [2, 'Weeks', 'unit'],
]);

it('replaces a running break with the new one, and a break that has run out counts for nothing (R6.4)', function (): void {
    $service = app(DonorNotificationChoices::class);

    $service->startBreak($this->account, 2, 'weeks');
    $service->startBreak($this->account, 3, 'months');

    expect(DonorOperationalNotifBreak::query()->count())->toBe(1)
        ->and(breakEnds($this->account)->toDateString())->toBe('2026-06-15');

    $this->travelTo(Carbon::parse('2026-06-16 09:00:00'));

    expect($service->breakUntil($this->account))->toBeNull();
});
