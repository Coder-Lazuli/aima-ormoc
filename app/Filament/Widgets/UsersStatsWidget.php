<?php

namespace App\Filament\Widgets;

use App\Enums\UserStatus;
use App\Filament\Resources\Users\Accounts\Pages\ListAccounts;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use LaBoiteACode\FilamentDashboardWidgets\Data\BreakdownItem;
use LaBoiteACode\FilamentDashboardWidgets\Widgets\BreakdownWidget;

class UsersStatsWidget extends BreakdownWidget
{
    protected static ?int $sort = 2;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.breakdown-with-header-action';

    public function viewMoreAction(): Action
    {
        return Action::make('viewMore')
            ->label('See more')
            ->icon(Heroicon::ChevronRight)
            ->iconPosition(IconPosition::After)
            ->link()
            ->extraAttributes(['title' => false, 'aria-label' => 'Browse users'])
            ->color('gray')
            ->url(ListAccounts::getUrl());
    }

    public function getHeading(): ?string
    {
        return 'Total Users: '.Number::format(User::query()->count());
    }

    public function getHeadingDescription(): ?string
    {
        return $this->newAccountsThisMonthDescription($this->newAccountsThisMonth(), 'user');
    }

    /** @return list<BreakdownItem> */
    protected function getItems(): array
    {
        return [
            BreakdownItem::make('Verified', $this->countByStatus(UserStatus::Verified))->color('primary'),
            BreakdownItem::make('Unverified', $this->countByStatus(UserStatus::Unverified))->color('gray'),
        ];
    }

    protected function countByStatus(UserStatus $status): int
    {
        return User::query()
            ->where('status', $status->value)
            ->count();
    }

    protected function newAccountsThisMonth(): int
    {
        return User::query()
            ->whereBetween('created_at', [now()->startOfMonth(), now()])
            ->count();
    }

    protected function newAccountsThisMonthDescription(int $count, string $type): string
    {
        $month = now()->format('F');

        return $count === 0
            ? 'No new '.Str::plural($type, $count)." this {$month}"
            : "+{$count} ".Str::plural($type, $count)." this {$month}";
    }
}
