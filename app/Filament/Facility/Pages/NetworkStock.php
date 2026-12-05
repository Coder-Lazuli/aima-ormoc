<?php

namespace App\Filament\Facility\Pages;

use App\Enums\BloodComponent;
use App\Enums\BsfStatus;
use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Services\InventoryAvailability;
use App\Support\BloodTypeOptions;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * R7.4 — what every active verified facility has available, as counts only.
 *
 * A card per facility shows one total per component across the eight blood types; a blood
 * type filter, applied in the browser, re-totals every card; opening a card shows the full 32-combination grid and the
 * facility's public contacts (R3.7). The numbers are the shared available count
 * (InventoryAvailability), as of the page load.
 *
 * Nothing about a unit is read here, only counts: unit-level data is the custodian's alone.
 */
class NetworkStock extends Page
{
    use HasGroupedBreadcrumbs;

    protected static ?string $title = 'Network stock';

    protected static ?string $navigationLabel = 'Network Stock';

    protected static string|UnitEnum|null $navigationGroup = 'Blood Units';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    protected static ?int $navigationSort = 4;

    protected static ?string $slug = 'network-stock';

    protected string $view = 'filament.facility.network-stock';

    /**
     * A link from a request's page (View matching network stock) carries the blood type to choose and the components
     * to highlight in the address. Read through selectedType() and highlightedComponents(), which ignore anything that
     * is not one of ours, since an address can be typed by hand.
     */
    #[Url]
    public mixed $type = '';

    #[Url]
    public mixed $components = [];

    /**
     * A link from the header search carries the facility whose details window opens when the page does. Read through
     * openedFacility(), which ignores anything that is not one of the facilities the page lists.
     */
    #[Url]
    public mixed $facility = '';

    public static function canAccess(): bool
    {
        $staff = Filament::auth()->user()?->bsfStaffAccount;
        $facility = Filament::getTenant();

        return $staff instanceof BsfStaffAccount
            && ! $staff->suspended
            && $facility instanceof BsfVerified
            && $facility->status === BsfStatus::Active;
    }

    /** The facility whose details window opens with the page, when the address names one of the active facilities listed. */
    public function openedFacility(): ?int
    {
        return is_numeric($this->facility) && $this->facilities()->contains(fn (BsfVerified $facility): bool => (int) $facility->getKey() === (int) $this->facility)
            ? (int) $this->facility
            : null;
    }

    /**
     * @return array<string, string>
     */
    public function bloodTypeOptions(): array
    {
        return BloodTypeOptions::combined();
    }

    /** The blood type the address asks for, in the filter's own form ("O|POSITIVE"), or '' for all types. */
    public function selectedType(): string
    {
        return is_string($this->type) && array_key_exists($this->type, BloodTypeOptions::combined()) ? $this->type : '';
    }

    /**
     * The components the address asks to highlight.
     *
     * @return list<string>
     */
    public function highlightedComponents(): array
    {
        $asked = is_array($this->components) ? $this->components : [];

        return collect(BloodComponent::cases())
            ->map(fn (BloodComponent $component): string => $component->value)
            ->filter(fn (string $value): bool => in_array($value, $asked, true))
            ->values()
            ->all();
    }

    public function stockDetails(Schema $schema): Schema
    {
        return $schema->components([
            RepeatableEntry::make('units')
                ->hiddenLabel()
                ->state(collect($this->bloodTypeOptions())->map(
                    fn (string $label, string $type): array => ['type' => $type, 'label' => $label],
                )->values()->all())
                ->table([
                    TableColumn::make('Blood type'),
                    ...array_map(
                        fn (BloodComponent $component): TableColumn => TableColumn::make($component->getLabel())
                            ->alignment(Alignment::End)
                            ->wrapHeader(),
                        BloodComponent::cases(),
                    ),
                ])
                ->schema([
                    TextEntry::make('type')
                        ->formatStateUsing(fn (string $state): string => $this->bloodTypeOptions()[$state])
                        ->weight('medium'),
                    ...array_map(
                        fn (BloodComponent $component): TextEntry => TextEntry::make($component->value)
                            ->state(0)
                            ->alignEnd()
                            ->extraAttributes(fn (Get $get): array => [
                                'class' => 'tabular-nums',
                                'x-text' => "current?.byType['{$get('type')}']['{$component->value}'] ?? 0",
                                'x-bind:class' => "{ 'w-fit rounded-md bg-primary-500/15 px-1.5 font-bold text-primary-700 dark:text-primary-300': cellMarked('{$get('type')}', '{$component->value}'), 'text-gray-400 dark:text-gray-500': (current?.byType['{$get('type')}']['{$component->value}'] ?? 0) === 0 }",
                            ]),
                        BloodComponent::cases(),
                    ),
                ]),
        ]);
    }

    /**
     * One entry per active verified facility, the viewer's own first.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function cards(): Collection
    {
        $own = (int) Filament::getTenant()?->getKey();
        $facilities = $this->facilities();
        $counts = app(InventoryAvailability::class)->countsForFacilities($facilities->modelKeys());

        return $facilities
            ->sortBy(fn (BsfVerified $facility): string => ($facility->getKey() === $own ? '0' : '1').mb_strtolower($facility->getFilamentName()))
            ->map(fn (BsfVerified $facility): array => [
                'id' => $facility->getKey(),
                'name' => $facility->getFilamentName(),
                'kind' => $facility->kind,
                'logo' => $facility->logoUrl,
                'initials' => $facility->initials(),
                'own' => $facility->getKey() === $own,
                'byType' => $this->countsByType($counts[$facility->getKey()] ?? collect()),
                'contacts' => $facility->contacts->map(fn ($contact): array => [
                    'contact' => $contact->contact,
                    'kind' => $contact->kind->getLabel(),
                ])->all(),
            ])
            ->values();
    }

    /**
     * Available units per blood type and component. The card adds these up, or picks one blood
     * type, in the browser, so changing the filter asks the server for nothing.
     *
     * @param  Collection<string, int>  $counts  keyed "type|rh_factor|component"
     * @return array<string, array<string, int>> "A|POSITIVE" => component value => available
     */
    private function countsByType(Collection $counts): array
    {
        return collect(BloodTypeOptions::combined())->keys()->mapWithKeys(fn (string $combined): array => [
            $combined => collect(BloodComponent::cases())->mapWithKeys(fn (BloodComponent $component): array => [
                $component->value => (int) $counts->get("{$combined}|{$component->value}", 0),
            ])->all(),
        ])->all();
    }

    /**
     * Active verified facilities only: suspended and decommissioned ones have nothing to ask of.
     *
     * @return Collection<int, BsfVerified>
     */
    private function facilities(): Collection
    {
        return BsfVerified::query()
            ->where('status', BsfStatus::Active->value)
            ->with(['bsf', 'contacts' => fn ($query) => $query->orderBy('created_at')->orderBy('id')])
            ->get();
    }
}
