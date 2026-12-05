<?php

namespace App\Filament\Widgets;

use App\Enums\BsfKind;
use App\Filament\Resources\BloodServiceFacilities\Verified\BsfVerifiedResource;
use App\Models\BsfVerified;
use Filament\Actions\Action;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Number;
use LaBoiteACode\FilamentDashboardWidgets\Data\BreakdownItem;
use LaBoiteACode\FilamentDashboardWidgets\Widgets\BreakdownWidget;

class BloodServiceFacilitiesStatsWidget extends BreakdownWidget
{
    protected static ?int $sort = 7;

    protected static bool $isLazy = false;

    protected string $view = 'filament.widgets.breakdown-with-header-action';

    public function viewMoreAction(): Action
    {
        return Action::make('viewMore')
            ->label('See more')
            ->icon(Heroicon::ChevronRight)
            ->iconPosition(IconPosition::After)
            ->link()
            ->extraAttributes(['title' => false, 'aria-label' => 'Browse facilities'])
            ->color('gray')
            ->url(BsfVerifiedResource::getUrl('index'));
    }

    public function getHeading(): ?string
    {
        return 'Verified BSF: '.Number::format(BsfVerified::query()->count());
    }

    /** @return list<BreakdownItem> */
    protected function getItems(): array
    {
        return [
            BreakdownItem::make('Blood Banks', BsfVerified::query()->where('kind', BsfKind::BloodBank)->count())->color('primary'),
            BreakdownItem::make('Blood Stations', BsfVerified::query()->where('kind', BsfKind::BloodStation)->count())->color('gray'),
        ];
    }
}
