<?php

namespace App\Filament\Facility\Resources\BloodRequests\Pages;

use App\Actions\DeclineRequestUnitAction;
use App\Actions\ReleaseLinkedUnitAction;
use App\Actions\UpdateRequestUnitsAction;
use App\Enums\BloodComponent;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\InboundBatches\InboundBatchResource;
use App\Filament\Facility\Resources\IncomingUnits\IncomingUnitResource;
use App\Models\BloodRequest;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Services\BloodRequests\OpenRequestFinder;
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
 * R4.2.10, R5.2 (drafted, B149): Manage units, the one way to change the units on this facility's own request. It opens on the
 * units step with every unit the request has chosen, and takes the facility's own units straight onto (or off) the request's
 * slots, on site: no batch and no courier. Take a unit off with its X, add more from the list or by scanning, and Reset goes
 * back to the units the request has. Review says what will change and asks one reason for the units taken off; Submit applies
 * both at once (UpdateRequestUnitsAction), checking the request is as it was read.
 *
 * Unlike a batch, the request's units are not all this facility's own: those another facility sent in its batch are shown with
 * who holds them and in which batch, as the facts the incoming page allows. An administrator can take one off too, which declines
 * it (the holder is told) while its slot awaits screening or is ready for pickup; past that it is locked, and is received or turned
 * down on Inbound batches. So is a unit of its own whose slot has moved past the steps a release is allowed in.
 *
 * Opened from the request's page (`?request=`). Another facility's request takes its units in a batch (Create batch).
 *
 * @property-read Schema $form
 */
class ManageRequestUnits extends Page
{
    protected static string $resource = BloodRequestResource::class;

    protected string $view = 'filament.donations.record';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'Manage units';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** The request the page was opened for. */
    public ?string $requestId = null;

    /** The units the request has now, by serial number: what Reset goes back to and what the changes are measured from. */
    public array $saved = [];

    /** The request's version when the page read it, so a change made by someone else in the meantime is not overwritten. */
    public int $version = 0;

    public function mount(): void
    {
        abort_unless(BloodRequestResource::canViewAny(), 403);

        $request = filled(request()->query('request')) ? BloodRequestResource::getEloquentQuery()->find((string) request()->query('request')) : null;

        abort_if($request === null, 404);

        // Another facility's request takes its units in a batch, which is made in Create batch.
        abort_unless($this->isOwn($request), 404);

        // A full request is managed too (to take units off): only a request that is done or cancelled is not.
        if (! $request->status->isOngoing()) {
            Notification::make()->warning()->title('Units cannot be changed now')->body('This blood request is no longer open.')->send();

            $this->redirect(BloodRequestResource::getUrl('view', ['record' => $request]));

            return;
        }

        $this->requestId = (string) $request->getKey();
        $this->version = (int) $request->version;
        $this->saved = $this->linkedUnits($request)->map(fn (BloodUnit $unit): string => (string) $unit->getKey())->values()->all();

        $this->form->fill(['units' => $this->saved]);
    }

