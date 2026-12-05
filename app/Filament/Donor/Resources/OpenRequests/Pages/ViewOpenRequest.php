<?php

namespace App\Filament\Donor\Resources\OpenRequests\Pages;

use App\Filament\Donor\Pages\DonorProfile\Overview;
use App\Filament\Donor\Pages\Home;
use App\Filament\Donor\Resources\OpenRequests\OpenRequestResource;
use App\Filament\FacilityMark;
use App\Filament\ShareModalAction;
use App\Services\BloodRequests\DonorRequestRead;
use App\Services\BloodRequests\RequestGuidance;
use App\Support\MarkedQrCode;
use App\Support\RequestShare;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Infolists\Components\KeyValueEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;

class ViewOpenRequest extends ViewRecord
{
    protected static string $resource = OpenRequestResource::class;

    public function infolist(Schema $schema): Schema
    {
        $request = static::getResource()::getEloquentQuery()->findOrFail($this->getRecord()->getKey());
        $card = app(DonorRequestRead::class)->card($request);
        $user = Filament::auth()->user();

        $qr = MarkedQrCode::svg($card['reference']);

        // R7.4: request-specific guidance must respect the donor's current visit and eligibility (the shared rule).
        $guidance = app(RequestGuidance::class)->for($user);
        $state = $guidance['state'];
        $banks = app(DonorRequestRead::class)->donationLocations($user, $card['requesting_facility_slug']);

        return $schema->columns(['default' => 1, 'xl' => 3])->components([
            $this->profileCallout($guidance['message'])->visible($state === 'profile'),
            $this->donorVisitNotice($guidance['message'], $state === 'visit'),
            Section::make($card['blood_type'].($card['rh_factor'] === 'NEGATIVE' ? '-' : '+').' requested')
                ->key('request-summary')
                ->description(FacilityMark::draw($card['requesting_facility'], $card['requesting_facility_logo_url'], $card['requesting_facility_initials'], FacilityMark::SMALL))
                ->columnSpan(['xl' => 2])
                ->afterHeader([
                    Text::make('Emergency')
                        ->key('emergency-label')
                        ->badge()
                        ->color('danger')
                        ->visible($card['is_emergency']),
                    $this->shareAction($card['reference'], RequestShare::whyNot($request)),
                    $this->requestingFacilityDetailsAction($card['requesting_facility_slug']),
                    $this->countExplanationAction(),
                ])
                ->schema([
                    TextEntry::make('donations_needed')
                        ->hiddenLabel()
                        ->state($card['donations_needed'].' '.($card['donations_needed'] === 1 ? 'donation' : 'donations').' still needed')
                        ->size('lg')
                        ->weight(FontWeight::Bold),
                    TextEntry::make('status')
                        ->label('Status')
                        ->state($card['status'])
                        ->badge()
                        ->color(match ($card['status']) {
                            'Pending' => 'warning',
                            'Units on site' => 'info',
                            'Done' => 'success',
                            'Cancelled' => 'danger',
                        }),
                    Grid::make(['default' => 1, 'sm' => 3])->schema([
                        TextEntry::make('donations_total')
                            ->label('Total donations needed')
                            ->size('lg')
                            ->weight(FontWeight::Bold)
                            ->state($card['donations_total']),
                        TextEntry::make('donations_ongoing')
                            ->label('Donations ongoing')
                            ->size('lg')
                            ->weight(FontWeight::Bold)
                            ->state($card['donations_ongoing']),
                        TextEntry::make('units_ready')
                            ->label('Units ready')
                            ->size('lg')
                            ->weight(FontWeight::Bold)
                            ->state($card['units_ready']),
                    ]),
                    $this->referenceSection($card['reference'], $qr, 'narrow'),
                    Section::make('Suggested donation locations')
                        ->id('donation-locations')
                        ->contained(false)
                        ->schema($banks === []
                            ? [Text::make('No donation locations are listed right now. Check again before travelling.')]
                            : array_map(fn (array $bank, int $index): Section => $this->donationLocationSection(
                                $bank,
                                $bank['slug'] === $card['requesting_facility_slug'],
                                $index === 0,
                            ), $banks, array_keys($banks))),
                    Text::make('This page updates as donations arrive. You will not be told what happened to any individual donation.'),
                ]),
            $this->referenceSection($card['reference'], $qr, 'wide'),
        ]);
    }

    private function donorVisitNotice(?string $message, bool $visible): Callout
    {
        return Callout::make('Your donor account')
            ->key('donor-visit-notice')
            ->color('info')
            ->description($message)
            ->icon(Heroicon::OutlinedUserCircle)
            ->columnSpanFull()
            ->visible($visible)
            ->actions([
                Action::make('viewCurrentVisit')
                    ->label('View my visit')
                    ->url(Home::getUrl(panel: 'donor')),
            ]);
    }

    private function profileCallout(?string $message): Callout
    {
        return Callout::make('Your donor profile')
            ->description($message)
            ->status('warning')
            ->columnSpanFull()
            ->actions([
                Action::make('reviewDonorProfile')
                    ->label('Review donor profile')
                    ->button()
                    ->color('gray')
                    ->url(Overview::getUrl(panel: 'donor')),
            ]);
    }

    private function shareAction(string $reference, ?string $whyNot): Action
    {
        return ShareModalAction::forRequest(
            'shareRequest',
            RequestShare::cardUrl($reference),
            $reference,
            RequestShare::facebookUrl($reference),
            $whyNot,
        )
            ->iconButton()
            ->tooltip($whyNot ?? __('Share'))
            ->disabled($whyNot !== null);
    }

