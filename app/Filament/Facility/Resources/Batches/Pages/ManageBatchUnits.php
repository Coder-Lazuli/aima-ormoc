<?php

namespace App\Filament\Facility\Resources\Batches\Pages;

use App\Actions\UpdateBatchUnitsAction;
use App\Enums\BloodBatchStatus;
use App\Enums\BloodBatchTarget;
use App\Enums\BloodComponent;
use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Facility\Resources\Batches\BatchResource;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\OutboundBatches\OutboundBatchResource;
use App\Models\BloodBatch;
use App\Models\BloodRequest;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Services\BloodRequests\OpenRequestFinder;
use App\Services\BloodUnits\BatchMembership;
use App\Services\BloodUnits\BatchRequestRules;
use App\Services\BloodUnits\BatchUnitRules;
use App\Services\BloodUnits\ReservableUnitFinder;
use App\Services\BloodUnits\UnitCard;
use App\Support\ShortCode;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\ViewField;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\View;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.10 (drafted, B149): Manage units, the one way to change the units of an open batch this facility sends. It opens on the
 * units step with the batch's units already chosen: take one out with its X, add more from the list or by scanning, and Reset
 * goes back to the units the batch has. Review says what will change (adding, taking out) and asks one reason for the
 * units taken out; Submit applies both at once (UpdateBatchUnitsAction), checking the batch is as it was read.
 *
 * Another facility's stock takes any stored unit; a request's batch the units that fit the request's slots (the slots it
 * already holds count); a paper request's batch can only have units taken out.
 *
 * Opened from the batch's page (`?batch=`).
 *
 * @property-read Schema $form
 */
class ManageBatchUnits extends Page
{
    use HasGroupedBreadcrumbs;

    protected static string $resource = BatchResource::class;

    /** The list is Outbound batches, not this resource's own (B164). */
    public function hasResourceBreadcrumbs(): bool
    {
        return false;
    }

    protected function parentBreadcrumbs(): ?array
    {
        return OutboundBatchResource::crumbs();
    }

    protected string $view = 'filament.donations.record';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'Manage units';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** The batch the page was opened for. */
    public ?string $batchId = null;

    /** The units the batch has now, by serial number: what Reset goes back to and what the changes are measured from. */
    public array $saved = [];

    /** The batch's version when the page read it, so a change made by someone else in the meantime is not overwritten. */
    public int $version = 0;

