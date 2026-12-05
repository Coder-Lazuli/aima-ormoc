<?php

namespace App\Filament\Facility\Widgets;

use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;
use LaBoiteACode\FilamentDashboardWidgets\Widgets\DetailListWidget;

abstract class FacilitySummaryWidget extends DetailListWidget implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = '30s.visible';

    protected string $view = 'filament.facility.widgets.summary';

    abstract protected function listUrl(): string;

    public function viewMoreAction(): Action
    {
        return Action::make('viewMore')
            ->label('See more')
            ->icon(Heroicon::ChevronRight)
            ->iconPosition(IconPosition::After)
            ->link()
            ->color('gray')
            ->extraAttributes(['aria-label' => 'Browse '.$this->getHeading()])
            ->url($this->listUrl());
    }
}