    private function requestingFacilityDetailsAction(?string $facilitySlug): Action
    {
        return Action::make('requestingFacilityDetails')
            ->label('Requesting facility details (opens in a new tab)')
            ->tooltip('Requesting facility details (opens in a new tab)')
            ->icon(Heroicon::OutlinedBuildingOffice2)
            ->iconButton()
            ->color('gray')
            ->url(fn (): ?string => $facilitySlug ? route('facilities.show', $facilitySlug) : null)
            ->openUrlInNewTab()
            ->visible($facilitySlug !== null);
    }

    private function countExplanationAction(): Action
    {
        return Action::make('countExplanation')
            ->label('About these numbers')
            ->tooltip('About these numbers')
            ->icon(Heroicon::OutlinedInformationCircle)
            ->iconButton()
            ->color('gray')
            ->modalHeading('About these numbers')
            ->schema([
                TextEntry::make('still_needed_help')
                    ->label('Still needed')
                    ->state('More donations needed after counting visits already underway. This number can change.'),
                TextEntry::make('total_help')
                    ->label('Total donations needed')
                    ->state('Every donation the request asks for, whether or not it has been given. It changes only if the facility changes the request.'),
                TextEntry::make('ongoing_help')
                    ->label('Donations ongoing')
                    ->state('Donor visits underway. A visit may end without a donation.'),
                TextEntry::make('ready_help')
                    ->label('Units ready')
                    ->state('Blood units on site for this request.'),
                Text::make('These totals cover the whole request.'),
            ])
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }

    private function referenceSection(string $reference, string $qr, string $placement): Section
    {
        $isNarrow = $placement === 'narrow';
        $entryId = 'request-reference-value'.($isNarrow ? '-narrow' : '');

        return Section::make('Show staff this reference')
            ->key('request-reference-'.$placement)
            ->icon(Heroicon::OutlinedQrCode)
            ->columnSpan(1)
            ->extraAttributes([
                'class' => $isNarrow ? 'xl:hidden' : 'hidden xl:block xl:sticky xl:top-24 self-start min-w-0 scroll-mt-24',
            ])
            ->schema([
                View::make('filament.donor.partials.request-reference')->viewData(['qr' => $qr]),
                TextEntry::make('request_reference_'.$placement)
                    ->key($entryId)
                    ->hiddenLabel()
                    ->state($reference)
                    ->fontFamily(FontFamily::Mono)
                    ->copyable()
                    ->copyMessage('Reference copied.')
                    ->alignCenter()
                    ->extraAttributes(['id' => $entryId])
                    ->columnSpanFull(),
                Callout::make()
                    ->key('reference-info')
                    ->description('It does not book a donation or reserve a slot. Staff check the request at intake.')
                    ->color('gray')
                    ->icon(Heroicon::OutlinedInformationCircle),
            ]);
    }

    /**
     * @param  array{slug: string, name: string, kind: string, address: ?string, maps_query: string, contacts: list<array{kind: string, value: string}>, distance_km: ?float, donation_days_and_hrs: list<array{day: string, is_24h: bool, open: ?string, close: ?string}>}  $bank
     */
    private function donationLocationSection(array $bank, bool $isRequester, bool $expanded): Section
    {
        $hours = collect($bank['donation_days_and_hrs'])->mapWithKeys(fn (array $hours): array => [
            $hours['day'] => $hours['is_24h']
                ? '24 hours'
                : (($hours['open'] && $hours['close'])
                    ? $hours['open'].' – '.$hours['close']
                    : 'Hours unavailable. Check with the blood bank before travelling.'),
        ])->all();

        return Section::make($bank['name'])
            ->key('donation-location-'.$bank['slug'])
            ->description($bank['address'] ?: 'Address unavailable. Check with the blood bank before travelling.')
            ->columnSpanFull()
            ->collapsible()
            ->secondary(true)
            ->collapsed(! $expanded)
            ->afterHeader([
                Text::make('Raised this request')
                    ->badge()
                    ->color('primary')
                    ->visible($isRequester),
                Action::make('viewLocation')
                    ->label('View location (opens in a new tab)')
                    ->tooltip('View location (opens in a new tab)')
                    ->icon(Heroicon::OutlinedMapPin)
                    ->iconButton()
                    ->color('gray')
                    ->url('https://www.google.com/maps/search/?api=1&query='.rawurlencode($bank['maps_query']))
                    ->openUrlInNewTab()
                    ->visible($bank['maps_query'] !== ''),
                Action::make('publicBloodBankDetails')
                    ->label('Public blood bank details (opens in a new tab)')
                    ->tooltip('Public blood bank details (opens in a new tab)')
                    ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                    ->iconButton()
                    ->color('gray')
                    ->url(route('facilities.show', $bank['slug']))
                    ->openUrlInNewTab(),
            ])
            ->schema([
                Grid::make(2)->schema([
                    TextEntry::make('distance')
                        ->label('Distance')
                        ->state($bank['distance_km'] !== null ? '≈ '.number_format($bank['distance_km'], 2).' km (approximate, straight-line)' : null)
                        ->visible($bank['distance_km'] !== null),
                    TextEntry::make('contacts')
                        ->label('Contact')
                        ->state(array_map(fn (array $contact): string => ($contact['kind'] === 'EMAIL' ? 'Email' : 'Phone number').': '.$contact['value'], $bank['contacts']))
                        ->listWithLineBreaks()
                        ->visible($bank['contacts'] !== []),
                    KeyValueEntry::make('donation_hours')
                        ->label('Donation hours')
                        ->keyLabel('Day')
                        ->valueLabel('Hours')
                        ->state($hours)
                        ->placeholder('Donation hours unavailable. Check with the blood bank before travelling.')
                        ->columnSpanFull(),
                ]),
                Text::make('Location unavailable. Check with the blood bank before travelling.')
                    ->visible($bank['maps_query'] === ''),
            ]);
    }
}
