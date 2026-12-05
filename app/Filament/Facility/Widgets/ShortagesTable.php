<?php

namespace App\Filament\Facility\Widgets;

use App\Enums\BloodComponent;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Widgets\Concerns\ReadsFacilityLists;
use App\Services\InventoryAvailability;
use Filament\Actions\Action;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Support\Collection;

class ShortagesTable extends TableWidget
{
    use ReadsFacilityLists;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    /** @return Collection<string, array{blood_type: string, component: string, available: int, threshold: int}> */
    private function shortages(): Collection
    {
        if (! static::canView() || $this->facility() === null) {
            return collect();
        }

        $inventory = app(InventoryAvailability::class);
        $counts = $inventory->countsByCombination($this->facility()->getKey());

        return $inventory->configuredCombinations($this->facility()->getKey())
            ->filter(fn (array $settings, string $key): bool => $counts->get($key, 0) <= $settings['threshold'])
            ->map(function (array $settings, string $key) use ($counts): array {
                [$type, $rh, $component] = explode('|', $key);

                return [
                    'blood_type' => $type.($rh === 'POSITIVE' ? '+' : '-'),
                    'component' => BloodComponent::from($component)->getLabel(),
                    'available' => $counts->get($key, 0),
                    'threshold' => $settings['threshold'],
                ];
            })
            ->sortBy('available');
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Internal shortages')
            ->description(fn (): string => $this->shortages()->count().' affected categories')
            ->records(fn (): Collection => $this->shortages()->take(5))
            ->columns([
                TextColumn::make('blood_type')->label('Blood type / Rh'),
                TextColumn::make('component'),
                TextColumn::make('available')->label('Available units')->numeric(),
                TextColumn::make('threshold')->numeric(),
            ])
            ->paginated(false)
            ->poll('30s.visible')
            ->recordUrl(null)
            ->emptyStateHeading('No internal shortages')
            ->emptyStateDescription('All configured categories are above their thresholds.')
            ->headerActions([
                Action::make('viewAllShortages')
                    ->label('View all shortages')
                    ->authorize(fn (): bool => static::canView())
                    ->modalHeading('All internal shortages')
                    ->stickyModalHeader()
                    ->stickyModalFooter()
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->schema([
                        RepeatableEntry::make('shortages')
                            ->hiddenLabel()
                            ->state(fn (): array => $this->shortages()->values()->all())
                            ->table([
                                TableColumn::make('Blood type / Rh'),
                                TableColumn::make('Component'),
                                TableColumn::make('Available units'),
                                TableColumn::make('Threshold'),
                            ])
                            ->schema([
                                TextEntry::make('blood_type'),
                                TextEntry::make('component'),
                                TextEntry::make('available')->numeric(),
                                TextEntry::make('threshold')->numeric(),
                            ]),
                    ]),
            ]);
    }

    public static function canView(): bool
    {
        return BloodUnitResource::canViewAny();
    }
}
