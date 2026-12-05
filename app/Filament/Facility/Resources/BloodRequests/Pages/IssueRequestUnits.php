<?php

namespace App\Filament\Facility\Resources\BloodRequests\Pages;

use App\Actions\IssueRequestUnitsAction;
use App\Enums\BloodComponent;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestDisplay;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitWhenFields;
use App\Models\BloodRequest;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Services\BloodUnits\BatchUnitRules;
use App\Services\BloodUnits\BloodUnitExpiry;
use App\Services\BloodUnits\UnitCard;
use App\Support\ShortCode;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\ViewField;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Js;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.6, R4.2.5, R5.2 (drafted, B162): Issue units, the units of this facility's own request that are on site, issued as a group.
 * One page: the unit selection (the units to issue, empty at first, and the linked units under them), the emergency tick, shown as
 * soon as a unit with no passed crossmatch is among those to issue, and when it happened and any notes. Issue units asks first, in a
 * window that opens in the browser; only confirming submits, and issues them all or none (IssueRequestUnitsAction), checking the request
 * is as it was read.
 *
 * The emergency box is shown in the browser, from the units chosen and which of them have a compatible crossmatch on file; the
 * server asks again when it submits.
 *
 * Opened from the request's Units requested tab (`?request=`).
 *
 * @property-read Schema $form
 */
class IssueRequestUnits extends Page
{
    protected static string $resource = BloodRequestResource::class;

    protected string $view = 'filament.donations.record';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'Issue units';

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

        // Units leave for the facility's own patient only, from its own request.
        abort_unless((int) $request->from_verified_bsf_id === (int) $this->staff()->bsf_verified_id && $request->from_unverified_bsf_id === null, 404);

        $why = $this->issues()->whyNone($request, $this->staff());

        if ($why !== null) {
            Notification::make()->warning()->title('Units cannot be issued now')->body($why)->send();

            $this->redirect(BloodRequestResource::getUrl('view', ['record' => $request]));

            return;
        }

        $this->requestId = (string) $request->getKey();
        $this->version = (int) $request->version;

