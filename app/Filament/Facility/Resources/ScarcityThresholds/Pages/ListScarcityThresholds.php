<?php

namespace App\Filament\Facility\Resources\ScarcityThresholds\Pages;

use App\Actions\ConfigureScarcitySettingsAction;
use App\Actions\ConfigureScarcityThresholdsAction;
use App\Actions\ConfirmScarcitySetupAction;
use App\Enums\BloodComponent;
use App\Enums\BsfKind;
use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Facility\Resources\ScarcityThresholds\BsfScarcityThresholdResource;
use App\Models\BsfScarcityThreshold;
use App\Models\BsfVerified;
use App\Services\InventoryAvailability;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R5.4 — the facility's thresholds, grouped so an administrator can adjust many
 * at once.
 *
 * Nothing here is live and the server does no grouping. The page hands the
 * browser the facility's 32 combinations once; the group-by dropdown, plus and
 * minus and the grouping itself all run client side and stage changes per
 * combination. Save sends only the combinations that changed, so a stale page
 * cannot overwrite a threshold another administrator set on a row this one never
 * touched. The server validates and writes them in one transaction.
 */
class ListScarcityThresholds extends Page
{
    use HasGroupedBreadcrumbs;

    protected static string $resource = BsfScarcityThresholdResource::class;

    protected static ?string $title = 'Scarcity thresholds';

    protected string $view = 'filament.facility.pages.scarcity-thresholds';

    public function getHeading(): string
    {
        return 'Scarcity thresholds';
    }

    public function getSubheading(): ?string
    {
        return 'Set the level at which each blood type and component becomes visible to the public as a call for donations.';
    }

    /**
     * The facility's combinations for the client to group and stage against.
     * `order` is the display order (type, then Rh, then component).
     *
     * @return list<array{id: int, order: int, typeLabel: string, componentKey: string, componentLabel: string, threshold: int, alerts: bool, available: int}>
     */
    public function combinations(): array
    {
        $facility = $this->facility();

        if ($facility === null) {
            return [];
        }

        $setting = $facility->scarcitySetting()->first();
        $counts = app(InventoryAvailability::class)->countsByCombination($facility->getKey());
        $types = ['A', 'B', 'AB', 'O'];

        return BsfScarcityThreshold::query()
            ->where('bsf_verified_id', $facility->getKey())
            ->get()
            ->map(fn (BsfScarcityThreshold $row): array => [
                'id' => (int) $row->getKey(),
                'order' => (((int) array_search($row->type, $types, true)) * 2 + ($row->rh_factor === 'POSITIVE' ? 0 : 1)) * 10
                    + (int) array_search($row->component, BloodComponent::cases(), true),
                'typeLabel' => $row->type.($row->rh_factor === 'POSITIVE' ? '+' : '−'),
                'componentKey' => $row->component->value,
                'componentLabel' => $row->component->getLabel(),
                'threshold' => (int) $row->threshold,
                'alerts' => $setting?->alertsEnabledFor($row->component) ?? true,
                'available' => (int) ($counts[$row->combinationKey()] ?? 0),
            ])
            ->sortBy('order')
            ->values()
            ->all();
    }

    public function showsAlerts(): bool
    {
        return $this->facility()?->kind === BsfKind::BloodStation;
    }

    /** True while this facility has not been through the first-login setup (R5.4). */
    public function setupPending(): bool
    {
        $facility = $this->facility();

        return $facility !== null && ! $facility->scarcity_configured && $this->canConfigure();
    }

    /**
     * Finish the first-login setup: write any staged changes, then confirm.
     * Nothing is confirmed if the save is refused.
     *
     * @param  array<int|string, mixed>  $changes
     * @return list<array<string, mixed>>|null
     */
    public function finishSetup(array $changes = []): ?array
    {
        $actor = Filament::auth()->user()?->bsfStaffAccount;

        if ($actor === null || ! $this->canConfigure()) {
            Notification::make()->danger()->title('Only a facility administrator can change this.')->send();

            return null;
        }

        if ($changes !== [] && $this->save($changes) === null) {
            return null;
        }

        try {
            $facility = app(ConfirmScarcitySetupAction::class)->handle($actor);
        } catch (AuthorizationException) {
            Notification::make()->danger()->title('Only a facility administrator can change this.')->send();

            return null;
        }

        Notification::make()->success()->title('Scarcity setup complete')->send();

        $this->redirect(Filament::getUrl($facility));

        return $this->combinations();
    }

    public function canConfigure(): bool
    {
        return Filament::auth()->user()?->can('configure', BsfScarcityThreshold::class) ?? false;
    }

