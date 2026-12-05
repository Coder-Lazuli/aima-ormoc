<?php

namespace App\Support;

use App\Enums\AuditCategory;
use App\Models\Audit;
use App\Models\AuditActionType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * The audit counts the app admin's dashboard shows, written once. Each is over a recent window, because a lifetime total
 * only ever grows and says nothing to act on, and each can say the list filter that shows the events it counted.
 */
final class AuditCounts
{
    /**
     * Events recorded from the start of the day $days ago to now (1 is today), optionally of one category or one action.
     */
    public static function lastDays(int $days, ?AuditCategory $category = null, ?string $actionCode = null): int
    {
        return self::query($days, $category, $actionCode)->count();
    }

    /**
     * Events per day for the last seven days, oldest first, for a stat's trend line.
     *
     * @return list<int>
     */
    public static function trend(): array
    {
        $perDay = Audit::query()
            ->selectRaw('DATE(created_at) as date, COUNT(*) as aggregate')
            ->where('created_at', '>=', Carbon::now()->subDays(6)->startOfDay())
            ->groupBy('date')
            ->orderBy('date')
            ->pluck('aggregate', 'date')
            ->all();

        return collect(range(6, 0))
            ->map(fn (int $daysAgo): int => (int) ($perDay[Carbon::now()->subDays($daysAgo)->toDateString()] ?? 0))
            ->all();
    }

    /**
     * The audit list's own filters for the same events, as a link carries them: what the list then shows is what was counted.
     *
     * @return array<string, mixed>
     */
    public static function listFilters(int $days, ?AuditCategory $category = null, ?string $actionCode = null): array
    {
        $filters = ['created_at' => ['created_from' => self::from($days)->toDateString(), 'created_until' => null]];

        if ($category !== null) {
            $filters['category'] = ['value' => $category->value];
        }

        if ($actionCode !== null) {
            $filters['action_id'] = ['value' => (string) AuditActionType::query()->where('code', $actionCode)->value('id')];
        }

        return $filters;
    }

    /**
     * @return Builder<Audit>
     */
    private static function query(int $days, ?AuditCategory $category, ?string $actionCode): Builder
    {
        return Audit::query()
            ->whereDate('created_at', '>=', self::from($days)->toDateString())
            ->when($category !== null, fn (Builder $query): Builder => $query->whereHas(
                'action',
                fn (Builder $action): Builder => $action->where('category', $category->value),
            ))
            ->when($actionCode !== null, fn (Builder $query): Builder => $query->whereHas(
                'action',
                fn (Builder $action): Builder => $action->where('code', $actionCode),
            ));
    }

    private static function from(int $days): Carbon
    {
        return Carbon::now()->subDays($days - 1)->startOfDay();
    }
}
