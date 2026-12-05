<?php

namespace App\Services\Donors;

use App\Enums\DonorNotificationGroup;
use App\Models\DonorAccount;
use App\Models\DonorOperationalNotifBreak;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * R6.4: what a donor hears about. A break pauses every reminder and update for a while; outside a break the donor
 * switches off the groups they do not want. One setting for the donor, whatever contacts they have, and only the groups
 * switched off are stored. Security notices are in no group, so they cannot be switched off.
 *
 * The one place these rules live, for the donor panel's Notifications page and the donor API alike.
 */
class DonorNotificationChoices
{
    /** The units a break is counted in, as the API sends them, with the words the donor panel shows. */
    public const BREAK_UNITS = [
        'days' => 'Days',
        'weeks' => 'Weeks',
        'months' => 'Months',
    ];

    /** No number of days, weeks or months over this can be within a year, so it is refused before any date is worked out. */
    private const LARGEST_AMOUNT = 400;

    /**
     * Whether each group is on, in the order the groups are offered.
     *
     * @return array<string, bool> group value => on
     */
    public function groups(DonorAccount $account): array
    {
        $off = $account->notificationOptOuts()->get()->map(fn ($optOut): string => $optOut->group->value)->all();

        return collect(DonorNotificationGroup::cases())
            ->mapWithKeys(fn (DonorNotificationGroup $group): array => [$group->value => ! in_array($group->value, $off, true)])
            ->all();
    }

    /** When the running break ends, or null when there is none. */
    public function breakUntil(DonorAccount $account): ?Carbon
    {
        $break = DonorOperationalNotifBreak::query()->where('donor_acc_id', $account->getKey())->first();

        return $break?->isRunning() ? $break->break_until : null;
    }

    /**
     * Switch groups on or off. A group not named is left as it was. Refused during a break: the choices come back when
     * it ends, and cannot be changed meanwhile.
     *
     * @param  array<string, mixed>  $chosen  group value => on
     *
     * @throws ValidationException
     */
    public function save(DonorAccount $account, array $chosen): void
    {
        if ($this->breakUntil($account) !== null) {
            throw ValidationException::withMessages([
                'groups' => 'Your break is on, so your choices are paused and cannot be changed. They come back when it ends.',
            ]);
        }

        foreach (DonorNotificationGroup::cases() as $group) {
            if (! array_key_exists($group->value, $chosen)) {
                continue;
            }

            if ((bool) $chosen[$group->value]) {
                $account->notificationOptOuts()->where('group', $group->value)->delete();
            } else {
                $account->notificationOptOuts()->firstOrCreate(['group' => $group->value]);
            }
        }
    }

    /**
     * Pause every reminder and update for as long as the donor chose: a whole number of days, weeks or months from now,
     * up to a year. A month is a calendar month (6 months from 15 May ends on 15 November, and 1 month from 31 January
     * ends on the last day of February). Starting a break while one runs replaces it.
     *
     * @throws ValidationException
     */
    public function startBreak(DonorAccount $account, int $amount, string $unit): void
    {
        if ($amount < 1) {
            throw ValidationException::withMessages(['amount' => 'Choose a whole number of 1 or more.']);
        }

        if (! array_key_exists($unit, self::BREAK_UNITS)) {
            throw ValidationException::withMessages(['unit' => 'Choose days, weeks or months.']);
        }

        $now = now();

        if ($amount > self::LARGEST_AMOUNT) {
            throw $this->tooLong();
        }

        $until = match ($unit) {
            'days' => $now->copy()->addDays($amount),
            'weeks' => $now->copy()->addWeeks($amount),
            default => $now->copy()->addMonthsNoOverflow($amount),
        };

        if ($until->gt($now->copy()->addYear())) {
            throw $this->tooLong();
        }

        DonorOperationalNotifBreak::query()->updateOrCreate(
            ['donor_acc_id' => $account->getKey()],
            ['break_until' => $until],
        );
    }

    private function tooLong(): ValidationException
    {
        return ValidationException::withMessages(['amount' => 'A break can last up to 1 year.']);
    }

    public function endBreak(DonorAccount $account): void
    {
        DonorOperationalNotifBreak::query()->where('donor_acc_id', $account->getKey())->delete();
    }
}