    /**
     * Write the staged changes: threshold by combination id. Combinations that
     * ended up with the same value are written together.
     *
     * @param  array<int|string, mixed>  $changes
     * @return list<array<string, mixed>>|null the refreshed combinations, or null when nothing was saved
     */
    public function save(array $changes): ?array
    {
        $actor = Filament::auth()->user()?->bsfStaffAccount;

        if ($actor === null || ! $this->canConfigure()) {
            Notification::make()->danger()->title('Only a facility administrator can change this.')->send();

            return null;
        }

        $byValue = collect($changes)
            ->filter(fn ($value, $id): bool => is_numeric($id) && is_numeric($value) && (int) $value == $value)
            ->map(fn ($value): int => (int) $value)
            ->groupBy(fn (int $value): int => $value, preserveKeys: true)
            ->map(fn ($rows) => $rows->keys()->map(fn ($id): int => (int) $id)->all());

        if ($byValue->isEmpty()) {
            return null;
        }

        try {
            DB::transaction(function () use ($byValue, $actor): void {
                foreach ($byValue as $value => $ids) {
                    app(ConfigureScarcityThresholdsAction::class)->handle(
                        // Without the panel's tenancy scope, which would silently drop another facility's id
                        // before the action can refuse the whole save for it.
                        BsfScarcityThreshold::query()->withoutGlobalScopes()->whereKey($ids)->get(),
                        $value,
                        $actor,
                    );
                }
            });
        } catch (ValidationException $exception) {
            Notification::make()->danger()->title('Unable to save')
                ->body(collect($exception->errors())->flatten()->first())->send();

            return null;
        } catch (AuthorizationException) {
            Notification::make()->danger()->title('Only a facility administrator can change this.')->send();

            return null;
        }

        Notification::make()->success()->title('Scarcity thresholds saved')->send();

        return $this->combinations();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('publicSettings')
                ->label('Public settings')
                ->icon(Heroicon::OutlinedGlobeAlt)
                ->visible(fn (): bool => $this->canConfigure())
                ->modalHeading('Public settings')
                ->fillForm(fn (): array => $this->settingsState())
                ->schema(fn (): array => $this->settingsSchema())
                ->action(function (array $data): void {
                    $this->saveSettings($data);
                }),
        ];
    }

    private function facility(): ?BsfVerified
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof BsfVerified ? $tenant : null;
    }

    /**
     * @return array{is_quantity_public_view: bool, public_alerts: array<string, bool>}
     */
    private function settingsState(): array
    {
        $setting = $this->facility()?->scarcitySetting()->first();

        return [
            'is_quantity_public_view' => (bool) $setting?->is_quantity_public_view,
            'public_alerts' => collect(BloodComponent::cases())
                ->mapWithKeys(fn (BloodComponent $component): array => [
                    $component->value => $setting?->alertsEnabledFor($component) ?? true,
                ])->all(),
        ];
    }

    /**
     * @return array<int, Toggle>
     */
    private function settingsSchema(): array
    {
        $fields = [
            Toggle::make('is_quantity_public_view')
                ->label('Show the exact count publicly')
                ->helperText('When off, the count is revealed only once stock reaches the threshold.'),
        ];

        // A blood bank carries every component, so only a station may turn alerts off.
        if (! $this->showsAlerts()) {
            return $fields;
        }

        $held = $this->heldByComponent();

        foreach (BloodComponent::cases() as $component) {
            $units = $held[$component->value] ?? 0;

            $fields[] = Toggle::make('public_alerts.'.$component->value)
                ->label("Public alerts: {$component->getLabel()}")
                ->helperText($units > 0
                    ? "Currently holds {$units} available ".($units === 1 ? 'unit' : 'units').' of this component. Turning alerts off stops public scarcity alerts for it.'
                    : 'Turn off if this facility does not carry this component, so it is not announced as a stockout.');
        }

        return $fields;
    }

    /**
     * @return array<string, int>
     */
    private function heldByComponent(): array
    {
        $facility = $this->facility();

        if ($facility === null) {
            return [];
        }

        return app(InventoryAvailability::class)->countsByCombination($facility->getKey())
            ->groupBy(fn (int $count, string $key): string => explode('|', $key)[2])
            ->map(fn ($counts): int => (int) $counts->sum())
            ->all();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function saveSettings(array $data): void
    {
        $actor = Filament::auth()->user()?->bsfStaffAccount;

        if ($actor === null) {
            throw new \LogicException('No BSF staff account is available for the current user.');
        }

        try {
            app(ConfigureScarcitySettingsAction::class)->handle($data, $actor);
        } catch (ValidationException $exception) {
            Notification::make()->danger()->title('Unable to save')
                ->body(collect($exception->errors())->flatten()->first())->send();

            return;
        } catch (AuthorizationException) {
            Notification::make()->danger()->title('Only a facility administrator can change this.')->send();

            return;
        }

        Notification::make()->success()->title('Public settings saved')->send();
    }
}