    /** @return array<int|string, string> */
    public function getBreadcrumbs(): array
    {
        $request = $this->request();

        return $request === null ? [] : BloodRequestResource::wizardBreadcrumbs($request, 'Manage units');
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
            ->description('Take units off, or add more')
            ->schema([
                $this->heading('Units', 'The units on this request are chosen. Take one off with its X, or add more from the list or by scanning.'),

                ViewField::make('units')
                    ->hiddenLabel()
                    ->view('filament.forms.unit-scanner')
                    ->viewData(fn (): array => [
                        'initial' => $this->cards(array_values((array) ($this->data['units'] ?? []))),
                        'saved' => $this->cards($this->saved),
                        'managing' => true,
                        'title' => 'On the request',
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
                $this->heading('Review', 'Check what changes on the request'),

                View::make('filament.forms.batch-review')->viewData(fn (): array => $this->reviewData()),

                Textarea::make('reason')
                    ->label('Why units are taken off or declined')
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

    /**
     * The request's open slots by component: how many more units of each it takes.
     *
     * @return Collection<string, int>
     */
    private function openSlots(): Collection
    {
        $request = $this->request();

        return $request === null
            ? collect()
            : app(BatchRequestRules::class)->openSlots($request)->countBy(fn ($slot): string => (string) $slot->component);
    }

    /**
     * How many units of each component this facility can have on the request: the slots still open, and the ones its own units
     * that can be taken off already hold. Another facility's units and those past release hold theirs for good.
     *
     * @return Collection<string, int>
     */
    private function capacity(): Collection
    {
        $request = $this->request();
        $open = $this->openSlots();
        $held = $request === null
            ? collect()
            : $this->linkedUnits($request)->filter(fn (BloodUnit $unit): bool => $this->lockedReason($unit) === null)->countBy(fn (BloodUnit $unit): string => (string) $unit->component);

        return $open->keys()->merge($held->keys())->unique()->mapWithKeys(
            fn (string $component): array => [$component => (int) ($open[$component] ?? 0) + (int) ($held[$component] ?? 0)],
        );
    }

    /** @return array<string, mixed> */
    private function unitPickerData(): array
    {
        $capacity = $this->capacity();
        $page = $this->openUnits(0, '', array_values((array) ($this->data['units'] ?? [])));

        return [
            'compatible' => $page['cards'],
            'total' => $page['total'],
            'label' => 'Compatible',
            'slots' => $capacity->mapWithKeys(fn (int $count, string $component): array => [BloodComponent::tryFrom($component)?->getLabel() ?? $component => $count])->all(),
            // A new set of slots (the page was reopened after units changed) starts the step again.
            'signature' => 'manage-own|'.$this->requestId.'|'.$capacity->map(fn (int $count, string $component): string => $component.$count)->implode(','),
        ];
    }

    /**
     * One page of the units that fit the request's slots, for the browser's "View more" and search, leaving out the ones it has
     * added. It only reads, and only this facility's own units.
     *
     * @param  list<string>  $added  serial numbers already added
     * @return array{cards: list<array<string, mixed>>, total: int}
     */
    public function openUnits(int $offset = 0, string $search = '', array $added = []): array
    {
        $request = $this->request();

        if ($request === null) {
            return ['cards' => [], 'total' => 0];
        }

        $finder = app(ReservableUnitFinder::class);
        $query = $finder->forRequest((int) $this->staff()->bsf_verified_id, (string) $request->blood_type, (string) $request->rh_factor, $this->capacity()->keys()->all());
        $page = $finder->page($query, $search, $offset, $added, (string) $request->getKey());

        // Each unit's serial number opens the unit's page (in a new tab, from the card).
        $page['cards'] = array_map(fn (array $card): array => [...$card, 'url' => BloodUnitResource::getUrl('view', ['record' => $card['serial']])], $page['cards']);

        return $page;
    }

    /** The one scan's answer, for the box: whether the unit may go on the request, and what to show of it. */
    public function checkScan(string $mode, ?string $serial, ?string $din, ?string $product, array $scanned = []): array
    {
        $staff = $this->staff();
        $request = $this->request();
        $rules = app(BatchUnitRules::class);
        $unit = $rules->find((int) $staff->bsf_verified_id, $mode === 'serial' ? $serial : null, $mode === 'label' ? $din : null, $mode === 'label' ? $product : null);

        // A number that is a DIN names several units until its product code is given: the box asks for it (R8.1).
        if ($unit === null && $mode === 'serial' && $rules->dinKnown((int) $staff->bsf_verified_id, (string) $serial)) {
            return ['ok' => false, 'needsProduct' => true, 'reason' => ''];
        }

        if ($request === null || $unit === null || ! $rules->mayActOn($unit, $staff)) {
            return ['ok' => false, 'reason' => 'No unit with that number is held by this facility.'];
        }

        if (in_array((string) $unit->getKey(), array_map('strval', $scanned), true)) {
            return ['ok' => false, 'reason' => 'Already scanned.'];
        }

        // A unit the request has, taken off on this page and scanned again, is simply put back.
        if (in_array((string) $unit->getKey(), $this->saved, true)) {
            return ['ok' => true, 'unit' => $this->card($unit)];
        }

        // The slots count what the page has changed so far: units added take open ones, units taken off free theirs.
        $scanned = array_map('strval', $scanned);
        $taken = $this->unitsOf(array_values(array_diff($scanned, $this->saved)))->countBy(fn (BloodUnit $other): string => (string) $other->component)->all();

        foreach ($this->linkedUnits($request)->filter(fn (BloodUnit $other): bool => $this->lockedReason($other) === null && ! in_array((string) $other->getKey(), $scanned, true)) as $freed) {
            $taken[(string) $freed->component] = ($taken[(string) $freed->component] ?? 0) - 1;
        }

        $reason = app(BatchRequestRules::class)->unitRefusal($unit, $request, $taken);

        return $reason !== null ? ['ok' => false, 'reason' => $reason] : ['ok' => true, 'unit' => $this->card($unit)];
    }

    /**
     * What the Review step shows: the request, the units it will have, and what changes.
     *
     * @return array<string, mixed>
     */
    private function reviewData(): array
    {
        $request = $this->request();
        $diff = $this->diff();
        $desired = array_values(array_map('strval', (array) ($this->data['units'] ?? [])));

        return [
            'title' => 'Straight onto the request',
            'managing' => true,
            'units' => $this->cards(array_values(array_diff($desired, $diff['add']))),
            'adding' => $this->cards($diff['add']),
            'removing' => $this->cards($this->ownOf($diff['remove'])),
            'declining' => $this->cards(array_values(array_diff($diff['remove'], $this->ownOf($diff['remove'])))),
            'sectionLabel' => 'Request',
            'request' => $request === null ? null : [
                ...app(OpenRequestFinder::class)->cardFor($request, OpenRequestFinder::OURS),
                'url' => BloodRequestResource::getUrl('view', ['record' => $request]),
            ],
            'paper' => null,
            'facility' => null,
        ];
    }

    /**
     * The units among these serial numbers that this facility holds itself.
     *
     * @param  list<string>  $serials
     * @return list<string>
     */
    private function ownOf(array $serials): array
    {
        return $this->unitsOf($serials)->reject(fn (BloodUnit $unit): bool => $this->isOtherFacilitys($unit))->map(fn (BloodUnit $unit): string => (string) $unit->getKey())->values()->all();
    }

    /**
     * What changes, from the units the request has to the units chosen. A unit that is locked is never in the changes: it
     * stays whatever the page sends.
     *
     * @return array{add: list<string>, remove: list<string>}
     */
    private function diff(): array
    {
        $desired = array_values(array_map('strval', (array) ($this->data['units'] ?? [])));
        $locked = $this->lockedSerials();

        return [
            'add' => array_values(array_diff($desired, $this->saved)),
            'remove' => array_values(array_diff($this->saved, $desired, $locked)),
        ];
    }

    /** Applies the changes in one step, and says what happened. */
    public function submit(): void
    {
        $data = $this->form->getState();
        $request = $this->request();
        $diff = $this->diff();

        if ($request === null) {
            return;
        }

        try {
            $result = app(UpdateRequestUnitsAction::class)->handle(
                $request,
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
            $result['released']->isEmpty() ? null : sprintf('%d %s taken off', $result['released']->count(), $result['released']->count() === 1 ? 'unit' : 'units'),
            $result['declined']->isEmpty() ? null : sprintf('%d %s declined', $result['declined']->count(), $result['declined']->count() === 1 ? 'unit' : 'units'),
        ]);

        Notification::make()->success()->title('Request '.$request->reference().': '.implode(', ', $parts))->send();

        if ($result['refused'] !== []) {
            Notification::make()->warning()
                ->title('Some units were not added')
                ->body(collect($result['refused'])->map(fn (string $reason, string $serial): string => ShortCode::of($serial).': '.$reason)->implode("\n"))
                ->persistent()
                ->send();
        }

        $this->redirect(BloodRequestResource::getUrl('view', ['record' => $request]));
    }

    private function request(): ?BloodRequest
    {
        return $this->requestId === null ? null : BloodRequestResource::getEloquentQuery()->with('fromBsfVerified')->find($this->requestId);
    }

    private function isOwn(BloodRequest $request): bool
    {
        return (int) $request->from_verified_bsf_id === (int) $this->staff()->bsf_verified_id;
    }

    /**
     * Every unit on the request's slots, this facility's own and any other facility's (which the request's page lists too).
     *
     * @return Collection<int, BloodUnit>
     */
    private function linkedUnits(BloodRequest $request): Collection
    {
        return BloodUnit::query()
            ->withoutGlobalScopes()
            ->with(['keptBy', 'batch', 'requestUnit'])
            ->whereIn('request_unit_id', $request->units()->pluck('id'))
            ->orderBy('serial_number')
            ->get();
    }

    /**
     * Why the unit cannot be taken off here, or null when it can. A unit of this facility's own is released while its slot is not
     * past the release steps. A unit another facility sent is declined, by an administrator, while its slot awaits screening or is
     * ready for pickup; past that it is received or turned down on Inbound batches.
     */
    private function lockedReason(BloodUnit $unit): ?string
    {
        if ($this->isOtherFacilitys($unit)) {
            return $unit->requestUnit === null ? 'This unit is not linked to a blood request.' : DeclineRequestUnitAction::whyNot($unit->requestUnit, $this->staff());
        }

        return ReleaseLinkedUnitAction::whyNot($unit);
    }

    private function isOtherFacilitys(BloodUnit $unit): bool
    {
        return (int) $unit->kept_by_verified_bsf !== (int) $this->staff()->bsf_verified_id;
    }

    /** @return list<string> */
    private function lockedSerials(): array
    {
        $request = $this->request();

        return $request === null
            ? []
            : $this->linkedUnits($request)->filter(fn (BloodUnit $unit): bool => $this->lockedReason($unit) !== null)->map(fn (BloodUnit $unit): string => (string) $unit->getKey())->values()->all();
    }

    /**
     * This facility's units with these serial numbers, and the request's other units among them, in the order given.
     *
     * @param  array<int, mixed>  $serials
     * @return Collection<int, BloodUnit>
     */
    private function unitsOf(array $serials): Collection
    {
        $serials = array_values(array_map('strval', $serials));
        $facility = (int) $this->staff()->bsf_verified_id;
        $request = $this->request();
        $onRequest = $request === null ? [] : $this->linkedUnits($request)->map(fn (BloodUnit $unit): string => (string) $unit->getKey())->all();

        return BloodUnit::query()
            ->withoutGlobalScopes()
            ->with(['keptBy', 'batch', 'requestUnit'])
            ->whereIn('serial_number', $serials)
            ->where(fn ($units) => $units->where('kept_by_verified_bsf', $facility)->orWhereIn('serial_number', $onRequest))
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

    /**
     * A unit's card. Another facility's unit shows only what the incoming page allows (no DIN, no outside serial number), with
     * who holds it and its batch; a locked unit of this facility's own says why it cannot be taken off.
     *
     * @return array<string, mixed>
     */
    private function card(BloodUnit $unit): array
    {
        $own = (int) $unit->kept_by_verified_bsf === (int) $this->staff()->bsf_verified_id;
        $locked = $this->lockedReason($unit);
        $bsfId = (int) $this->staff()->bsfVerified?->bsf_id;

        if ($own) {
            $card = [...UnitCard::of($unit), 'url' => BloodUnitResource::getUrl('view', ['record' => $unit])];
        } else {
            $card = [
                ...UnitCard::of($unit),
                'external' => '',
                'din' => '',
                'product' => '',
                'expires' => $unit->expiration?->format('M j, Y'),
                'url' => $unit->isOfferedTo($bsfId) ? IncomingUnitResource::getUrl('view', ['record' => $unit]) : null,
            ];
        }

        return [
            ...$card,
            'handling' => $own ? null : $unit->keptBy?->display_name,
            'batch' => $unit->batch === null ? null : $unit->batch->reference(),
            'batchUrl' => $unit->batch !== null && (int) $unit->batch->destination_bsf_id === $bsfId ? InboundBatchResource::getUrl('view', ['record' => $unit->batch]) : null,
            'locked' => $locked !== null,
            'lockedReason' => $locked,
            // Declined, not released, when taken off: it never goes back to this facility's own list.
            'other' => ! $own,
        ];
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
                ->label('Back to the request')
                ->link()
                ->color('gray')
                ->url(fn (): string => $this->requestId === null ? BloodRequestResource::getUrl() : BloodRequestResource::getUrl('view', ['record' => $this->requestId])),
        ];
    }
}
