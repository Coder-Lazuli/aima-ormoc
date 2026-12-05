<?php

namespace App\Filament\Forms;

use App\Support\BloodDriveSchedule;
use Closure;
use Filament\Forms\Components\DateTimePicker;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Illuminate\Support\Carbon;

/**
 * R5.3: the start and end pickers of a drive, on the create page and in the postpone modal.
 *
 * The rules are `BloodDriveSchedule`'s, and the actions enforce them regardless: these only
 * show the same wording before anything is submitted.
 *
 * Two things are about convenience and live here, not in the domain:
 *
 *  - **The rules are said in the browser, with no request,** as the start or end changes
 *    (`drive-schedule-messages`); the same rules are checked again on submit.
 *  - **Minutes are in halves (00 and 30).** The browser's own date-time input cannot be limited
 *    (its `step` only marks other minutes invalid, and Livewire does not submit through it), so
 *    the pickers are Filament's own: a calendar with hour and minute inputs that step by 30.
 *    Typing is still possible, so a rule here names the half-hour choice. The actions accept
 *    any minute, so nothing that already validated is refused.
 *  - **A new drive starts no sooner than the next full hour, and opens on that hour ending one
 *    hour later** (the minimum length). The domain's rule is the looser "not in the past": a drive being
 *    postponed may keep a start that is less than an hour away and only move its end, which a
 *    next-hour floor would refuse.
 */
final class BloodDriveSchedulePickers
{
    /**
     * Run in the start picker's own Alpine scope (`state` is the start). When the start changes
     * and the end no longer sits 1 to 24 hours after it (or is empty), the end becomes one hour
     * after the new start; an end that still fits is left alone. It sets the sibling's state
     * without a request ($set with live = false), so nothing is submitted until the form is.
     * The numbers are BloodDriveSchedule's (60 and 1440 minutes).
     */
    public const SNAP_END_JS = <<<'SNAP'
        $watch('state', (value) => {
            if (! value) return;
            const parse = (s) => new Date(String(s).replace(' ', 'T'));
            const pad = (n) => String(n).padStart(2, '0');
            const format = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}`;
            const start = parse(value);
            if (isNaN(start)) return;
            const path = '__END__';
            const current = $wire.$get(path);
            const minutes = current ? (parse(current) - start) / 60000 : NaN;
            if (! (minutes >= 60 && minutes <= 1440)) {
                $wire.$set(path, format(new Date(start.getTime() + 3600000)), false);
            }
        })
        SNAP;

    /**
     * @param  bool  $forNewDrive  the create form: opens on the next hour and may not start sooner
     * @return array{0: DateTimePicker, 1: DateTimePicker, 2: View}
     */
    public static function make(string $startLabel = 'Starts', string $endLabel = 'Ends', bool $forNewDrive = false): array
    {
        $start = DateTimePicker::make('start')
            ->label($startLabel)
            ->required()
            ->seconds(false)
            ->native(false)
            ->displayFormat('M j, Y g:i A')
            ->minutesStep(30)
            ->minDate(fn (): Carbon => $forNewDrive ? self::nextHour() : now()->startOfMinute())
            // Moving the start keeps the end usable, in the browser: no request is made.
            ->extraAlpineAttributes(fn ($component): array => [
                'x-init' => str_replace('__END__', $component->getContainer()->getStatePath().'.end', self::SNAP_END_JS),
            ])
            ->rule(fn (Get $get): Closure => self::halfHourRule())
            ->rule(fn (Get $get): Closure => self::rule($get, 'start'));

        $end = DateTimePicker::make('end')
            ->label($endLabel)
            ->required()
            ->seconds(false)
            ->native(false)
            ->displayFormat('M j, Y g:i A')
            ->minutesStep(30)
            ->rule(fn (Get $get): Closure => self::halfHourRule())
            ->rule(fn (Get $get): Closure => self::rule($get, 'end'));

        if ($forNewDrive) {
            $start->default(fn (): Carbon => self::nextHour());
            $end->default(fn (): Carbon => self::nextHour()->addHour());
        }

        // The rules, said in the browser under the pickers as they change (no request).
        $messages = View::make('filament.forms.drive-schedule-messages')
            ->viewData(fn ($component): array => [
                'prefix' => $component->getContainer()->getStatePath(),
                'floorNextHour' => $forNewDrive,
            ]);

        return [$start, $end, $messages];
    }

    /** The next full hour: 09:00 and 09:30 both give 10:00. */
    private static function nextHour(): Carbon
    {
        return now()->startOfHour()->addHour();
    }

    /** The half-hour choice: the picker steps by 30, but a typed minute is named here. */
    private static function halfHourRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (blank($value)) {
                return;
            }

            if (! in_array((int) Carbon::parse($value)->format('i'), [0, 30], true)) {
                $fail('Pick a time on the hour or the half hour (:00 or :30).');
            }
        };
    }

    private static function rule(Get $get, string $field): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($get, $field): void {
            $start = $get('start');
            $end = $get('end');

            if (blank($start) || blank($end)) {
                return;
            }

            $errors = BloodDriveSchedule::errors(Carbon::parse($start), Carbon::parse($end));

            if (isset($errors[$field])) {
                $fail($errors[$field]);
            }
        };
    }
}
