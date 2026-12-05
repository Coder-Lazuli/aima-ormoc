<?php

namespace App\Filament\Facility\Resources\BloodRequests\Pages;

use App\Actions\ReturnRequestUnitsAction;
use App\Enums\BloodComponent;
use App\Enums\BloodUnitStatus;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestDisplay;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitWhenFields;
use App\Models\BloodRequest;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Services\BloodUnits\BatchUnitRules;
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
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.6, R5.2 (drafted, B165): Return units, the units of this facility's own request that were issued, handed back unopened as a
 * group. One page: the unit selection (the units to return, empty at first, and the issued units under them), when they came back and
 * any notes. Return units asks first, in a window that opens in the browser; only confirming submits, and returns them all or none
 * (ReturnRequestUnitsAction), checking the request is as it was read.
 *
 * Each card says until when its unit can be returned: the end of its 30-minute window or its expiration, whichever is first. The one
 * time stated for the record has to fall inside every unit's, which the server checks, naming a unit that does not fit.
 *
 * Opened from the request's Units requested tab (`?request=`).
 *
 * @property-read Schema $form
 */
class ReturnRequestUnits extends Page
{
    protected static string $resource = BloodRequestResource::class;

    protected string $view = 'filament.donations.record';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'Return units';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** The request the page was opened for. */
    public ?string $requestId = null;

    /** The request's version when the page read it, so a change made by someone else in the meantime is not overwritten. */
    public int $version = 0;

    public function mount(): void
    {
        abort_unless(BloodRequestResource::canViewAny(), 403);

        $request = filled(request()->query('request')) ? BloodRequestResource::getEloquentQuery()->find((string) request()->query('request')) : null;

        abort_if($request === null, 404);

        // Units come back for the facility's own patient only, to its own request.
        abort_unless((int) $request->from_verified_bsf_id === (int) $this->staff()->bsf_verified_id && $request->from_unverified_bsf_id === null, 404);

        if ($this->issued($request)->isEmpty()) {
            Notification::make()->warning()->title('No unit to return')->body('No unit of this request that this facility holds is issued.')->send();

            $this->redirect(BloodRequestResource::getUrl('view', ['record' => $request]));

            return;
        }

        $this->requestId = (string) $request->getKey();
        $this->version = (int) $request->version;

        // A fill leaves the fields' own defaults out: no unit is chosen yet (they all start under Issued units), and the time starts on now.
        $this->form->fill(['units' => [], 'when' => 'now']);
    }

