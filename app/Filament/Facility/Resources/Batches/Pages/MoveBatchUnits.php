<?php

namespace App\Filament\Facility\Resources\Batches\Pages;

use App\Actions\MoveBatchUnitsAction;
use App\Enums\BloodBatchStatus;
use App\Enums\BloodBatchTarget;
use App\Enums\BloodComponent;
use App\Filament\Concerns\BuildsBatchTarget;
use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Concerns\PicksOpenRequests;
use App\Filament\Concerns\SkipsWizardSteps;
use App\Filament\Facility\Resources\Batches\BatchResource;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestDisplay;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\DonationAttempts\DonationStageForms;
use App\Filament\Facility\Resources\OutboundBatches\OutboundBatchResource;
use App\Models\BloodBatch;
use App\Models\BloodRequest;
use App\Models\BloodServiceFacility;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Services\BloodRequests\OpenRequestFinder;
use App\Services\BloodUnits\BatchMembership;
use App\Services\BloodUnits\BatchPaperRequestRules;
use App\Services\BloodUnits\BatchRequestRules;
use App\Services\BloodUnits\BatchUnitRules;
use App\Services\BloodUnits\ReservableUnitFinder;
use App\Services\BloodUnits\UnitCard;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\ViewField;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Utilities\Get;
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
 * R4.2.10, R5.2 (drafted, B149): Move units, from one open batch this facility sends to any other of its open batches, or to a
 * new one for any target. The steps: where they go (a selection of this facility's open batches, each with its target and
 * units, this one among them as the current batch, and New Batch first), for a new batch only what it is for and its
 * destination, as Create batch asks them, then the units (scanned, or clicked in the list of the batch's own units under the
 * Moved section, whose X puts a unit back; a unit that is not in the batch is refused), and a review. The destination is known
 * by then, so the units it would refuse are greyed out with the reason, and a request's open slots are shown as the unit
 * selection shows them. Submit moves them in one step and all or nothing (MoveBatchUnitsAction); the old target is told its
 * units are withdrawn and the new one that they are coming.
 *
 * A paper request's batch can be moved out of but not into, so it is not offered as a destination.
 *
 * Opened from the batch's page (`?batch=`).
 *
 * @property-read Schema $form
 */
class MoveBatchUnits extends Page
{
    use BuildsBatchTarget;
    use HasGroupedBreadcrumbs;
    use PicksOpenRequests;
    use SkipsWizardSteps;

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

    protected static ?string $title = 'Move units';

    private const PAPER_FIELDS = ['physician', 'patient_name', 'paper_blood_group'];

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** The batch the page was opened for. */
    public ?string $batchId = null;

    /** The units the batch has when the page opens: what Moved and the list under it are made of. */
    public array $saved = [];

    /** The batch's version when the page read it, so a change made by someone else in the meantime is not overwritten. */
    public int $version = 0;

    /** What the units chosen were checked against: when the destination changes, they are chosen again. */
    public string $unitsFor = '';