        // A fill leaves the fields' own defaults out: no unit is chosen yet (they all start under Linked units), and the time starts on now.
        $this->form->fill(['units' => [], 'when' => 'now']);
    }

    /** @return array<int|string, string> */
    public function getBreadcrumbs(): array
    {
        $request = $this->request();

        return $request === null ? [] : BloodRequestResource::wizardBreadcrumbs($request, 'Issue units');
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([
                    $this->heading('Units', 'The units of this request that are on site and ready to be issued. Add one from the linked units or by scanning, and take one off with its X.'),

                    ViewField::make('units')
                        ->hiddenLabel()
                        ->view('filament.forms.unit-scanner')
                        ->viewData(fn (): array => [
                            'title' => 'Issue units',
                            'label' => 'Linked units',
                            'initial' => $this->cards($this->selected()),
                            'compatible' => $this->cards($this->linked()->reject(fn (BloodUnit $unit): bool => $this->selected()->contains(fn (BloodUnit $chosen): bool => $chosen->is($unit)))),
                            'total' => $this->linked()->count() - $this->selected()->count(),
                            'search' => false,
                            'alwaysList' => true,
                            'emptyText' => 'No unit is set to be issued.',
                            'listEmptyText' => 'Every linked unit is set to be issued.',
                            'announcesCount' => true,
                            'signature' => 'issue-units|'.$this->requestId,
                        ])
                        ->default([])
                        ->required()
                        ->validationMessages(['required' => 'Choose at least one unit to issue.']),

                    // R4.2.5: crossmatching may be "optionally at the moment of issuance (skippable for emergencies)". R5.1 makes the
                    // request's emergency flag presentational only, so the staff member decides, and the skip is written into the ISSUED
                    // row of each unit that had no pass. It shows in the browser as soon as a unit with no compatible crossmatch is among
                    // the units to issue; the server asks again when it submits.
                    Text::make('A unit to be issued has no compatible crossmatch on file for this request.')
                        ->color('warning')
                        ->icon('heroicon-m-exclamation-triangle')
                        ->visibleJs($this->noCrossmatchJs()),
                    Checkbox::make('emergency_crossmatch_skip')
                        ->label('Emergency: issue the units without a compatible crossmatch')
                        ->helperText('Each of those units is recorded as issued without one.')
                        ->accepted(fn (): bool => $this->needsEmergencyTick())
                        ->visibleJs($this->noCrossmatchJs())
                        ->validationMessages(['accepted' => 'Tick this to issue units that have no compatible crossmatch, or take them off.']),

                    // R4.2.8: expiring later today is the facility's call, so it is said and not blocked.
                    Text::make('A unit to be issued expires today. Issue it only if your facility\'s policy allows.')
                        ->color('warning')
                        ->icon('heroicon-m-clock')
                        ->visibleJs($this->expiresTodayJs()),

                    $this->heading('When and notes', 'When the units left, and anything to say about it'),

                    ...BloodUnitWhenFields::make($this->eligible()),

                    Textarea::make('notes')
                        ->label('Notes')
                        ->rows(2)
                        ->maxLength(2000),

                    // Issue units asks first, in the browser; only confirming goes to the server.
                    View::make('filament.forms.issue-units-confirm')->viewData(fn (): array => $this->confirmData()),
                ])
                    ->livewireSubmitHandler('submit'),
            ])
            ->statePath('data');
    }

    /**
     * What the confirmation says, for the browser: each unit's line, whether it has a compatible crossmatch, and the request.
     *
     * @return array{labels: array<string, string>, crossmatched: array<string, bool>, request: string}
     */
    private function confirmData(): array
    {
        $request = $this->request();

        return [
            'labels' => $this->linked()->mapWithKeys(fn (BloodUnit $unit): array => [(string) $unit->getKey() => $this->unitLine($unit)])->all(),
            'crossmatched' => $this->crossmatchMap(),
            'request' => $request === null ? '' : BloodRequestDisplay::patientName($request).', '.BloodRequestDisplay::bloodType($request).', request '.ShortCode::of((string) $request->getKey()),
        ];
    }

    /** @return array<string, bool> serial number => whether a compatible crossmatch is on file for this request */
    private function crossmatchMap(): array
    {
        $request = $this->request();

        return $this->linked()->mapWithKeys(fn (BloodUnit $unit): array => [(string) $unit->getKey() => $request !== null && $this->issues()->crossmatched($unit, $request)])->all();
    }

    /** The browser's condition for the expiry note: a unit among those to issue expires today. */
    private function expiresTodayJs(): string
    {
        $today = $this->linked()->mapWithKeys(fn (BloodUnit $unit): array => [(string) $unit->getKey() => app(BloodUnitExpiry::class)->expiresToday($unit)])->all();

        return '($get(\'units\') ?? []).some((serial) => '.Js::from($today).'[serial])';
    }

    /** The browser's condition for the emergency tick: a unit among those to issue has no compatible crossmatch on file. */
    private function noCrossmatchJs(): string
    {
        return '($get(\'units\') ?? []).some((serial) => ! '.Js::from($this->crossmatchMap()).'[serial])';
    }

    /**
     * What the box shows of these units: its card, the unit's page when it is this facility's, the state of its crossmatch, and, for
     * a unit that cannot leave now, why. Another facility's unit shows only what the request's page allows (no outside number).
     *
     * @param  iterable<BloodUnit>  $units
     * @return list<array<string, mixed>>
     */
    private function cards(iterable $units): array
    {
        $request = $this->request();

        return collect($units)->map(function (BloodUnit $unit) use ($request): array {
            $own = (int) $unit->kept_by_verified_bsf === (int) $this->staff()->bsf_verified_id;
            $card = UnitCard::of($unit);

            if (! $own) {
                $card = [...$card, 'external' => '', 'din' => '', 'product' => ''];
            }

            return [
                ...$card,
                'url' => $own ? BloodUnitResource::getUrl('view', ['record' => $unit]) : null,
                'handling' => $own ? null : $unit->keptBy?->display_name,
                'note' => $own ? $this->crossmatchLine($unit, $request) : null,
                'noteTone' => $request !== null && $this->issues()->crossmatched($unit, $request) ? 'success' : 'warning',
                'blocked' => $this->issues()->refusal($unit, $this->staff()),
            ];
        })->values()->all();
    }

    /**
     * The one scan's answer, for the box: whether the unit is one of this request's that can leave now, and what to show of it. A
     * number that is a DIN asks for its product code first.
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

        if ($unit === null || ! $this->linked()->contains(fn (BloodUnit $linked): bool => $linked->is($unit))) {
            return ['ok' => false, 'reason' => 'Not a unit of this request that this facility holds.'];
        }

        if (in_array((string) $unit->getKey(), array_map('strval', $scanned), true)) {
            return ['ok' => false, 'reason' => 'Already scanned.'];
        }

        if (($reason = $this->issues()->refusal($unit, $staff)) !== null) {
            return ['ok' => false, 'reason' => $reason];
        }

        return ['ok' => true, 'unit' => $this->cards([$unit])[0]];
    }

    /**
     * The box's list of more units, which has no more to give: the linked units are all on the page and it has no search.
     *
     * @param  list<string>  $added
     * @return array{cards: list<array<string, mixed>>, total: int}
     */
    public function openUnits(int $offset = 0, string $search = '', array $added = []): array
    {
        return ['cards' => [], 'total' => 0];
    }

    /** Every unit linked to the request that has not been issued, ready to leave or not. @return Collection<int, BloodUnit> */
    private function linked(): Collection
    {
        $request = $this->request();

        return $request === null ? collect() : $this->issues()->linked($request);
    }

    /** The units ticked, in the order the list gives. */
    private function selected(): Collection
    {
        $ticked = array_map('strval', (array) ($this->data['units'] ?? []));

        return $this->eligible()->filter(fn (BloodUnit $unit): bool => in_array((string) $unit->getKey(), $ticked, true))->values();
    }

    /** Whether a ticked unit has no passed crossmatch for this request: the emergency tick is then needed. */
    private function needsEmergencyTick(): bool
    {
        $request = $this->request();

        return $request !== null && $this->selected()->contains(fn (BloodUnit $unit): bool => ! $this->issues()->crossmatched($unit, $request));
    }

    /** A unit's line: its short code, blood type, component and when it expires. */
    private function unitLine(BloodUnit $unit): string
    {
        $component = BloodComponent::tryFrom((string) $unit->component)?->getLabel() ?? (string) $unit->component;

        return 'Unit '.ShortCode::of((string) $unit->getKey()).' · '.$unit->type.($unit->rh_factor === 'POSITIVE' ? '+' : '-').' · '.$component
            .($unit->expiration === null ? '' : ' · expires '.$unit->expiration->format('M j, Y g:i A'));
    }

    private function crossmatchLine(BloodUnit $unit, ?BloodRequest $request): string
    {
        return $request !== null && $this->issues()->crossmatched($unit, $request) ? 'Compatible crossmatch on file' : 'Not crossmatched';
    }

    /** Applies the issue to every unit ticked, or to none, and says what happened. */
    public function submit(): void
    {
        $data = $this->form->getState();
        $request = $this->request();

        if ($request === null) {
            return;
        }

        // R4.2.5: a unit with no passed crossmatch is issued only on the staff member's deliberate assertion.
        if ($this->needsEmergencyTick() && ! ($data['emergency_crossmatch_skip'] ?? false)) {
            $this->addError('data.emergency_crossmatch_skip', 'Tick this to issue units that have no compatible crossmatch, or take them off.');

            return;
        }

        try {
            $issued = $this->issues()->handle(
                $request,
                $this->staff(),
                array_map('strval', (array) ($data['units'] ?? [])),
                $data['notes'] ?? null,
                (bool) ($data['emergency_crossmatch_skip'] ?? false),
                BloodUnitWhenFields::stated($data),
                $this->version,
            );
        } catch (ValidationException|AuthorizationException $exception) {
            Notification::make()->danger()
                ->title('Nothing was issued')
                ->body($exception instanceof ValidationException ? collect($exception->errors())->flatten()->implode("\n") : $exception->getMessage())
                ->persistent()
                ->send();

            return;
        }

        Notification::make()->success()
            ->title(sprintf('%d %s issued', $issued->count(), $issued->count() === 1 ? 'unit' : 'units'))
            ->send();

        $this->redirect(BloodRequestResource::getUrl('view', ['record' => $request]));
    }

    private function request(): ?BloodRequest
    {
        return $this->requestId === null ? null : BloodRequestResource::getEloquentQuery()->find($this->requestId);
    }

    /** @return Collection<int, BloodUnit> */
    private function eligible(): Collection
    {
        $request = $this->request();

        return $request === null ? collect() : $this->issues()->eligible($request, $this->staff());
    }

    private function issues(): IssueRequestUnitsAction
    {
        return app(IssueRequestUnitsAction::class);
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
