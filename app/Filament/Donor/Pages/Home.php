<?php

namespace App\Filament\Donor\Pages;

use App\Filament\Concerns\InteractsWithDonorDriveActions;
use App\Filament\Donor\Pages\DonorProfile\Eligibility;
use App\Filament\Donor\Resources\OpenRequests\OpenRequestResource;
use App\Filament\Donor\Widgets\DonorHomeStats;
use App\Filament\Donor\Widgets\DonorVisitUpdates;
use App\Models\User;
use App\Services\BloodDrives\DonorDriveRead;
use App\Services\BloodRequests\DonorRequestRead;
use App\Services\Donors\DonorSelfServiceRead;
use App\Support\DonorAge;
use App\Support\MarkedQrCode;
use App\Support\VisitStageGuidance;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\EmptyState;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * R4.3 personal reads are projected explicitly so new clinical fields remain
 * private. Visit data is prepared for the view rather than hydrated into public
 * Livewire properties or exposed through a clinical Resource.
 *
 * @phpstan-import-type DonorProfile from DonorSelfServiceRead
 * @phpstan-import-type DonorVisit from DonorSelfServiceRead
 * @phpstan-import-type DriveView from DonorDriveRead
 * @phpstan-import-type FeedEntry from DonorRequestRead
 */
class Home extends Page
{
    use InteractsWithDonorDriveActions;

    /**
     * Registered in the sidebar deliberately, and not just for navigation.
     *
     * `/donor` is Filament's RedirectToHomeController, which resolves its target
     * with $panel->getRedirectUrl(). That method ignores ->homeUrl() and picks
     * the FIRST item in the sidebar navigation; with no items at all it falls
     * through to url($panel->getPath()), which is `/donor` — the route being
     * served. The panel root then redirected to itself until the browser gave up
     * with ERR_TOO_MANY_REDIRECTS. ->homeUrl() alone cannot prevent this, since
     * getRedirectUrl() never consults it.
     *
     * The admin and facility panels never hit this because they have Resources,
     * so their first navigation item is a real page.
     */
    protected static bool $shouldRegisterNavigation = true;

    protected static ?string $title = 'Home';

    protected static BackedEnum|string|null $navigationIcon = Heroicon::OutlinedHome;

    protected static ?int $navigationSort = 1;

    public bool $calloutDismissed = false;

    /**
     * @var array{donorName: string, profile: DonorProfile, currentVisit: DonorVisit|null}|null
     */
    protected ?array $homeData = null;

    public function getHeading(): string
    {
        return 'Welcome back, '.$this->getViewData()['donorName'].'!';
    }

    /**
     * The donor code lives here rather than in a section or behind a redirect
     * to the profile page: staff ask for it mid-visit, so it must open over
     * whatever the donor is looking at instead of navigating away from it.
     *
     * @return list<Action>
     */
    protected function getHeaderActions(): array
    {
        /** @var User $user */
        $user = Filament::auth()->user();

        $donorCode = (string) $user->donorAccount()->value('id');
        $donorName = (string) $user->name;
        $donorQr = MarkedQrCode::svg($donorCode);

        return [
            Action::make('myQR')
                ->label('My QR')
                ->icon(Heroicon::OutlinedQrCode)
                ->color('primary')
                ->modalHeading('Your donor code')
                ->modalDescription('Show this code to staff when you arrive.')
                ->schema([
                    View::make('filament.donor.partials.donor-qr')
                        ->viewData([
                            'qr' => $donorQr,
                            'name' => $donorName,
                            'donorId' => $donorCode === '' ? '—' : $donorCode,
                        ])
                        ->key('donorCodeQr'),
                ])
                ->modalSubmitAction(false)
                ->modalCancelAction(false),
        ];
    }

    public function dismissCallout(): void
    {
        $this->calloutDismissed = true;
    }

    public function content(Schema $schema): Schema
    {
        $data = $this->getViewData();
        $profile = $data['profile'];
        $currentVisit = $data['currentVisit'];

        /** @var User $user */
        $user = Filament::auth()->user();

        /** @var LengthAwarePaginator<int, FeedEntry> $requests */
        $requests = app(DonorRequestRead::class)->feedFor($user, 3);

        /** @var LengthAwarePaginator<int, DriveView> $drives */
        $drives = app(DonorDriveRead::class)->forDonor($user, 4);

        $donor = $user->donor()->first();
        $bloodType = $donor?->blood_type === null
            ? null
            : $donor->blood_type.$this->rhSuffix($donor->rh_factor);

        return $schema->columns(1)->components([
            Grid::make(2)->schema([
                $this->nextStep($profile, $currentVisit),
                Livewire::make(DonorHomeStats::class)->key('donation-record'),
            ]),
            Section::make('Open blood requests')
                ->description($bloodType === null
                    ? 'Add your blood type to filter — showing all published requests.'
                    : "Showing requests for {$bloodType} patients.")
                ->afterHeader([
                    Action::make('viewAllRequests')
                        ->label('View all requests')
                        ->url(OpenRequestResource::getUrl('index', panel: 'donor'))
                        ->color('gray')
                        ->button()
                        ->badge($requests->total())
                        ->badgeColor('primary')
                        ->labeledFrom('lg')
                        ->icon(Heroicon::ArrowRight)
                        ->iconPosition('after'),
                ])
                ->schema([
                    ...array_map(
                        fn (array $request): Section => BloodRequestCard::make($request),
                        $requests->items(),
                    ),

                    EmptyState::make('No matching requests right now.')
                        ->description('Check back later or browse drives.')
                        ->icon(Heroicon::OutlinedClipboardDocumentList)
                        ->contained(false)
                        ->visible($requests->isEmpty()),
                ]),
            Section::make('Blood drives')
                ->description('See where you can donate next.')
                ->schema([
                    Grid::make()
                        ->schema(array_map(
                            fn (array $drive): Section => $this->driveCard($drive),
                            $drives->items(),
                        ))
                        ->visible($drives->isNotEmpty()),
                    EmptyState::make('No upcoming drives right now.')
                        ->description('Check back later for scheduled drives.')
                        ->icon(Heroicon::OutlinedCalendarDays)
                        ->contained(false)
                        ->visible($drives->isEmpty()),
                ])
                ->afterHeader([
                    Action::make('browseDrives')
                        ->label('Browse all drives')
                        ->url(BloodDrives::getUrl(panel: 'donor'))
                        ->color('gray')
                        ->button()
                        ->badge($drives->total())
                        ->badgeColor('primary')
                        ->icon(Heroicon::ChevronRight)
                        ->iconPosition('after')
                        ->labeledFrom('lg'),
                ]),
        ]);
    }

