<?php

namespace App\Filament\Donor\Pages;

use App\Filament\Concerns\InteractsWithDonorDriveActions;
use App\Models\User;
use App\Services\BloodDrives\DonorDriveRead;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmptyState;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Livewire\WithPagination;

/**
 * R5.3's donor-facing drive list: browse, and mark yourself willing.
 *
 * A panel Page rather than a public route, so the whole of the donor panel's
 * gate stack — Terms, device trust, reactivation, suspension, forced password
 * change — applies here unchanged instead of being restated.
 *
 * Viewing is deliberately ungated by eligibility. R5.3-EX14 gates the *vote*,
 * not the view: a donor who cannot give for another two years still needs to see
 * that drives exist, when they are, and where. What changes with eligibility is
 * whether the drive offers a button, and the page says which case a donor is in
 * rather than silently omitting the action.
 *
 * Every drive carries the acting donor's own willingness as a boolean and
 * nothing else. R5.3-EX17 makes a `willing` row visible only to the donor who
 * cast it; the aggregate host count belongs to staff and is never resolved to
 * people here.
 *
 * Filament Actions delegate to the existing vote methods, which re-query the
 * drive and enforce eligibility at execution time, including stale cards.
 *
 * @phpstan-import-type DriveView from DonorDriveRead
 */
class BloodDrives extends Page
{
    use InteractsWithDonorDriveActions;
    use WithPagination;

    protected static ?string $title = 'Blood drives';

    protected static ?string $navigationLabel = 'Blood drives';

    protected static BackedEnum|string|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static ?int $navigationSort = 3;

    public function content(Schema $schema): Schema
    {
        /** @var LengthAwarePaginator<int, DriveView> $drives */
        $drives = app(DonorDriveRead::class)->forDonor($this->user());

        $cards = array_map(
            fn (array $drive): Section => BloodDriveCard::make($drive, $this->driveCardActions($drive, "I'm willing")),
            $drives->items(),
        );

        return $schema->components([
            Section::make('Blood drives')
                ->description('Drives you can attend. Mark yourself willing and we will let you know if anything changes.')
                ->schema([
                    Grid::make(2)->schema($cards)->visible($drives->isNotEmpty()),
                    View::make('filament.donor.partials.pagination')
                        ->viewData(['paginator' => $drives])
                        ->columnSpanFull()
                        ->visible($drives->hasPages()),
                    EmptyState::make('No upcoming drives')
                        ->description('Drives hosted by partner facilities appear here as soon as they are scheduled.')
                        ->icon(Heroicon::OutlinedCalendarDays)
                        ->contained(false)
                        ->visible($drives->isEmpty()),
                ]),
        ]);
    }

    /**
     * Read the acting user off the donor guard rather than `$request->user()`,
     * which resolves the default `web` guard and would be null here.
     */
    private function user(): User
    {
        /** @var User $user */
        $user = Filament::auth()->user();

        return $user;
    }
}
