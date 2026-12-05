<?php

namespace App\Filament\Forms\Components;

use Closure;
use Filament\Forms\Components\Field;
use Filament\Support\Enums\Operation;

/**
 * Weekly operating-hours editor (work days, donation days) that lives entirely in
 * the browser: rows are added, removed, re-dayed and switched to "24 hours"
 * client-side (resources/views/filament/forms/components/schedule-editor.blade.php),
 * with no server round trip until the form is submitted. The server then
 * validates the whole list and stores it in the column's existing shape.
 *
 * State (what the browser edits):
 *   [['day' => 'Monday', 'is_24h' => bool, 'open' => 'HH:MM:SS', 'close' => 'HH:MM:SS'], ...]
 * Stored (what lands in the JSON column):
 *   ['day' => 'Monday', 'is_24h' => true]                              (open 24 hours)
 *   ['day' => 'Monday', 'open' => '08:00:00', 'close' => '17:00:00']   (windowed)
 */
class ScheduleEditor extends Field
{
    /** The week as the facility sees it: Sunday first. The one place the order is defined. */
    public const DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    public const DEFAULT_OPEN = '08:00:00';

    public const DEFAULT_CLOSE = '17:00:00';

    protected string $view = 'filament.forms.components.schedule-editor';

    protected int $initialRows = 0;

    protected bool|Closure $twentyFourHoursOnCreate = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->default(fn (): array => $this->defaultRows());

        $this->afterStateHydrated(function (self $component, mixed $state): void {
            $component->state(self::hydrate($state));
        });

        $this->dehydrateStateUsing(fn (mixed $state): array => self::dehydrate($state));

        $this->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
            foreach (self::validate($value) as $message) {
                $fail($message);
            }
        });
    }

    /**
     * Rows the editor starts with on a new record.
     */
    public function initialRows(int $count): static
    {
        $this->initialRows = $count;

        return $this;
    }

    /**
     * New rows (and the initial ones) default to "open 24 hours" when creating a
     * record, as the work-days editor does; editing an existing record never
     * flips a row to 24 hours on its own.
     */
    public function twentyFourHoursOnCreate(bool|Closure $condition = true): static
    {
        $this->twentyFourHoursOnCreate = $condition;

        return $this;
    }

    public function newRowsAre24Hours(): bool
    {
        return (bool) $this->evaluate($this->twentyFourHoursOnCreate)
            && $this->getContainer()->getOperation() === Operation::Create->value;
    }

    /**
     * @return list<array{day: string, is_24h: bool, open: string, close: string}>
     */
    private function defaultRows(): array
    {
        $rows = [];

        for ($i = 0; $i < $this->initialRows && $i < count(self::DAYS); $i++) {
            $rows[] = [
                'day' => self::DAYS[$i],
                'is_24h' => $this->newRowsAre24Hours(),
                'open' => self::DEFAULT_OPEN,
                'close' => self::DEFAULT_CLOSE,
            ];
        }

        return $rows;
    }

    /**
     * Stored rows -> editor state: every row gets all four keys, and a legacy
     * windowed row (no is_24h key) stays windowed.
     *
     * @return list<array{day: string, is_24h: bool, open: string, close: string}>
     */
    public static function hydrate(mixed $state): array
    {
        $rows = [];

        foreach (is_array($state) ? array_values($state) : [] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $rows[] = [
                'day' => (string) ($row['day'] ?? ''),
                'is_24h' => (bool) ($row['is_24h'] ?? false),
                'open' => (string) ($row['open'] ?? self::DEFAULT_OPEN),
                'close' => (string) ($row['close'] ?? self::DEFAULT_CLOSE),
            ];
        }

        return self::inWeekOrder($rows);
    }

    /**
     * Rows in week order (Sunday first); a row with no recognisable day goes last.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public static function inWeekOrder(array $rows): array
    {
        $order = array_flip(self::DAYS);

        usort($rows, fn (array $a, array $b): int => ($order[$a['day'] ?? ''] ?? 99) <=> ($order[$b['day'] ?? ''] ?? 99));

        return array_values($rows);
    }

    /**
     * Editor state -> the shape stored in the column. A 24-hour row keeps no times.
     *
     * @return list<array<string, mixed>>
     */
    public static function dehydrate(mixed $state): array
    {
        $rows = [];

        foreach (is_array($state) ? array_values($state) : [] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $rows[] = ($row['is_24h'] ?? false)
                ? ['day' => $row['day'] ?? null, 'is_24h' => true]
                : ['day' => $row['day'] ?? null, 'open' => self::time($row['open'] ?? null), 'close' => self::time($row['close'] ?? null)];
        }

        return self::inWeekOrder($rows);
    }

    /**
     * Everything the server checks on submit. One message per problem, naming the
     * day so a long list is still readable.
     *
     * @return list<string>
     */
    public static function validate(mixed $state): array
    {
        $rows = is_array($state) ? array_values($state) : [];
        $errors = [];
        $seen = [];

        if (count($rows) > count(self::DAYS)) {
            $errors[] = 'There can be at most one row for each day of the week.';
        }

        foreach ($rows as $index => $row) {
            $row = is_array($row) ? $row : [];
            $day = $row['day'] ?? null;
            $where = 'Row '.($index + 1);

            if (! in_array($day, self::DAYS, true)) {
                $errors[] = "{$where}: choose a day of the week.";

                continue;
            }

            if (isset($seen[$day])) {
                $errors[] = "{$day} appears more than once. Each day can only be listed once.";
            }
            $seen[$day] = true;

            if ($row['is_24h'] ?? false) {
                continue;
            }

            $open = self::time($row['open'] ?? null);
            $close = self::time($row['close'] ?? null);

            if ($open === null || $close === null) {
                $errors[] = "{$day}: Opens and Closes are required unless the day is open 24 hours.";
            } elseif ($open === $close) {
                $errors[] = "{$day}: Closes must be at a different time from Opens — use \"Open 24 hours\" for a full-day schedule.";
            }
        }

        return $errors;
    }

    /**
     * "HH:MM" or "HH:MM:SS" -> "HH:MM:SS", or null when it is not a time of day.
     */
    private static function time(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?$/', $value, $m)) {
            return null;
        }

        return sprintf('%s:%s:%s', $m[1], $m[2], $m[3] ?? '00');
    }
}
