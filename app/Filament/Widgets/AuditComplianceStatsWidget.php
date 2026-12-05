<?php

namespace App\Filament\Widgets;

use App\Enums\AuditCategory;
use App\Filament\Resources\Audit\AuditResource;
use App\Support\AuditCounts;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;
use LaBoiteACode\FilamentDashboardWidgets\Data\Detail;
use LaBoiteACode\FilamentDashboardWidgets\Widgets\DetailListWidget;

/**
 * The audit trail's recent pulse: what was recorded in the last seven days, not a lifetime total that only grows. Each
 * stat opens the audit list filtered to the events it counted.
 */
class AuditComplianceStatsWidget extends DetailListWidget implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    /** The window of the stats, in days. */
    private const DAYS = 7;

    protected static ?int $sort = 9;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected ?string $heading = 'Audit activity';

    protected ?string $headingDescription = 'Recorded events in the last 7 days.';

    protected string $view = 'filament.widgets.audit-activity';

    public function viewMoreAction(): Action
    {
        return Action::make('viewMore')
            ->label('See more')
            ->icon(Heroicon::ChevronRight)
            ->iconPosition(IconPosition::After)
            ->link()
            ->extraAttributes(['title' => false, 'aria-label' => 'Browse audit events'])
            ->color('gray')
            ->url(AuditResource::getUrl('index'));
    }

    /** @return list<Detail> */
    protected function getDetails(): array
    {
        return [
            Detail::make('Events, last 7 days', AuditCounts::lastDays(self::DAYS))
                ->url($this->listUrl()),

            Detail::make('Events today', AuditCounts::lastDays(1))
                ->url($this->listUrl(1)),

            Detail::make('Security events', AuditCounts::lastDays(self::DAYS, AuditCategory::Security))
                ->url($this->listUrl(self::DAYS, AuditCategory::Security)),

            Detail::make('Privacy events', AuditCounts::lastDays(self::DAYS, AuditCategory::Privacy))
                ->url($this->listUrl(self::DAYS, AuditCategory::Privacy)),
        ];
    }

    protected function listUrl(int $days = self::DAYS, ?AuditCategory $category = null): string
    {
        return AuditResource::getUrl('index', ['filters' => AuditCounts::listFilters($days, $category)]);
    }
}