    public function mount(): void
    {
        abort_unless(BatchResource::canViewAny(), 403);

        $batch = filled(request()->query('batch')) ? BloodBatch::query()->from(BatchResource::verifiedId())->find((string) request()->query('batch')) : null;

        abort_if($batch === null, 404);

        if (($why = app(BatchMembership::class)->statusRefusal($batch->status, [BloodBatchStatus::Open])) !== null) {
            Notification::make()->warning()->title('Units cannot be changed now')->body($why)->send();

            $this->redirect(OutboundBatchResource::getUrl('view', ['record' => $batch]));

            return;
        }

        $this->batchId = (string) $batch->getKey();
        $this->version = (int) $batch->version;
        $this->saved = $batch->units()->orderBy('serial_number')->pluck('serial_number')->map(fn ($serial): string => (string) $serial)->values()->all();

        $this->form->fill(['units' => $this->saved]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([
                    Wizard::make([$this->unitsStep(), $this->reviewStep()])
                        // Enter inside a field must not submit the whole form: it adds the scanned unit.
                        ->extraAlpineAttributes([
                            'x-on:keydown.enter' => 'if ($event.target.matches(\'input:not([type=checkbox]):not([type=radio])\')) { $event.preventDefault() }',
                            // The wizard listens for a click on the box around Next, so a disabled Next must be stopped before it.
                            'x-on:click.capture' => 'const box = $event.target.closest(\'.fi-sc-wizard-footer > div\'); if (box && box.querySelector(\'button[disabled]\')) { $event.stopPropagation(); $event.preventDefault() }',
                        ])
                        // Reset sits beside Next, on the units step (the cancel slot shows on the first step only).
                        ->extraAttributes(['class' => '[&_.fi-sc-wizard-footer>div:nth-child(2)]:ms-auto'])
                        // Next waits for a change, as Reset does: the selection tells both when the units differ from the saved ones.
                        ->nextAction(fn (Action $action): Action => $action->extraAttributes([
                            'x-data' => '{ changed: false }',
                            'x-on:unit-scanner-changed.window' => 'changed = $event.detail',
                            // Asks the selection again when it is drawn again, which would otherwise leave Next as if nothing changed.
                            'x-init' => "\$dispatch('unit-scanner-ask')",
                            'x-bind:disabled' => '! changed',
                        ]))
                        ->cancelAction(new HtmlString(view('filament.forms.partials.reset-units')->render()))
                        ->submitAction(new HtmlString(Blade::render('<x-filament::button type="submit" size="sm">Save changes</x-filament::button>'))),
                ])
                    ->livewireSubmitHandler('submit'),
            ])
            ->statePath('data');
    }

    private function unitsStep(): Step
    {
        return Step::make('Units')
            ->description('Take units out, or add more')
            ->schema([
                $this->heading('Units', 'The units in this batch are chosen. Take one out with its X, or add more from the list or by scanning.'),

                ViewField::make('units')
                    ->hiddenLabel()
                    ->view('filament.forms.unit-scanner')
                    ->viewData(fn (): array => [
                        'note' => $this->note(),
                        'initial' => $this->cards(array_values((array) ($this->data['units'] ?? []))),
                        'saved' => $this->cards($this->saved),
                        'managing' => true,
                        ...$this->unitPickerData(),
                    ])
                    ->default([]),
            ]);
    }

    private function reviewStep(): Step
    {
        return Step::make('Review')
            ->description('Check before you save')
            ->schema([
                $this->heading('Review', 'Check what changes in the batch'),

                View::make('filament.forms.batch-review')->viewData(fn (): array => $this->reviewData()),

                Textarea::make('reason')
                    ->label('Why units are taken out')
                    ->helperText('The facility the batch is for is told, once.')
                    ->rows(2)
                    ->maxLength(2000)
                    ->required(fn (): bool => $this->diff()['remove'] !== [])
                    ->visible(fn (): bool => $this->diff()['remove'] !== []),

                Textarea::make('notes')
                    ->label('Notes')
                    ->rows(2)
                    ->maxLength(2000),
            ]);
    }

    /** The line above the scan box: what the batch is for, and what a paper request's batch allows. */
    private function note(): string|HtmlString
    {
        $batch = $this->batch();

        if ($batch === null) {
            return '';
        }

        if ($this->isPaper($batch)) {
            return 'A paper request\'s batch cannot be added to: units can only be taken out of it. Taking out every unit cancels the batch.';
        }

        // A request's batch has no line here: what the request still needs is shown by the unit selection, from the units added.
        return $batch->request === null ? 'Taking out every unit cancels the batch.' : '';
    }

    /**
     * The units to choose from, by what the batch is for; none for a paper request's. The signature changes with the slots,
     * which makes the browser start the step again.
     *
     * @return array<string, mixed>
     */
    private function unitPickerData(): array
    {
        $batch = $this->batch();

        if ($batch === null || $this->isPaper($batch)) {
            return ['signature' => 'paper|'.$this->batchId];
        }

        $page = $this->openUnits(0, '', array_values((array) ($this->data['units'] ?? [])));
        $request = $batch->request;
        $capacity = $request === null ? null : $this->capacity($batch, $request);

        return [
            'compatible' => $page['cards'],
            'total' => $page['total'],
            'label' => $request === null ? 'Stored' : 'Compatible',
            'slots' => $capacity?->mapWithKeys(fn (int $count, string $component): array => [BloodComponent::tryFrom($component)?->getLabel() ?? $component => $count])->all(),
            'signature' => 'manage|'.$this->batchId.'|'.($capacity?->map(fn (int $count, string $component): string => $component.$count)->implode(',') ?? 'stock'),
        ];
    }

    /**
     * One page of the units to choose from, for the browser's "View more" and search, leaving out the ones it has added. It only
     * reads, and only this facility's own units.
     *
     * @param  list<string>  $added  serial numbers already added
     * @return array{cards: list<array<string, mixed>>, total: int}
     */
    public function openUnits(int $offset = 0, string $search = '', array $added = []): array
    {
        $batch = $this->batch();

        if ($batch === null || $this->isPaper($batch)) {
            return ['cards' => [], 'total' => 0];
        }

        $finder = app(ReservableUnitFinder::class);
        $facility = (int) $this->staff()->bsf_verified_id;
        $request = $batch->request;

        $query = $request === null
            ? $finder->stock($facility)
            : $finder->forRequest($facility, (string) $request->blood_type, (string) $request->rh_factor, $this->capacity($batch, $request)->keys()->all());

        $page = $finder->page($query, $search, $offset, $added, $request === null ? null : (string) $request->getKey());

        // Each unit's serial number opens the unit's page (in a new tab, from the card).
        $page['cards'] = array_map(fn (array $card): array => [...$card, 'url' => BloodUnitResource::getUrl('view', ['record' => $card['serial']])], $page['cards']);

        return $page;
    }

    /** The one scan's answer, for the box: whether the unit may be in the batch, and what to show of it. */
    public function checkScan(string $mode, ?string $serial, ?string $din, ?string $product, array $scanned = []): array
    {
        $staff = $this->staff();
        $batch = $this->batch();
        $rules = app(BatchUnitRules::class);
        $unit = $rules->find((int) $staff->bsf_verified_id, $mode === 'serial' ? $serial : null, $mode === 'label' ? $din : null, $mode === 'label' ? $product : null);

        // A number that is a DIN names several units until its product code is given: the box asks for it (R8.1).
        if ($unit === null && $mode === 'serial' && $rules->dinKnown((int) $staff->bsf_verified_id, (string) $serial)) {
            return ['ok' => false, 'needsProduct' => true, 'reason' => ''];
        }

        if ($batch === null || $unit === null || ! $rules->mayActOn($unit, $staff)) {
            return ['ok' => false, 'reason' => 'No unit with that number is held by this facility.'];
        }

        if (in_array((string) $unit->getKey(), array_map('strval', $scanned), true)) {
            return ['ok' => false, 'reason' => 'Already scanned.'];
        }

        // A unit the batch has, taken out on this page and scanned again, is simply put back.
        if (in_array((string) $unit->getKey(), $this->saved, true)) {
            return ['ok' => true, 'unit' => $this->card($unit)];
        }

        if ($this->isPaper($batch)) {
            return ['ok' => false, 'reason' => 'A paper request\'s batch cannot be added to.'];
        }

        $request = $batch->request;

        if ($request === null) {
            $reason = $rules->unitRefusal($unit, $batch);
        } else {
            // The units added on this page count against the request's open slots; the ones the batch has already hold theirs.
            $taken = $this->unitsOf(array_values(array_diff(array_map('strval', $scanned), $this->saved)))
                ->countBy(fn (BloodUnit $other): string => (string) $other->component)
                ->all();

            $reason = app(BatchRequestRules::class)->unitRefusal($unit, $request, $taken, $batch);
        }

        return $reason !== null ? ['ok' => false, 'reason' => $reason] : ['ok' => true, 'unit' => $this->card($unit)];
    }

    /**
     * What the Review step shows: the batch, what it is for, the units it will have, and what changes.
     *
     * @return array<string, mixed>
     */
    private function reviewData(): array
    {
        $batch = $this->batch();
        $diff = $this->diff();
        $request = $batch?->request;
        $paper = $batch !== null && $this->isPaper($batch);

        return [
            'title' => 'Batch: '.$this->batchId,
            'managing' => true,
            'units' => $this->cards(array_values(array_diff(array_values((array) ($this->data['units'] ?? [])), $diff['add']))),
            'adding' => $this->cards($diff['add']),
            'removing' => $this->cards($diff['remove']),
            'sectionLabel' => $paper ? 'Paper request' : ($request === null ? 'Facility' : 'Request'),
            'request' => $request === null || $paper ? null : [
                ...app(OpenRequestFinder::class)->cardFor($request, OpenRequestFinder::NETWORK),
                'url' => BloodRequestResource::getUrl('view', ['record' => $request]),
            ],
            'paper' => $paper ? [
                'facility' => (string) $batch->destination?->display_name,
                'physician' => (string) ($request->physician ?? ''),
                'patient' => (string) ($request->patient_name ?? ''),
                'group' => $request->blood_type.($request->rh_factor === 'POSITIVE' ? '+' : '-'),
            ] : null,
            'facility' => $request === null ? (string) $batch?->destination?->display_name : null,
        ];
    }

    /**
     * What changes, from the units the batch has to the units chosen.
     *
     * @return array{add: list<string>, remove: list<string>}
     */
    private function diff(): array
    {
        $desired = array_values(array_map('strval', (array) ($this->data['units'] ?? [])));

        return [
            'add' => array_values(array_diff($desired, $this->saved)),
            'remove' => array_values(array_diff($this->saved, $desired)),
        ];
    }

    /** Applies the changes in one step, and says what happened. */
    public function submit(): void
    {
        $data = $this->form->getState();
        $batch = $this->batch();
        $diff = $this->diff();

        if ($batch === null) {
            return;
        }

        try {
            $result = app(UpdateBatchUnitsAction::class)->handle(
                $batch,
                $this->staff(),
                $diff['add'],
                $diff['remove'],
                $data['reason'] ?? null,
                $data['notes'] ?? null,
                $this->version,
            );
        } catch (ValidationException|AuthorizationException $exception) {
            Notification::make()->danger()
                ->title('Nothing was changed')
                ->body($exception instanceof ValidationException ? collect($exception->errors())->flatten()->implode("\n") : $exception->getMessage())
                ->persistent()
                ->send();

            return;
        }

        $parts = array_filter([
            $result['added']->isEmpty() ? null : sprintf('%d %s added', $result['added']->count(), $result['added']->count() === 1 ? 'unit' : 'units'),
            $result['released']->isEmpty() ? null : sprintf('%d %s taken out', $result['released']->count(), $result['released']->count() === 1 ? 'unit' : 'units'),
        ]);

        Notification::make()->success()->title('Batch '.$batch->reference().': '.implode(', ', $parts))->send();

        if ($result['refused'] !== []) {
            Notification::make()->warning()
                ->title('Some units were not added')
                ->body(collect($result['refused'])->map(fn (string $reason, string $serial): string => ShortCode::of($serial).': '.$reason)->implode("\n"))
                ->persistent()
                ->send();
        }

        $this->redirect(OutboundBatchResource::getUrl('view', ['record' => $batch]));
    }

    private function batch(): ?BloodBatch
    {
        return $this->batchId === null ? null : BloodBatch::query()->from(BatchResource::verifiedId())->with(['request', 'destination'])->find($this->batchId);
    }

    private function isPaper(BloodBatch $batch): bool
    {
        return $batch->target_kind === BloodBatchTarget::Request && $batch->request?->from_unverified_bsf_id !== null;
    }

    /**
     * The request's open slots by component, as units this batch could still take.
     *
     * @return Collection<string, int>
     */
    private function openSlots(BloodRequest $request): Collection
    {
        return app(BatchRequestRules::class)->openSlots($request)->countBy(fn ($slot): string => (string) $slot->component);
    }

    /**
     * How many units of each component the batch can have for the request: the slots still open, and the ones its own units hold.
     *
     * @return Collection<string, int>
     */
    private function capacity(BloodBatch $batch, BloodRequest $request): Collection
    {
        $held = $batch->units()->get()->countBy(fn (BloodUnit $unit): string => (string) $unit->component);
        $open = $this->openSlots($request);

        return $open->keys()->merge($held->keys())->unique()->mapWithKeys(
            fn (string $component): array => [$component => (int) ($open[$component] ?? 0) + (int) ($held[$component] ?? 0)],
        );
    }

    /**
     * The facility's units with these serial numbers, in the order given.
     *
     * @param  array<int, mixed>  $serials
     * @return Collection<int, BloodUnit>
     */
    private function unitsOf(array $serials): Collection
    {
        $serials = array_values(array_map('strval', $serials));

        return BloodUnit::query()
            ->where('kept_by_verified_bsf', (int) $this->staff()->bsf_verified_id)
            ->whereIn('serial_number', $serials)
            ->get()
            ->sortBy(fn (BloodUnit $unit): int => (int) array_search((string) $unit->getKey(), $serials, true))
            ->values();
    }

    /**
     * What the box shows of the units, by serial number.
     *
     * @param  list<string>  $serials
     * @return list<array<string, mixed>>
     */
    private function cards(array $serials): array
    {
        return $this->unitsOf($serials)->map(fn (BloodUnit $unit): array => $this->card($unit))->all();
    }

    /** @return array<string, mixed> */
    private function card(BloodUnit $unit): array
    {
        return [...UnitCard::of($unit), 'url' => BloodUnitResource::getUrl('view', ['record' => $unit])];
    }

    private function staff(): BsfStaffAccount
    {
        return Filament::auth()->user()->bsfStaffAccount;
    }

    private function heading(string $title, string $description): Html
    {
        return Html::make(new HtmlString(
            '<div><h2 style="font-size: 1rem; font-weight: 600; line-height: 1.5rem;">'.e($title).'</h2>'
                .'<p style="font-size: 0.875rem; opacity: 0.7;">'.e($description).'</p></div>',
        ));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')
                ->label('Back to the batch')
                ->link()
                ->color('gray')
                ->url(fn (): string => $this->batchId === null ? OutboundBatchResource::getUrl('index') : OutboundBatchResource::getUrl('view', ['record' => $this->batchId])),
        ];
    }
}
