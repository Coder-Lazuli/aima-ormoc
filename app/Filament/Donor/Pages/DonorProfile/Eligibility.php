<?php

namespace App\Filament\Donor\Pages\DonorProfile;

use App\Filament\Donor\Clusters\DonorProfileCluster;
use App\Filament\Donor\Pages\BloodDrives;
use App\Filament\Donor\Resources\OpenRequests\OpenRequestResource;
use App\Models\User;
use App\Services\Donors\DonorSelfServiceRead;
use App\Services\Donors\EligibilityGuidance;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;

/**
 * Eligibility: return eligibility, deferral status and its expiry.
 *
 * Read through DonorSelfServiceRead so the R4.3 field allow-list holds;
 * staff screening (not this page) decides whether donation proceeds.
 */
class Eligibility extends Page
{
    protected static ?string $cluster = DonorProfileCluster::class;

    protected static ?string $title = 'Eligibility';

    protected static ?string $navigationLabel = 'Eligibility';

    protected static ?int $navigationSort = 2;

    public function content(Schema $schema): Schema
    {
        $user = $this->user();
        $read = app(DonorSelfServiceRead::class);
        $profile = $read->profile($user);
        $guidance = app(EligibilityGuidance::class)->for($user);
        $temporaryDeferralEnded = $profile['deferral_status'] === 'TEMPORARY'
            && Carbon::parse($profile['deferred_until'])->startOfDay()->lte(today());

        return $schema->columns(1)->components([
            Section::make('Donation eligibility')
                ->key('donation-eligibility')
                ->afterHeader([$this->eligibilityHelpAction($guidance['help'])])
                ->description(match ($profile['deferral_status']) {
                    'INDEFINITE' => 'Contact a blood bank about your deferral.',
                    'PERMANENT' => 'Contact a blood bank if you have questions about this restriction.',
                    default => null,
                })
                ->schema([
                    TextEntry::make('donation_eligibility')
                        ->label('Your status')
                        ->badge()
                        ->color(match ($profile['eligibility_status']) {
                            'eligible' => 'success',
                            'first_donation' => 'info',
                            'waiting' => 'warning',
                            default => 'danger',
                        })
                        ->icon(match ($profile['eligibility_status']) {
                            'eligible' => Heroicon::OutlinedCheckCircle,
                            'first_donation' => Heroicon::OutlinedInformationCircle,
                            'waiting' => Heroicon::OutlinedClock,
                            default => Heroicon::OutlinedExclamationTriangle,
                        })
                        ->state(DonorSelfServiceRead::eligibilitySummary($profile))
                        ->helperText('Staff will check that you can donate when you arrive.'),
                    TextEntry::make('donation_deferral')
                        ->label('Deferral status')
                        ->state($temporaryDeferralEnded ? 'Temporary deferral period ended' : $profile['deferral']),
                    TextEntry::make('donation_deferred_until')
                        ->label($temporaryDeferralEnded ? 'Deferral ended' : 'Deferral ends')
                        ->state($profile['deferred_until'])
                        ->visible($profile['deferral_status'] === 'TEMPORARY'),
                    // B75: the one place the facility that recorded a deferral is named, so the donor knows whom to ask.
                    TextEntry::make('donation_deferral_facility')
                        ->label('Deferred by')
                        ->state($profile['deferral_facility'])
                        ->visible($profile['deferral_facility'] !== null),
                ])
                ->footerActions([
                    Action::make('donationLocations')
                        ->label('Donation locations')
                        ->url(route('facilities.index'))
                        ->visible($guidance['show_donation_locations']),
                ]),
            ...($guidance['visit'] === null ? [] : [
                Callout::make($guidance['visit']['title'])
                    ->description($guidance['visit']['message'])
                    ->info(),
            ]),
            ...($guidance['suggestions'] === null ? [] : [
                $this->suggestions($guidance['suggestions']),
            ]),
        ]);
    }

    /**
     * @param  array{title: string, requests: int, drives: int, message: string}  $suggestions
     */
    private function suggestions(array $suggestions): Callout
    {
        return Callout::make($suggestions['title'])
            ->key('suggestions')
            ->description($suggestions['message'])
            ->success()
            ->actions([
                Action::make('viewRequests')
                    ->label('View requests')
                    ->button()
                    ->color('gray')
                    ->url(OpenRequestResource::getUrl('index', panel: 'donor'))
                    ->visible($suggestions['requests'] > 0),
                Action::make('viewDrives')
                    ->label('View drives')
                    ->button()
                    ->color('gray')
                    ->url(BloodDrives::getUrl(panel: 'donor'))
                    ->visible($suggestions['drives'] > 0),
            ]);
    }

    /**
     * @param  list<array{title: string, text: string}>  $help  The shared "About eligibility" content.
     */
    private function eligibilityHelpAction(array $help): Action
    {
        return Action::make('eligibilityHelp')
            ->label('About eligibility')
            ->tooltip('About eligibility')
            ->icon(Heroicon::OutlinedInformationCircle)
            ->iconButton()
            ->color('gray')
            ->modalHeading('About eligibility')
            ->schema(array_map(
                fn (array $entry, int $index): TextEntry => TextEntry::make('eligibility_help_'.$index)
                    ->label($entry['title'])
                    ->state($entry['text']),
                $help,
                array_keys($help),
            ))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }

    private function user(): User
    {
        /** @var User $user */
        $user = Filament::auth()->user();

        return $user;
    }
}