    /** @return array<int|string, string> */
    public function getBreadcrumbs(): array
    {
        $request = $this->request();

        return $request === null ? [] : BloodRequestResource::wizardBreadcrumbs($request, 'Return units');
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([
                    $this->heading('Units', 'The units of this request that were issued. Add one from the issued units or by scanning, and take one off with its X.'),

                    ViewField::make('units')
                        ->hiddenLabel()
                        ->view('filament.forms.unit-scanner')
                        ->viewData(fn (): array => [
                            'title' => 'Return units',
                            'label' => 'Issued units',
                            'initial' => $this->cards($this->selected()),
                            'compatible' => $this->cards($this->issued()->reject(fn (BloodUnit $unit): bool => $this->selected()->contains(fn (BloodUnit $chosen): bool => $chosen->is($unit)))),
                            'total' => $this->issued()->count() - $this->selected()->count(),
                            'search' => false,
                            'alwaysList' => true,
                            'emptyText' => 'No unit is set to be returned.',
                            'listEmptyText' => 'Every issued unit is set to be returned.',
                            'announcesCount' => true,
                            'signature' => 'return-units|'.$this->requestId,
                        ])
                        ->default([])
                        ->required()
                        ->validationMessages(['required' => 'Choose at least one unit to return.']),

                    $this->heading('When and notes', 'When the units came back, and anything to say about it'),

                    ...BloodUnitWhenFields::make($this->issued()),

                    Textarea::make('notes')
                        ->label('Notes')
                        ->rows(2)
                        ->maxLength(2000),

                    // Return units asks first, in the browser; only confirming goes to the server.
                    View::make('filament.forms.return-units-confirm')->viewData(fn (): array => $this->confirmData()),
                ])
                    ->livewireSubmitHandler('submit'),
            ])
            ->statePath('data');
    }

    /**
     * What the confirmation says, for the browser: each unit's line and the request.
     *
     * @return array{labels: array<string, string>, request: string}
     */
    private function confirmData(): array
    {
        $request = $this->request();

        return [
            'labels' => $this->issued()->mapWithKeys(fn (BloodUnit $unit): array => [(string) $unit->getKey() => $this->unitLine($unit)])->all(),
            'request' => $request === null ? '' : BloodRequestDisplay::patientName($request).', '.BloodRequestDisplay::bloodType($request).', request '.ShortCode::of((string) $request->getKey()),
        ];
    }

    /**
     * What the box shows of these units: its card, the unit's page, and until when it can be returned. An issued unit is always this
     * facility's, so nothing of another facility's is shown.
     *
     * @param  iterable<BloodUnit>  $units
     * @return list<array<string, mixed>>
     */
    private function cards(iterable $units): array
    {
        return collect($units)->map(fn (BloodUnit $unit): array => [
            ...UnitCard::of($unit),
            // The card calls any unit that is not stored "still in screening"; an issued unit is out of storage, not waiting on a result.
            'waiting' => false,
            'url' => BloodUnitResource::getUrl('view', ['record' => $unit]),
            'note' => $this->returnableLine($unit),
            'noteTone' => 'warning',
            'blocked' => null,
        ])->values()->all();
    }

    /**
     * The one scan's answer, for the box: whether the unit is one of this request's that was issued, and what to show of it. A number
     * that is a DIN asks for its product code first.
     *
     * @param  array<int, mixed>  $scanned
     * @return array<string, mixed>
     */
    public function checkScan(string $mode, ?string $serial, ?string $din, ?string $product, array $scanned = []): array
    {
        $staff = $this->staff();
        $rules = app(BatchUnitRules::class);
        $unit = $rules->find((int) $staff->bsf_verified_id, $mode === 'serial' ? $serial : null, $mode === 'label' ? $din : null, $mode === 'label' ? $product : null);

        // A number that is a DIN names several units until its product code is given (R8.1).
        if ($unit === null && $mode === 'serial' && $rules->dinKnown((int) $staff->bsf_verified_id, (string) $serial)) {
            return ['ok' => false, 'needsProduct' => true, 'reason' => ''];
        }

        if ($unit === null || ! $this->issued()->contains(fn (BloodUnit $issued): bool => $issued->is($unit))) {
            return ['ok' => false, 'reason' => 'Not an issued unit of this request.'];
        }

        if (in_array((string) $unit->getKey(), array_map('strval', $scanned), true)) {
            return ['ok' => false, 'reason' => 'Already scanned.'];
        }

        return ['ok' => true, 'unit' => $this->cards([$unit])[0]];
    }

    /**
     * The box's list of more units, which has no more to give: the issued units are all on the page and it has no search.
     *
     * @param  list<string>  $added
     * @return array{cards: list<array<string, mixed>>, total: int}
     */
    public function openUnits(int $offset = 0, string $search = '', array $added = []): array
    {
        return ['cards' => [], 'total' => 0];
    }

    /** The units ticked, in the order the list gives. */
    private function selected(): Collection
    {
        $ticked = array_map('strval', (array) ($this->data['units'] ?? []));

        return $this->issued()->filter(fn (BloodUnit $unit): bool => in_array((string) $unit->getKey(), $ticked, true))->values();
    }

    /** A unit's line: its short code, blood type, component, and whether it is still within its window. */
    private function unitLine(BloodUnit $unit): string
    {
        $component = BloodComponent::tryFrom((string) $unit->component)?->getLabel() ?? (string) $unit->component;

        return 'Unit '.ShortCode::of((string) $unit->getKey()).' · '.$unit->type.($unit->rh_factor === 'POSITIVE' ? '+' : '-').' · '.$component
            .($unit->status === BloodUnitStatus::IssuedUnreturned ? ' · return window lapsed' : '');
    }

    /** The amber line of a card: the last moment a return can be stated for the unit, in the same words whatever has lapsed. */
    private function returnableLine(BloodUnit $unit): ?string
    {
        $until = $this->returns()->returnableUntil($unit);

        return $until === null ? null : 'Returnable until '.($until->isToday() ? $until->format('g:i A') : $until->format('M j, g:i A'));
    }

    /** Applies the return to every unit ticked, or to none, and says what happened. */
    public function submit(): void
    {
        $data = $this->form->getState();
        $request = $this->request();

        if ($request === null) {
            return;
        }

        try {
            $returned = $this->returns()->handle(
                $request,
                $this->staff(),
                array_map('strval', (array) ($data['units'] ?? [])),
                $data['notes'] ?? null,
                BloodUnitWhenFields::stated($data),
                $this->version,
            );
        } catch (ValidationException|AuthorizationException $exception) {
            Notification::make()->danger()
                ->title('Nothing was returned')
                ->body($exception instanceof ValidationException ? collect($exception->errors())->flatten()->implode("\n") : $exception->getMessage())
                ->persistent()
                ->send();

            return;
        }

        $discarded = $returned->filter(fn (BloodUnit $unit): bool => $unit->status === BloodUnitStatus::ToDiscard);

        $note = Notification::make()->success()
            ->title(sprintf('%d %s returned', $returned->count(), $returned->count() === 1 ? 'unit' : 'units'));

        // R4.2.6: a unit that came back before it expired and is recorded after goes straight on to To discard.
        if ($discarded->isNotEmpty()) {
            $note->body('Expired by now, so held for discard: '.$discarded->map(fn (BloodUnit $unit): string => 'unit '.ShortCode::of((string) $unit->getKey()))->implode(', ').'.');
        }

        $note->send();

        $this->redirect(BloodRequestResource::getUrl('view', ['record' => $request]));
    }

    private function request(): ?BloodRequest
    {
        return $this->requestId === null ? null : BloodRequestResource::getEloquentQuery()->find($this->requestId);
    }

    /** @return Collection<int, BloodUnit> */
    private function issued(?BloodRequest $request = null): Collection
    {
        $request ??= $this->request();

        return $request === null ? collect() : $this->returns()->issued($request, $this->staff());
    }

    private function returns(): ReturnRequestUnitsAction
    {
        return app(ReturnRequestUnitsAction::class);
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
                ->icon(Heroicon::OutlinedArrowLeft)
                ->color('gray')
                ->url(fn (): string => $this->requestId === null ? BloodRequestResource::getUrl() : BloodRequestResource::getUrl('view', ['record' => $this->requestId])),
        ];
    }
}
