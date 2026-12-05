<?php

namespace App\Filament\Donor\Pages;

use App\Filament\FacilityMark;
use App\Filament\ShareModalAction;
use CodeWithDennis\FilamentLucideIcons\Enums\LucideIcon;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\HtmlString;

/**
 * Pure-native blood drive card.
 *
 * Replaces the hybrid `x-blood-drive-card` Blade wrapper with schema primes
 * only (Section, TextEntry, Grid, actions), so the donor Home grid and the
 * BloodDrives page share one rendering path. Rendering never queries donor
 * identities or eligibility: everything comes from the donor read model.
 *
 * @phpstan-import-type DriveView from \App\Services\BloodDrives\DonorDriveRead
 */
final class BloodDriveCard
{
    /**
     * @param  DriveView  $drive
     * @param  list<Action>  $actions
     */
    public static function make(array $drive, array $actions = []): Section
    {
        $title = $drive['title'] ?? $drive['venue_name'];

        // B99: the host is its mark and name; the accepted partners follow in words. Organization partners stay out of
        // the header: a drive with many (or long) names breaks it. They render as badges below, capped so the card
        // stays compact.
        $hostLine = new HtmlString(
            FacilityMark::draw($drive['host_name'], $drive['host_logo_url'] ?? null, $drive['host_initials'] ?? null, FacilityMark::SMALL)->toHtml()
            .($drive['partners'] ? e(' · with '.implode(', ', $drive['partners'])) : ''),
        );

        $orgPartners = array_values($drive['organization_partners'] ?? []);

        $isCancelled = (bool) $drive['cancelled'];
        $phase = $drive['phase'];

        [$phaseLabel, $phaseIcon, $phaseColor] = match (true) {
            $isCancelled => ['Cancelled', LucideIcon::CircleX, 'danger'],
            $phase === 'Ongoing' => ['Ongoing', LucideIcon::Handshake, 'success'],
            $phase === 'Finished' => ['Finished', LucideIcon::CircleCheck, 'gray'],
            default => ['Upcoming', LucideIcon::CalendarHeart, 'info'],
        };

        $id = $drive['id'];
        $share = $drive['share'] ?? null;

        // The Ongoing badge already says the drive started; repeating the vote
        // reason underneath adds noise.
        $blockedReason = $phase === 'Ongoing' ? null : $drive['vote_blocked_reason'];
        [$startDate, $startTime] = self::dateParts($drive['starts_at']);
        [$endDate, $endTime] = self::dateParts($drive['ends_at']);

        $section = Section::make($title)
            ->key('drive-'.$id)
            ->description($hostLine)
            ->compact(true)
            ->secondary()
            ->extraAttributes([
                'class' => '[&_.fi-section-header-text-ctn]:min-w-0 [&_.fi-section-header-heading]:max-w-[70ch] [&_.fi-section-header-heading]:truncate',
            ])
            ->afterHeader([
                ...$actions,
                ActionGroup::make([
                    ...($share === null ? [] : [ShareModalAction::forDrive("shareDrive{$id}", $share, $id)]),
                    Action::make("details{$id}")
                        ->label('Details')
                        ->icon(Heroicon::OutlinedInformationCircle)
                        ->modalHeading('Additional details')
                        ->schema([
                            TextEntry::make("details_host_{$id}")
                                ->label('Host')
                                ->icon(Heroicon::OutlinedBuildingOffice2)
                                ->state($drive['host_name']),
                            TextEntry::make("details_address_{$id}")
                                ->label('Venue address')
                                ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                                ->state($drive['complete_address'])
                                ->url('https://www.google.com/maps/search/?api=1&query='.urlencode($drive['maps_query']))
                                ->openUrlInNewTab(),
                            TextEntry::make("details_partners_{$id}")
                                ->label('Partners')
                                ->state($drive['partners'])
                                ->badge()
                                ->visible($drive['partners'] !== []),
                            TextEntry::make("details_org_partners_{$id}")
                                ->label('Organization partners')
                                ->state(self::partnerBadges($orgPartners))
                                ->badge()
                                ->color('gray'),
                            TextEntry::make("details_note_{$id}")
                                ->label('Note')
                                ->state((string) $blockedReason)
                                ->visible(filled($blockedReason)),
                            TextEntry::make("details_posted_{$id}")
                                ->label('Posted')
                                ->state($drive['posted_at']),
                        ])
                        ->modalSubmitAction(false),
                ])
                    ->iconButton()
                    ->icon(Heroicon::OutlinedEllipsisVertical)
                    ->color('gray'),
            ])
            ->schema([
                ImageEntry::make("banner_{$id}")
                    ->hiddenLabel()
                    ->state($drive['banner_url'])
                    ->checkFileExistence(false)
                    ->imageHeight('12rem')
                    ->extraImgAttributes([
                        'alt' => "Banner for {$title}",
                        'class' => 'w-full rounded-lg object-cover',
                    ])
                    ->visible(filled($drive['banner_url'])),
                TextEntry::make('status')
                    ->label('Status')
                    ->state($phaseLabel)
                    ->badge()
                    ->icon($phaseIcon)
                    ->color($phaseColor),
                Grid::make(['default' => 2, 'sm' => 2, 'lg' => 2])->schema([
                    TextEntry::make('starts_at')
                        ->label('Starts')
                        ->state([$startDate, $startTime])
                        ->listWithLineBreaks()
                        ->extraAttributes(['class' => 'sm:[&_.fi-in-text-item]:inline sm:[&_.fi-in-text-item]:mr-1'])
                        ->weight(FontWeight::Medium),
                    TextEntry::make('ends_at')
                        ->label('Ends')
                        ->state([$endDate, $endTime])
                        ->listWithLineBreaks()
                        ->extraAttributes(['class' => 'sm:[&_.fi-in-text-item]:inline sm:[&_.fi-in-text-item]:mr-1'])
                        ->weight(FontWeight::Medium),
                ]),
                Section::make('Details')
                    ->collapsible()
                    ->collapsed(true)
                    ->compact()

                    ->contained(false)
                    ->extraAttributes([
                        'class' => '[&_.fi-section-header-heading]:text-sm',
                    ])
                    ->schema([
                        TextEntry::make('host_name')
                            ->label('Host')
                            ->icon(Heroicon::OutlinedBuildingOffice2)
                            ->state($drive['host_name'])
                            ->weight(FontWeight::Medium),
                        TextEntry::make('complete_address')
                            ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                            ->state($drive['complete_address'])
                            ->url('https://www.google.com/maps/search/?api=1&query='.urlencode($drive['maps_query']))
                            ->openUrlInNewTab()
                            ->limit(60)
                            ->lineClamp(1),
                        TextEntry::make('organization_partners')
                            ->label('Organization partners')
                            ->state(self::partnerBadges($orgPartners))
                            ->badge()
                            ->color('gray'),
                    ]),
            ]);

        if ($actions === [] && filled($blockedReason)) {
            return $section->footer([
                Text::make($blockedReason)->color('gray')->size(TextSize::Small),
            ]);
        }

        return $section;
    }

    /**
     * Split "M j, Y g:i A" into date and time lines for listWithLineBreaks().
     *
     * @return array{string, string}
     */
    private static function dateParts(string $value): array
    {
        if (preg_match('/^(.*\d{4})\s+(.+)$/', trim($value), $matches) === 1) {
            return [$matches[1], $matches[2]];
        }

        return [$value, ''];
    }

    /**
     * Cap partner badges so the card stays compact. An event with no partners
     * still shows a dash so the entry reads as intentional, not missing.
     *
     * @param  list<string>  $partners
     * @return list<string>
     */
    private static function partnerBadges(array $partners): array
    {
        if ($partners === []) {
            return ['—'];
        }

        if (count($partners) <= 3) {
            return array_values($partners);
        }

        return [...array_slice($partners, 0, 3), '+'.(count($partners) - 3).' more'];
    }
}