    /**
     * @param  DonorProfile  $profile
     * @param  DonorVisit|null  $currentVisit
     */
    private function nextStep(array $profile, ?array $currentVisit): Callout
    {
        if ($currentVisit !== null) {
            ['stage' => $stage, 'instruction' => $instruction] = VisitStageGuidance::for($currentVisit['status_value'] ?? '');

            $title = $stage === ''
                ? "You're checked in: visit in progress"
                : "You're checked in: waiting for {$stage}";
            $checkedIn = $currentVisit['site_name'] !== null
                ? "Checked in at {$currentVisit['site_name']} on {$currentVisit['started_at']}."
                : "Checked in on {$currentVisit['started_at']}.";
            $body = "{$checkedIn} {$instruction}";

            return Callout::make($title)
                ->description($body)
                ->info()
                ->actions([
                    Action::make('viewVisitUpdates')
                        ->label('View visit updates')
                        ->button()
                        ->color('gray')
                        ->modalHeading('Visit updates')
                        ->modalDescription('Steps staff recorded for your visit.')
                        ->schema([Livewire::make(DonorVisitUpdates::class)->key('visit-updates')])
                        ->modalSubmitAction(false),
                ]);
        }

        $status = $profile['eligibility_status'];
        $returnDate = $profile['eligible_on'] ?? $profile['deferred_until'] ?? null;

        // B110: the home says only Eligible or Not Eligible, with one line saying why; the Eligibility page has the
        // rest. A first-time donor has no interval to wait out, so they read Eligible (staff screening decides).
        [$title, $body] = match ($status) {
            'eligible' => ['Eligible', 'Staff will check that you can donate when you arrive.'],
            'first_donation' => ['Eligible', 'First donation: screening required. Staff will guide you through it.'],
            'waiting' => ['Not eligible', "Eligible again {$returnDate}."],
            // R4.1: past the oldest age to donate. Staff accept donors up to 65, so there is nothing to wait for.
            'age_limit' => ['Not eligible', 'Donors are accepted up to '.DonorAge::MAXIMUM.', so you can no longer donate. Your donation history stays here.'],
            default => ['Not eligible', 'Deferred. See your eligibility details.'],
        };

        $eligibilityDetails = Action::make('eligibilityDetails')
            ->label('Eligibility details')
            ->color('gray')
            ->url(Eligibility::getUrl(panel: 'donor'));

        $primaryAction = match ($status) {
            'deferred', 'age_limit' => null,
            'waiting' => Action::make('browseBloodDrives')
                ->label('Browse blood drives')
                ->color('gray')
                ->url(BloodDrives::getUrl(panel: 'donor')),
            default => Action::make('viewDonationSites')
                ->label('View donation sites')
                ->color('gray')
                ->url(route('facilities.index')),
        };

        return Callout::make($title)
            ->description($body)
            ->status(in_array($status, ['eligible', 'first_donation'], true) ? 'success' : 'warning')
            ->visible(fn (): bool => ! $this->calloutDismissed)
            ->controlActions($this->dismissControl())
            ->actions(array_filter([$primaryAction?->button(), $eligibilityDetails->button()]));
    }

    /**
     * @return list<Action>
     */
    private function dismissControl(): array
    {
        return [
            Action::make('dismissCallout')
                ->label('Dismiss')
                ->icon(Heroicon::OutlinedXMark)
                ->iconButton()
                ->color('gray')
                ->action(function (): void {
                    $this->dismissCallout();
                }),
        ];
    }

    /**
     * @param  DriveView  $drive
     */
    private function driveCard(array $drive): Section
    {
        return BloodDriveCard::make($drive, $this->driveCardActions($drive));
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

    private function rhSuffix(?string $rhFactor): string
    {
        return $rhFactor === 'NEGATIVE' ? '−' : '+';
    }

    public function getView(): string
    {
        return 'filament.donor.pages.home';
    }

    /**
     * @return array{donorName: string, profile: DonorProfile, currentVisit: DonorVisit|null}
     */
    protected function getViewData(): array
    {
        if ($this->homeData !== null) {
            return $this->homeData;
        }

        /** @var User $user */
        $user = Filament::auth()->user();

        $read = app(DonorSelfServiceRead::class);

        return $this->homeData = [
            'donorName' => $user->profile?->first_name ?? '',
            'profile' => $read->profile($user),
            'currentVisit' => $read->currentVisit($user),
        ];
    }
}
