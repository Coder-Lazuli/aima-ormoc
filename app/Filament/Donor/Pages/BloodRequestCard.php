<?php

namespace App\Filament\Donor\Pages;

use App\Filament\Donor\Resources\OpenRequests\OpenRequestResource;
use App\Filament\FacilityMark;
use App\Services\BloodRequests\DonorRequestRead;
use Filament\Actions\Action;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\View;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Enums\TextSize;
use Filament\Support\Icons\Heroicon;

/** @phpstan-import-type FeedEntry from DonorRequestRead */
final class BloodRequestCard
{
    /** @param FeedEntry $request */
    public static function make(array $request, ?string $url = null): Section
    {
        $needed = $request['donations_needed'];
        $ongoing = $request['donations_ongoing'];
        $onSite = $request['units_ready'];

        return Section::make()
            ->key('request-'.$request['reference'])
            ->columnSpanFull()
            ->compact()
            ->contained(false)
            ->schema([
                Flex::make([
                    Flex::make([
                        View::make('components.donor.blood-type')
                            ->viewData([
                                'bloodType' => $request['blood_type'].($request['rh_factor'] === 'NEGATIVE' ? '−' : '+'),
                                'isEmergency' => $request['is_emergency'],
                            ])
                            ->grow(false),
                        Grid::make(['default' => 1, 'lg' => 2])
                            ->schema([
                                Text::make($needed.($needed === 1 ? ' donation still needed' : ' donations still needed'))
                                    ->size(TextSize::Large)
                                    ->weight(FontWeight::Medium)
                                    ->color('neutral')
                                    ->columnSpanFull(),
                                Text::make(FacilityMark::draw($request['requesting_facility'], $request['requesting_facility_logo_url'] ?? null, $request['requesting_facility_initials'] ?? null, FacilityMark::SMALL))
                                    ->weight(FontWeight::Normal)
                                    ->color('neutral')
                                    ->columnSpanFull(),
                                Flex::make([
                                    Text::make($ongoing.($ongoing === 1 ? ' donation in progress' : ' donations in progress'))
                                        ->size(TextSize::Small)
                                        ->color('gray')
                                        ->grow(false),
                                    Text::make($onSite.($onSite === 1 ? ' unit on site' : ' units on site'))
                                        ->size(TextSize::Small)
                                        ->color('gray')
                                        ->grow(false),
                                ])
                                    ->from('lg')
                                    ->extraAttributes([
                                        'class' => '!gap-y-0 !space-y-0',
                                    ])
                                    ->dense()
                                    ->columnSpanFull()
                                    ->verticallyAlignCenter(),
                            ])
                            ->gap(false)
                            ->dense()
                            ->grow(),
                    ]),

                    Flex::make([
                        Text::make($request['is_emergency'] ? 'Emergency' : 'Regular')
                            ->badge()
                            ->color($request['is_emergency'] ? 'primary' : 'gray')
                            ->grow(false),
                        Action::make('viewRequest'.$request['reference'])
                            ->label('View request')
                            ->url($url ?? OpenRequestResource::getUrl('view', ['record' => $request['reference']], panel: 'donor'))
                            ->button()
                            ->icon(Heroicon::ChevronRight)
                            ->iconPosition(IconPosition::After),
                    ])
                        ->verticallyAlignCenter()
                        ->alignEnd()
                        ->grow()
                        ->dense(),
                ])
                    ->from('lg')
                    ->dense()
                    ->verticallyAlignCenter(),
            ]);
    }
}
