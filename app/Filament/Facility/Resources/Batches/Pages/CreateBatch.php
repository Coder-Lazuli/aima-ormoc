<?php

namespace App\Filament\Facility\Resources\Batches\Pages;

use App\Actions\AddUnitsToBatchAction;
use App\Actions\LinkUnitsToRequestAction;
use App\Actions\ReservePaperRequestBatchAction;
use App\Enums\BloodComponent;
use App\Filament\Concerns\BuildsBatchTarget;
use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Concerns\KeepsFormDraft;
use App\Filament\Concerns\PicksOpenRequests;
use App\Filament\Facility\Resources\Batches\BatchResource;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\BloodRequests\Pages\ManageRequestUnits;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\DonationAttempts\DonationStageForms;
use App\Filament\Facility\Resources\OutboundBatches\OutboundBatchResource;
use App\Models\BloodRequest;
use App\Models\BloodServiceFacility;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Services\BloodRequests\OpenRequestFinder;
use App\Services\BloodUnits\BatchPaperRequestRules;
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
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.10, R5.2 (drafted, B149): the wizard that creates a batch of units to send. Its steps: what the batch is for (another
 * facility's stock, another facility's published request, or an unverified facility's paper request), the destination that
 * card needs, then the units: chosen from the list or scanned one after another, and Review. Each scan is checked at once
 * with the rules the submit uses (BatchUnitRules, BatchRequestRules, BatchPaperRequestRules); nothing is saved until Submit,
 * which checks every unit again. For a paper request the submit is all or nothing; otherwise the passing units go in and
 * the rest are named. Every submit makes a new batch.
 *
 * This facility's own request is not here: its units go straight onto its open slots, with no batch and no courier
 * (ManageRequestUnits).
 *
 * Opened from a network request's page (`?request=`), it starts on that request, on the Units step, the earlier steps being
 * answered. A batch that exists is changed with Manage units (ManageBatchUnits), on its own page.
 *
 * R8.4 (drafted, B183): each Next keeps the choices and the units added so far (KeepsFormDraft); opened again, the form is filled
 * in from them, minus what can no longer be used. The physician and patient of a paper request are typed names, so not kept.
 *
 * @property-read Schema $form
 */
class CreateBatch extends Page
{
    use BuildsBatchTarget;
    use HasGroupedBreadcrumbs;
    use KeepsFormDraft;
    use PicksOpenRequests;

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

    protected static ?string $title = 'Create new batch';

    private const PAPER_FIELDS = ['physician', 'patient_name', 'paper_blood_group'];

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** Opened from a batch's or a request's page, so the wizard starts on the Units step; kept for the page's later renders. */
    public bool $startOnUnits = false;

    public function mount(): void
    {
        abort_unless(BatchResource::canViewAny(), 403);

        // Opened from a network request's page (`?request=`), it starts on that request.
        $requestId = request()->query('request');

        if (is_string($requestId) && $requestId !== '') {
            $this->mountForRequest($requestId);

            return;
        }

        $this->restoreDraft([
            'kind' => 'facility',
            'paper_blood_group' => array_key_first(DonationStageForms::BLOOD_GROUPS),
            'units' => [],
        ]);
    }

    protected function draftForm(): string
    {
        return 'create-batch';
    }

    /** @return list<string> */
    protected function draftFields(): array
    {
        return ['kind', 'request_id', 'destination_bsf_id', 'paper_facility_id', 'paper_blood_group', 'units'];
    }

    /** A request that is gone, and the units that cannot be added now (each checked as a scan is), are left out of the draft. */
    protected function cleanDraft(): ?string
    {
        $told = [];

        if (($this->data['kind'] ?? null) === 'request' && $this->requestFor($this->data['request_id'] ?? null) === null) {
            $this->data['request_id'] = null;
            $told[] = 'The blood request in your draft is no longer open to you.';
        }

        $units = array_values(array_map('strval', (array) ($this->data['units'] ?? [])));
        $kept = [];

        foreach ($units as $serial) {
            if (($this->checkScan('serial', $serial, null, null, $kept)['ok'] ?? false) === true) {
                $kept[] = $serial;
            }
        }

        $this->data['units'] = $kept;

        if (count($kept) < count($units)) {
            $left = count($units) - count($kept);
            $told[] = sprintf('%d %s can no longer be added and %s left out.', $left, $left === 1 ? 'unit' : 'units', $left === 1 ? 'was' : 'were');
        }

        return $told === [] ? null : implode(' ', $told);
    }

    /**
     * Opened from a network request's page (`?request=`), or from the page of a batch that is for a request: it starts on that
     * request and the Units step. A request that cannot take units sends the staff member back to it, with the reason.
     */
    private function mountForRequest(string $requestId): void
    {
        $request = BloodRequestResource::getEloquentQuery()->find($requestId);

        abort_if($request === null, 404);

        // This facility's own request takes units straight onto its slots, with no batch: its own wizard.
        if ($this->isOwn($request)) {
            $this->redirect(ManageRequestUnits::getUrl(['request' => $request->getKey()]));

            return;
        }

        if (($reason = app(BatchRequestRules::class)->requestRefusal($request, $this->staff())) !== null) {
            Notification::make()->warning()->title('Units cannot be linked now')->body($reason)->send();

            $this->redirect(BloodRequestResource::getUrl('view', ['record' => $request]));

            return;
        }

        $this->startOnUnits = true;

        $this->form->fill([
            'kind' => 'request',
            'request_id' => (string) $request->getKey(),
            'paper_blood_group' => array_key_first(DonationStageForms::BLOOD_GROUPS),
            'units' => [],
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([
                    Wizard::make([$this->savingDraft($this->kindStep()), $this->savingDraft($this->destinationStep()), $this->savingDraft($this->unitsStep()), $this->reviewStep()])
                        ->startOnStep(fn (): int => $this->startOnUnits ? 3 : 1)
                        // Enter inside a field must not submit the whole form: it adds the scanned unit.
                        ->extraAlpineAttributes([
                            'x-on:keydown.enter' => 'if ($event.target.matches(\'input:not([type=checkbox]):not([type=radio])\')) { $event.preventDefault() }',
                        ])
                        ->nextAction(fn (Action $action): Action => $action->extraAttributes(['class' => 'wizard-next']))
                        ->submitAction(new HtmlString(Blade::render(<<<'BLADE'
                            <x-filament::button type="submit" size="sm">Create batch</x-filament::button>
                            BLADE))),
                ])
                    ->livewireSubmitHandler('submit'),
            ])
            ->statePath('data');
    }

    private function kindStep(): Step
    {
        return Step::make('Batch for')
            ->description('What the batch is for')
            ->schema([
                $this->heading('Create new batch', 'What the batch of units is for'),

                $this->batchKindField(),
            ]);
    }

    /** Who receives the units: the facility, or for a paper request the unverified facility, the physician and the patient. */
    private function destinationStep(): Step
    {
        return Step::make('Destination')
            ->description('Who receives the units')
            ->schema([
                $this->heading('Destination', 'Who receives the units'),

                ...$this->batchTargetGroups(),
            ]);
    }

    private function unitsStep(): Step
    {
        return Step::make('Units')
            ->description('Choose or scan the units')
            ->schema([
                $this->heading('Units', 'Choose each unit from the list, or scan it or type its number'),

                ViewField::make('units')
                    ->hiddenLabel()
                    ->view('filament.forms.unit-scanner')
                    ->viewData(fn (): array => [
                        'note' => $this->scanNote(),
                        'initial' => $this->cards(array_values((array) ($this->data['units'] ?? []))),
                        ...$this->unitPickerData(),
                    ])
                    ->default([])
                    ->required()
                    ->validationMessages(['required' => 'Add at least one unit.']),
            ]);
    }

    /**
     * What the list under the added units is made of, from what the earlier steps chose: for a blood request the units that
     * fit its open slots, for a paper request those of the blood type it asks for, for another facility's stock the stored
     * ones. The signature changes with the choice, which makes the browser start the step again.
     *
     * @return array{query: Builder<BloodUnit>, label: string, request: string|null, slots: array<string, int>|null, signature: string}
     */
    private function unitList(): array
    {
        $finder = app(ReservableUnitFinder::class);
        $facility = (int) $this->staff()->bsf_verified_id;
        $kind = $this->data['kind'] ?? 'facility';

        if ($kind === 'paper') {
            $group = (string) ($this->data['paper_blood_group'] ?? '');

            return ['query' => $finder->forGroup($facility, $group), 'label' => 'Compatible', 'request' => null, 'slots' => null, 'signature' => 'paper|'.$group];
        }

        if ($kind === 'request') {
            $request = $this->requestFor($this->data['request_id'] ?? null);
            $open = $request === null
                ? collect()
                : app(BatchRequestRules::class)->openSlots($request)->countBy(fn ($slot): string => (string) $slot->component);

            return [
                'query' => $finder->forRequest($facility, (string) $request?->blood_type, (string) $request?->rh_factor, $open->keys()->all()),
                'label' => 'Compatible',
                'request' => $request === null ? null : (string) $request->getKey(),
                'slots' => $open->mapWithKeys(fn (int $count, string $component): array => [BloodComponent::tryFrom($component)?->getLabel() ?? $component => $count])->all(),
                'signature' => 'request|'.$request?->getKey().'|'.$open->map(fn (int $count, string $component): string => $component.$count)->implode(','),
            ];
        }

        return ['query' => $finder->stock($facility), 'label' => 'Stored', 'request' => null, 'slots' => null, 'signature' => 'stock'];
    }

    /** @return array<string, mixed> */
    private function unitPickerData(): array
    {
        $list = $this->unitList();
        $page = $this->openUnits(0, '', array_values((array) ($this->data['units'] ?? [])));

        return [
            'compatible' => $page['cards'],
            'total' => $page['total'],
            'label' => $list['label'],
            'slots' => $list['slots'],
            'signature' => $list['signature'],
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
        $list = $this->unitList();

        $page = app(ReservableUnitFinder::class)->page($list['query'], $search, $offset, $added, $list['request']);

        // Each unit's serial number opens the unit's page (in a new tab, from the card).
        $page['cards'] = array_map(fn (array $card): array => [...$card, 'url' => BloodUnitResource::getUrl('view', ['record' => $card['serial']])], $page['cards']);

        return $page;
    }

    /** The line above the scan box: what the units chosen so far can be and what they do. */
    private function scanNote(): string|HtmlString
    {
        $kind = $this->data['kind'] ?? 'facility';

        if ($kind === 'paper') {
            return 'A paper request takes stored units of the blood type it asks for, as many as you have, of any component.';
        }

        if ($kind === 'request') {
            $request = $this->requestFor($this->data['request_id'] ?? null);

            // With a request chosen, what it still needs is shown by the unit selection, from the units added.
            return $request === null ? 'Choose the blood request first.' : '';
        }

        return 'Stored units and units still in screening can be set aside. A unit still in screening must be released or moved before the courier takes the batch.';
    }

    private function reviewStep(): Step
    {
        return Step::make('Review')
            ->description('Check before you reserve')
            ->schema([
                $this->heading('Review', 'Check before the units are set aside'),

                View::make('filament.forms.batch-review')->viewData(fn (): array => $this->reviewData()),

                Textarea::make('notes')
                    ->label('Notes')
                    ->rows(2)
                    ->maxLength(2000),
            ]);
    }

    /**
     * What the Review step shows, as entered: the batch (new, or the one the page was opened from), what it is for (the
     * request's clipboard, the paper request's, or the facility's name) and the units.
     *
     * @return array<string, mixed>
     */
    private function reviewData(): array
    {
        $data = $this->data ?? [];
        $kind = $data['kind'] ?? 'facility';
        $serials = array_values((array) ($data['units'] ?? []));
        $request = $kind === 'request' ? $this->requestFor($data['request_id'] ?? null) : null;

        $review = [
            'title' => 'New Batch',
            'units' => $this->cards($serials),
            'sectionLabel' => match ($kind) {
                'request' => 'Request',
                'paper' => 'Paper request',
                default => 'Facility',
            },
            'request' => $request === null ? null : [
                ...app(OpenRequestFinder::class)->cardFor($request, OpenRequestFinder::NETWORK),
                'url' => BloodRequestResource::getUrl('view', ['record' => $request]),
            ],
            'paper' => null,
            'facility' => null,
        ];

        if ($kind === 'paper') {
            $facility = filled($data['paper_facility_id'] ?? null) ? BloodServiceFacility::query()->find((int) $data['paper_facility_id']) : null;

            $review['paper'] = [
                'facility' => $facility?->full_name ?? 'The facility you chose',
                'physician' => filled($data['physician'] ?? null) ? trim((string) $data['physician']) : 'Not given',
                'patient' => filled($data['patient_name'] ?? null) ? trim((string) $data['patient_name']) : 'Not given',
                'group' => filled($data['paper_blood_group'] ?? null) ? (string) $data['paper_blood_group'] : 'Not given',
            ];
        } elseif ($kind !== 'request') {
            $review['facility'] = (filled($data['destination_bsf_id'] ?? null) ? BloodServiceFacility::query()->find((int) $data['destination_bsf_id']) : null)?->full_name ?? 'The facility you chose';
        }

        return $review;
    }

    /** The one scan's answer, for the box on the Units step: whether the unit may join, and what to show of it. */
    public function checkScan(string $mode, ?string $serial, ?string $din, ?string $product, array $scanned = []): array
    {
        $staff = $this->staff();
        $unit = $this->rules()->find((int) $staff->bsf_verified_id, $mode === 'serial' ? $serial : null, $mode === 'label' ? $din : null, $mode === 'label' ? $product : null);

        // A number that is a DIN names several units until its product code is given: the box asks for it (R8.1).
        if ($unit === null && $mode === 'serial' && $this->rules()->dinKnown((int) $staff->bsf_verified_id, (string) $serial)) {
            return ['ok' => false, 'needsProduct' => true, 'reason' => ''];
        }

        if ($unit === null || ! $this->rules()->mayActOn($unit, $staff)) {
            return ['ok' => false, 'reason' => 'No unit with that number is held by this facility.'];
        }

        if (in_array((string) $unit->getKey(), array_map('strval', $scanned), true)) {
            return ['ok' => false, 'reason' => 'Already scanned.'];
        }

        $reason = match ($this->data['kind'] ?? 'facility') {
            'paper' => app(BatchPaperRequestRules::class)->unitRefusal($unit, (string) ($this->data['paper_blood_group'] ?? '')),
            'request' => $this->requestScanRefusal($unit, $scanned),
            default => $this->rules()->unitRefusal($unit),
        };

        if ($reason !== null) {
            return ['ok' => false, 'reason' => $reason];
        }

        return ['ok' => true, 'unit' => $this->card($unit)];
    }

    /** Why a scanned unit cannot go to the chosen request, counting the slots the scans before it have taken; null when it can. */
    private function requestScanRefusal(BloodUnit $unit, array $scanned): ?string
    {
        $request = $this->requestFor($this->data['request_id'] ?? null);

        if ($request === null) {
            return 'Choose the blood request first.';
        }

        $taken = $this->unitsOf($scanned)
            ->countBy(fn (BloodUnit $other): string => (string) $other->component)
            ->all();

        return app(BatchRequestRules::class)->unitRefusal($unit, $request, $taken);
    }

    /**
     * Checks the scanned units again and sets them aside. For another facility's stock, or a request, the units that pass go in
     * and the others are said, one by one; when none passes, nothing is created. For a paper request it is all or nothing.
     */
    public function submit(): void
    {
        $data = $this->form->getState();

        if (($data['kind'] ?? 'facility') === 'paper') {
            $this->submitPaperRequest($data);

            return;
        }

        if (($data['kind'] ?? 'facility') === 'request') {
            $this->submitRequestUnits($data);

            return;
        }

        try {
            $result = app(AddUnitsToBatchAction::class)->handle(
                $this->staff(),
                (int) $data['destination_bsf_id'],
                array_values((array) ($data['units'] ?? [])),
                null,
                $data['notes'] ?? null,
            );
        } catch (ValidationException $exception) {
            $this->say($exception);

            return;
        } catch (AuthorizationException $exception) {
            Notification::make()->danger()->title('Nothing was reserved')->body($exception->getMessage())->persistent()->send();

            return;
        }

        $added = $result['added']->count();

        Notification::make()->success()
            ->title(sprintf('%d %s set aside in batch %s', $added, $added === 1 ? 'unit' : 'units', $result['batch']->reference()))
            ->send();

        if ($result['refused'] !== []) {
            Notification::make()->warning()
                ->title('Some units were not set aside')
                ->body(collect($result['refused'])->map(fn (string $reason, string $serial): string => ShortCode::of($serial).': '.$reason)->implode("\n"))
                ->persistent()
                ->send();
        }

        $this->forgetDraft();

        $this->redirect(OutboundBatchResource::getUrl('view', ['record' => $result['batch']]));
    }

    /**
     * R5.2: the paper request and its batch, in one submit. A refusal on any unit creates nothing, and each is said.
     *
     * @param  array<string, mixed>  $data
     */
    private function submitPaperRequest(array $data): void
    {
        try {
            $result = app(ReservePaperRequestBatchAction::class)->handle(
                $this->staff(),
                (int) ($data['paper_facility_id'] ?? 0),
                collect($data)->only(self::PAPER_FIELDS)->all(),
                array_values((array) ($data['units'] ?? [])),
                $data['notes'] ?? null,
            );
        } catch (ValidationException $exception) {
            $this->say($exception);

            return;
        } catch (AuthorizationException $exception) {
            Notification::make()->danger()->title('Nothing was reserved')->body($exception->getMessage())->persistent()->send();

            return;
        }

        $count = $result['units']->count();

        Notification::make()->success()
            ->title(sprintf('Paper request made: %d %s set aside in batch %s', $count, $count === 1 ? 'unit' : 'units', $result['batch']->reference()))
            ->send();

        $this->forgetDraft();

        $this->redirect(OutboundBatchResource::getUrl('view', ['record' => $result['batch']]));
    }

    /**
     * R4.2.10, R5.2: the scanned units, linked to the chosen request's open slots: straight on for this facility's own request,
     * in a batch for another facility's. The units that pass go in and the others are said; when none passes, nothing is made.
     *
     * @param  array<string, mixed>  $data
     */
    private function submitRequestUnits(array $data): void
    {
        $request = $this->requestFor($data['request_id'] ?? null);

        if ($request === null || $this->isOwn($request)) {
            Notification::make()->danger()->title('Nothing was linked')->body($request === null ? 'That blood request is not one your facility can act on.' : 'Your own request takes units straight onto its open slots: use Manage units on its page.')->persistent()->send();

            return;
        }

        try {
            $result = app(LinkUnitsToRequestAction::class)->handle(
                $this->staff(),
                $request,
                array_values((array) ($data['units'] ?? [])),
                null,
                $data['notes'] ?? null,
            );
        } catch (ValidationException|AuthorizationException $exception) {
            Notification::make()->danger()
                ->title('Nothing was linked')
                ->body($exception instanceof ValidationException ? collect($exception->errors())->flatten()->implode("\n") : $exception->getMessage())
                ->persistent()
                ->send();

            return;
        }

        $count = $result['linked']->count();
        $noun = $count === 1 ? 'unit' : 'units';

        Notification::make()->success()
            ->title($result['batch'] === null
                ? sprintf('%d %s linked to the request', $count, $noun)
                : sprintf('%d %s linked to the request in batch %s', $count, $noun, $result['batch']->reference()))
            ->send();

        if ($result['refused'] !== []) {
            Notification::make()->warning()
                ->title('Some units were not linked')
                ->body(collect($result['refused'])->map(fn (string $reason, string $serial): string => ShortCode::of($serial).': '.$reason)->implode("\n"))
                ->persistent()
                ->send();
        }

        $this->forgetDraft();

        $this->redirect($result['batch'] === null
            ? BloodRequestResource::getUrl('view', ['record' => $request])
            : OutboundBatchResource::getUrl('view', ['record' => $result['batch']]));
    }

    /** A refusal after the Review step, said in a notification: the field it belongs to sits on an earlier step. */
    private function say(ValidationException $exception): void
    {
        Notification::make()->danger()
            ->title('Nothing was reserved')
            ->body(collect($exception->errors())->flatten()->implode("\n"))
            ->persistent()
            ->send();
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
     * What the scan box shows of the units already in its list, by serial number.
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
            $this->discardDraftAction(),
            Action::make('back')
                ->label('Back to batches')
                ->link()
                ->icon(Heroicon::OutlinedArrowLeft)
                ->color('gray')
                ->url(fn (): string => OutboundBatchResource::getUrl('index')),
        ];
    }
}