    public function mount(): void
    {
        abort_unless(BatchResource::canViewAny(), 403);

        $batch = filled(request()->query('batch')) ? BloodBatch::query()->from(BatchResource::verifiedId())->find((string) request()->query('batch')) : null;

        abort_if($batch === null, 404);

        if (($why = app(BatchMembership::class)->statusRefusal($batch->status, [BloodBatchStatus::Open])) !== null) {
            Notification::make()->warning()->title('Units cannot be moved now')->body($why)->send();

            $this->redirect(OutboundBatchResource::getUrl('view', ['record' => $batch]));

            return;
        }

        $this->batchId = (string) $batch->getKey();
        $this->version = (int) $batch->version;
        $this->saved = $batch->units()->orderBy('serial_number')->pluck('serial_number')->map(fn ($serial): string => (string) $serial)->values()->all();

        $this->form->fill([
            // The units to move: none chosen yet.
            'units' => [],
            // New Batch, the first choice: the batch it is in cannot be chosen.
            'destination' => 'new',
            'kind' => 'facility',
            'paper_blood_group' => array_key_first(DonationStageForms::BLOOD_GROUPS),
        ]);

        $this->unitsFor = $this->planSignature();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([
                    Wizard::make([$this->moveToStep(), $this->kindStep(), $this->destinationStep(), $this->unitsStep(), $this->reviewStep()])
                        // Enter inside a field must not submit the whole form.
                        ->extraAlpineAttributes([
                            // The two steps for a new batch are passed over, with no request, when another batch is chosen.
                            ...$this->skipStepsWhen("\$wire.data.destination !== 'new'", 'batch-for|batch-target'),
                            'x-on:keydown.enter' => 'if ($event.target.matches(\'input:not([type=checkbox]):not([type=radio])\')) { $event.preventDefault() }',
                            // The wizard listens for a click on the box around Next, so a disabled Next must be stopped before it.
                            'x-on:click.capture' => 'const box = $event.target.closest(\'.fi-sc-wizard-footer > div\'); if (box && box.querySelector(\'button[disabled]\')) { $event.stopPropagation(); $event.preventDefault() }',
                        ])
                        // Next waits for a unit moved, as Reset does: the selection tells both when the units differ from the batch's.
                        ->nextAction(fn (Action $action): Action => $action->extraAttributes([
                            'x-data' => '{ changed: false }',
                            'x-on:unit-scanner-changed.window' => 'changed = $event.detail',
                            // Asks the selection again when it is drawn again, which would otherwise leave Next as if nothing changed.
                            'x-init' => "\$dispatch('unit-scanner-ask')",
                            // The units step needs a unit moved.
                            'x-bind:disabled' => 'getStepIndex(step) === 3 && ! changed',
                        ]))
                        ->submitAction(new HtmlString(Blade::render('<x-filament::button type="submit" size="sm">Move units</x-filament::button>'))),
                ])
                    ->livewireSubmitHandler('submit'),
            ])
            ->statePath('data');
    }

    private function unitsStep(): Step
    {
        return Step::make('Units')
            ->key('batch-units')
            ->description('Scan or choose the units to move')
            ->schema([
                $this->heading('Units', 'Scan each unit to move, or choose it from the batch\'s units below. A unit the destination cannot take is greyed out, with the reason. Put one back with its X.'),

                ViewField::make('units')
                    ->hiddenLabel()
                    ->view('filament.forms.unit-scanner')
                    ->viewData(fn (): array => [
                        'initial' => $this->cards(array_values((array) ($this->data['units'] ?? []))),
                        // Reset goes back to none moved, beside the heading: the footer's slot for it shows on the first step only.
                        'saved' => [],
                        'resetInline' => true,
                        'managing' => true,
                        // A unit is found by scanning it (only the batch's own are taken), or clicked in the list under Moved.
                        'search' => false,
                        'scanLabel' => 'Move unit',
                        'title' => 'Moved',
                        'emptyText' => 'No unit moved yet.',
                        ...$this->unitPickerData(),
                    ])
                    ->default([]),
            ]);
    }

    /**
     * The one scan's answer, for the box: the unit is taken when it is one of this batch's and the destination takes it, and
     * refused otherwise (another batch's unit, another facility's and a number that does not exist read the same).
     */
    public function checkScan(string $mode, ?string $serial, ?string $din, ?string $product, array $scanned = []): array
    {
        $staff = $this->staff();
        $rules = app(BatchUnitRules::class);
        $unit = $rules->find((int) $staff->bsf_verified_id, $mode === 'serial' ? $serial : null, $mode === 'label' ? $din : null, $mode === 'label' ? $product : null);

        // A number that is a DIN names several units until its product code is given: the box asks for it (R8.1).
        if ($unit === null && $mode === 'serial' && $rules->dinKnown((int) $staff->bsf_verified_id, (string) $serial)) {
            return ['ok' => false, 'needsProduct' => true, 'reason' => ''];
        }

        if ($unit === null || ! $rules->mayActOn($unit, $staff) || (string) $unit->batch_id !== (string) $this->batchId) {
            return ['ok' => false, 'reason' => 'Not in this batch.'];
        }

        if (in_array((string) $unit->getKey(), array_map('strval', $scanned), true)) {
            return ['ok' => false, 'reason' => 'Already scanned.'];
        }

        $plan = $this->destinationPlan();

        if (($reason = $this->refusal($unit, $plan, $this->takenBy($plan, $scanned))) !== null) {
            return ['ok' => false, 'reason' => $reason];
        }

        return ['ok' => true, 'unit' => [...UnitCard::of($unit), 'url' => BloodUnitResource::getUrl('view', ['record' => $unit])]];
    }

    /**
     * The batch's own units, listed under Moved for choosing, as Create batch lists the units to choose from, and for a request
     * the slots it has open. The signature changes with the destination, which makes the browser start the step again.
     *
     * @return array<string, mixed>
     */
    private function unitPickerData(): array
    {
        $plan = $this->destinationPlan();
        $page = $this->openUnits(0, '', array_values((array) ($this->data['units'] ?? [])));
        $slots = $this->slotsOf($plan);

        return [
            'compatible' => $page['cards'],
            'total' => $page['total'],
            'label' => 'In the batch',
            'slots' => $slots,
            'signature' => 'move|'.$this->batchId.'|'.$this->planSignature().'|'.json_encode($slots),
        ];
    }

    /**
     * One page of the batch's units, for the browser's "View more" and search, leaving out the ones it has chosen, each with why
     * the destination would refuse it, when it would. It only reads, and only this batch's units.
     *
     * @param  list<string>  $added  serial numbers already chosen
     * @return array{cards: list<array<string, mixed>>, total: int}
     */
    public function openUnits(int $offset = 0, string $search = '', array $added = []): array
    {
        if ($this->batchId === null || $this->batch() === null) {
            return ['cards' => [], 'total' => 0];
        }

        $page = app(ReservableUnitFinder::class)->page(BloodUnit::query()->where('batch_id', $this->batchId), $search, $offset, $added);

        $plan = $this->destinationPlan();
        $units = BloodUnit::query()->whereIn('serial_number', array_column($page['cards'], 'serial'))->get()->keyBy(fn (BloodUnit $unit): string => (string) $unit->getKey());

        // Each unit's serial number opens the unit's page (in a new tab, from the card).
        $page['cards'] = array_map(fn (array $card): array => [
            ...$card,
            'url' => BloodUnitResource::getUrl('view', ['record' => $card['serial']]),
            'blocked' => $units->has($card['serial']) ? $this->refusal($units[$card['serial']], $plan) : null,
        ], $page['cards']);

        return $page;
    }

    /**
     * Where the units go, as the rules that would take them need it: for a facility's stock nothing is asked of a unit; for a
     * request its blood type, a stored unit, a slot and no failed crossmatch; for a paper request the blood type it asks for.
     * The slots the units free in this batch's own request count as open when the units go back to that request.
     *
     * @return array{kind: string, request: BloodRequest|null, group: string|null, freed: array<string, int>}
     */
    private function destinationPlan(): array
    {
        $none = ['kind' => 'none', 'request' => null, 'group' => null, 'freed' => []];
        $choice = (string) ($this->data['destination'] ?? '');

        if ($choice === '' || $choice === $this->batchId) {
            return $none;
        }

        if ($choice === 'new') {
            return match ((string) ($this->data['kind'] ?? 'facility')) {
                'request' => $this->requestPlan($this->requestFor($this->data['request_id'] ?? null)),
                'paper' => [...$none, 'kind' => 'paper', 'group' => (string) ($this->data['paper_blood_group'] ?? '')],
                default => [...$none, 'kind' => 'stock'],
            };
        }

        $to = BloodBatch::query()->from(BatchResource::verifiedId())->with('request')->find($choice);

        if ($to === null) {
            return $none;
        }

        return $to->target_kind === BloodBatchTarget::Facility ? [...$none, 'kind' => 'stock'] : $this->requestPlan($to->request);
    }

    /**
     * @return array{kind: string, request: BloodRequest|null, group: string|null, freed: array<string, int>}
     */
    private function requestPlan(?BloodRequest $request): array
    {
        $source = $this->batch();
        $freed = [];

        if ($request !== null && $source !== null && (string) $source->request_id === (string) $request->getKey()) {
            foreach ($source->units()->get() as $unit) {
                $freed[(string) $unit->component] = ($freed[(string) $unit->component] ?? 0) - 1;
            }
        }

        return ['kind' => 'request', 'request' => $request, 'group' => null, 'freed' => $freed];
    }

    /** What the chosen destination is, as a line: the units chosen are chosen again when it changes. */
    private function planSignature(): string
    {
        $plan = $this->destinationPlan();

        return match ($plan['kind']) {
            'request' => 'request:'.($plan['request']?->getKey() ?? '-'),
            'paper' => 'paper:'.$plan['group'],
            default => $plan['kind'],
        };
    }

    /** The units chosen are chosen again when the destination they were checked against has changed. */
    private function unitsFollowDestination(): void
    {
        $signature = $this->planSignature();

        if ($signature === $this->unitsFor) {
            return;
        }

        $this->unitsFor = $signature;
        $this->data['units'] = [];
    }

    /**
     * Why the destination would refuse the unit, or null when it takes it. The unit is looked at as it will be once it is out
     * of this batch (free of its batch and its slot), with the rules each side already has.
     *
     * @param  array{kind: string, request: BloodRequest|null, group: string|null, freed: array<string, int>}  $plan
     * @param  array<string, int>|null  $taken  slots already taken by the units chosen (negative: freed), by component
     */
    private function refusal(BloodUnit $unit, array $plan, ?array $taken = null): ?string
    {
        $free = clone $unit;
        $free->batch_id = null;
        $free->request_unit_id = null;
        $free->setRelation('batch', null);

        return match ($plan['kind']) {
            'request' => $plan['request'] === null
                ? 'Choose the blood request first.'
                : app(BatchRequestRules::class)->unitRefusal($free, $plan['request'], $taken ?? $plan['freed']),
            'paper' => app(BatchPaperRequestRules::class)->unitRefusal($free, (string) $plan['group']),
            default => null,
        };
    }

    /**
     * The slots the units already scanned take of the request, by component, less the ones this batch's units free.
     *
     * @param  array{kind: string, request: BloodRequest|null, group: string|null, freed: array<string, int>}  $plan
     * @param  array<int, mixed>  $scanned
     * @return array<string, int>
     */
    private function takenBy(array $plan, array $scanned): array
    {
        $taken = $plan['freed'];

        foreach ($this->unitsOf($scanned) as $unit) {
            $taken[(string) $unit->component] = ($taken[(string) $unit->component] ?? 0) + 1;
        }

        return $taken;
    }

    /**
     * How many units of each component the request takes from this move, by the component's label: its open slots, and the ones
     * the units free when they go back to it. Null when the destination is not a request.
     *
     * @param  array{kind: string, request: BloodRequest|null, group: string|null, freed: array<string, int>}  $plan
     * @return array<string, int>|null
     */
    private function slotsOf(array $plan): ?array
    {
        if ($plan['kind'] !== 'request' || $plan['request'] === null) {
            return null;
        }

        $open = app(BatchRequestRules::class)->openSlots($plan['request'])->countBy(fn ($slot): string => (string) $slot->component);

        return $open->keys()->merge(array_keys($plan['freed']))->unique()->mapWithKeys(fn (string $component): array => [
            BloodComponent::tryFrom($component)?->getLabel() ?? $component => (int) ($open[$component] ?? 0) - (int) ($plan['freed'][$component] ?? 0),
        ])->all();
    }

    /** The batch the units go to, or a new one: a choice of boxes, with a black outline. */
    private function moveToStep(): Step
    {
        return Step::make('Move to')
            ->description('Where the units go')
            ->afterValidation(fn () => $this->unitsFollowDestination())
            ->schema([
                $this->heading('Move to', 'Choose the batch the units go to, or start a new one'),

                // The choice stays in the browser: the two steps for a new batch are passed over by Next and Back when another is chosen.
                ViewField::make('destination')
                    ->label('Move to')
                    ->hiddenLabel()
                    ->view('filament.forms.batch-picker')
                    ->viewData(fn (): array => ['cards' => $this->destinationCards()])
                    ->default('new')
                    ->required()
                    ->in(fn (): array => array_values(array_filter(array_column($this->destinationCards(), 'id'), fn (string $id): bool => $id !== (string) $this->batchId)))
                    ->rule(fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                        if ((string) $value === (string) $this->batchId) {
                            $fail('The units are in this batch already: choose another, or a new one.');
                        }
                    }),
            ]);
    }

    /** A new batch only: what it is for. */
    private function kindStep(): Step
    {
        return Step::make('Batch for')
            ->key('batch-for')
            ->description('What the new batch is for')
            ->afterValidation(fn () => $this->unitsFollowDestination())
            ->schema([
                $this->heading('Batch for', 'What the new batch of units is for'),

                $this->batchKindField(clearsUnits: false),
            ]);
    }

    /** A new batch only: who receives the units, as the kind asks. */
    private function destinationStep(): Step
    {
        return Step::make('Destination')
            ->key('batch-target')
            ->description('Who receives the units')
            ->afterValidation(fn () => $this->unitsFollowDestination())
            ->schema([
                $this->heading('Destination', 'Who receives the units'),

                // The steps are passed over in the browser when another batch is chosen, so their fields count only for a new batch.
                ...$this->batchTargetGroups(clearsUnits: false, active: fn (Get $get): bool => $get('destination') === 'new'),
            ]);
    }

    private function reviewStep(): Step
    {
        return Step::make('Review')
            ->description('Check before you move them')
            ->schema([
                $this->heading('Review', 'The facilities concerned are told'),

                View::make('filament.forms.batch-review')->viewData(fn (): array => $this->reviewData()),
            ]);
    }

    /**
     * The choices of the destination, as boxes: New Batch, which says nothing more; then this facility's open batches, this
     * batch among them marked as the current one, each by its number, its target, its stage and how many units it has. A paper
     * request's batch is made with its request and cannot be moved into, so it is shown only when it is this one.
     *
     * @return list<array<string, mixed>>
     */
    private function destinationCards(): array
    {
        $cards = [['id' => 'new', 'new' => true, 'label' => 'New Batch']];

        if ($this->batchId === null) {
            return $cards;
        }

        $batches = BloodBatch::query()
            ->from(BatchResource::verifiedId())
            ->open()
            ->with(['destination', 'request', 'units'])
            ->latest('created_at')
            ->get()
            ->reject(fn (BloodBatch $batch): bool => $this->isPaper($batch) && (string) $batch->getKey() !== $this->batchId)
            // This batch first among them, the others as they were made.
            ->sortBy(fn (BloodBatch $batch): int => (string) $batch->getKey() === $this->batchId ? 0 : 1)
            ->values();

        foreach ($batches as $batch) {
            $cards[] = [
                'id' => (string) $batch->getKey(),
                'label' => 'Batch '.$batch->reference(),
                'url' => OutboundBatchResource::getUrl('view', ['record' => $batch]),
                // The batch the units are in is shown, covered by a badge, and cannot be chosen.
                'current' => (string) $batch->getKey() === $this->batchId,
                // The facility it is for, by its display name, and for a request the request: its number, blood type and page.
                'facility' => $batch->destination?->display_name ?? 'A facility',
                'request' => $batch->target_kind === BloodBatchTarget::Request && $batch->request !== null ? [
                    'short' => $batch->request->reference(),
                    'url' => BloodRequestResource::getUrl('view', ['record' => $batch->request]),
                    'type' => BloodRequestDisplay::bloodType($batch->request),
                ] : null,
                'stage' => $batch->stateLabel(forSender: true),
                'count' => $batch->units->count(),
            ];
        }

        return $cards;
    }

    /**
     * What the Review step shows: where the units go, the units that move and the ones that stay.
     *
     * @return array<string, mixed>
     */
    private function reviewData(): array
    {
        $batch = $this->batch();
        $data = $this->data ?? [];
        $moving = $this->moving();
        $destination = (string) ($data['destination'] ?? 'new');
        $to = $destination === 'new' ? null : BloodBatch::query()->from(BatchResource::verifiedId())->with(['request', 'destination'])->find($destination);
        $label = $to === null ? 'A new batch' : 'Batch '.$to->reference();

        $review = [
            'title' => 'Batch: '.$this->batchId,
            'managing' => true,
            'removingLabel' => 'Moving',
            'stayingLabel' => 'Staying in this batch',
            'units' => $this->cards(array_values(array_diff($this->saved, $moving))),
            'adding' => [],
            'removing' => $this->cards($moving),
            'sectionLabel' => $label,
            'request' => null,
            'paper' => null,
            'facility' => null,
        ];

        // An existing batch is what it is for; a new one, what the staff member chose.
        $kind = $to === null
            ? (string) ($data['kind'] ?? 'facility')
            : ($to->target_kind === BloodBatchTarget::Facility ? 'facility' : 'request');

        if ($kind === 'request') {
            $request = $to === null ? $this->requestFor($data['request_id'] ?? null) : $to->request;

            $review['request'] = $request === null ? null : [
                ...app(OpenRequestFinder::class)->cardFor($request, OpenRequestFinder::NETWORK),
                'url' => BloodRequestResource::getUrl('view', ['record' => $request]),
            ];
            $review['sectionLabel'] = $label.' · Request';
        } elseif ($kind === 'paper') {
            $facility = filled($data['paper_facility_id'] ?? null) ? BloodServiceFacility::query()->find((int) $data['paper_facility_id']) : null;

            $review['paper'] = [
                'facility' => $facility?->full_name ?? 'The facility you chose',
                'physician' => filled($data['physician'] ?? null) ? trim((string) $data['physician']) : 'Not given',
                'patient' => filled($data['patient_name'] ?? null) ? trim((string) $data['patient_name']) : 'Not given',
                'group' => filled($data['paper_blood_group'] ?? null) ? (string) $data['paper_blood_group'] : 'Not given',
            ];
            $review['sectionLabel'] = $label.' · Paper request';
        } else {
            $facility = $to === null
                ? (filled($data['destination_bsf_id'] ?? null) ? BloodServiceFacility::query()->find((int) $data['destination_bsf_id']) : null)
                : $to->destination;

            $review['facility'] = $facility?->full_name ?? 'The facility you chose';
            $review['sectionLabel'] = $label.' · Facility';
        }

        // The review reads a batch that exists, so a missing one (changed meanwhile) reads as it is.
        if ($batch === null) {
            $review['units'] = [];
        }

        return $review;
    }

    /**
     * The units chosen to move: the batch's own, in the order chosen.
     *
     * @return list<string>
     */
    private function moving(): array
    {
        $chosen = array_values(array_map('strval', (array) ($this->data['units'] ?? [])));

        return array_values(array_intersect($chosen, $this->saved));
    }

    /** Moves the units in one step, and says what happened. */
    public function submit(): void
    {
        $data = $this->form->getState();
        $batch = $this->batch();

        if ($batch === null) {
            return;
        }

        $destination = (string) ($data['destination'] ?? 'new');
        $to = $destination === 'new' ? null : BloodBatch::query()->from(BatchResource::verifiedId())->with('request')->find($destination);

        if ($destination !== 'new' && $to === null) {
            Notification::make()->danger()->title('Nothing was moved')->body('That batch is no longer there.')->persistent()->send();

            return;
        }

        try {
            $result = app(MoveBatchUnitsAction::class)->handle($batch, $this->moving(), $to, $to === null ? $this->newTarget($data) : null, $this->staff(), $this->version);
        } catch (ValidationException|AuthorizationException $exception) {
            Notification::make()->danger()
                ->title('Nothing was moved')
                ->body($exception instanceof ValidationException ? collect($exception->errors())->flatten()->implode("\n") : $exception->getMessage())
                ->persistent()
                ->send();

            return;
        }

        Notification::make()->success()
            ->title(sprintf('%d %s moved to batch %s', $result['moved']->count(), $result['moved']->count() === 1 ? 'unit' : 'units', $result['to']->reference()))
            ->send();

        $this->redirect(OutboundBatchResource::getUrl('view', ['record' => $batch]));
    }

    /**
     * What a new batch is for, as the action takes it.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function newTarget(array $data): array
    {
        return match ($data['kind'] ?? 'facility') {
            'request' => ['kind' => 'request', 'request' => $this->requestFor($data['request_id'] ?? null)],
            'paper' => ['kind' => 'paper', 'paper_facility_id' => (int) ($data['paper_facility_id'] ?? 0), 'patient' => collect($data)->only(self::PAPER_FIELDS)->all()],
            default => ['kind' => 'facility', 'destination_bsf_id' => (int) ($data['destination_bsf_id'] ?? 0)],
        };
    }

    private function batch(): ?BloodBatch
    {
        return $this->batchId === null ? null : BloodBatch::query()->from(BatchResource::verifiedId())->with(['request', 'destination'])->find($this->batchId);
    }

    private function isPaper(BloodBatch $batch): bool
    {
        return $batch->target_kind === BloodBatchTarget::Request && $batch->request?->from_unverified_bsf_id !== null;
    }

    /** The request this facility may see, or null: its own, or another facility's published one. */
    protected function requestFor(mixed $id): ?BloodRequest
    {
        return filled($id) ? BloodRequestResource::getEloquentQuery()->with('fromBsfVerified')->find($id) : null;
    }

    protected function isOwn(BloodRequest $request): bool
    {
        return (int) $request->from_verified_bsf_id === (int) $this->staff()->bsf_verified_id;
    }

    /** Only other facilities' published requests: this facility's own takes its units on its own page. */
    protected function requestGroups(): array
    {
        return [OpenRequestFinder::NETWORK];
    }

    /** Every open request is listed: the units are not for a donor, whose blood type would narrow it. */
    protected function requestNarrowing(): array
    {
        return [null, null, null];
    }

    /**
     * Requests of the list that cannot take units now, each with the reason, greyed out in the picker (B92).
     *
     * @param  list<string>  $requestIds
     * @return array<string, string>
     */
    protected function blockedRequests(array $requestIds): array
    {
        $blocked = [];

        foreach ($requestIds as $id) {
            $request = $this->requestFor($id);
            $reason = $request === null ? null : app(BatchRequestRules::class)->requestRefusal($request, $this->staff());

            if ($reason !== null) {
                $blocked[$id] = $reason;
            }
        }

        return $blocked;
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
        return $this->unitsOf($serials)
            ->map(fn (BloodUnit $unit): array => [...UnitCard::of($unit), 'url' => BloodUnitResource::getUrl('view', ['record' => $unit])])
            ->all();
    }

    protected function staff(): BsfStaffAccount
    {
        return Filament::auth()->user()->bsfStaffAccount;
    }

    protected function rules(): BatchUnitRules
    {
        return app(BatchUnitRules::class);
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
