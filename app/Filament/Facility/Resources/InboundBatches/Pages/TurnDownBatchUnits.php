<?php

namespace App\Filament\Facility\Resources\InboundBatches\Pages;

use App\Actions\RejectBatchUnitsAction;
use App\Enums\BloodComponent;
use App\Enums\BloodUnitStatus;
use App\Enums\BsfStaffRole;
use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\InboundBatches\InboundBatchResource;
use App\Filament\Facility\Resources\IncomingUnits\IncomingUnitResource;
use App\Models\BloodBatch;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Services\BloodRequests\OpenRequestFinder;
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
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.10 (drafted, B149): Turn units down, for an administrator of the receiving facility, before a courier has the batch. It
 * opens the unit selection with every unit of the batch in it; the X of a unit takes it out of the batch, which is turning it
 * down, and nothing can be added, since the batch is the sender's. Reset puts every unit back. Review lists the units to turn
 * down and the ones that stay and asks the reason; Submit turns the units taken out down in one step (RejectBatchUnitsAction),
 * all or nothing, and the sender is told once.
 *
 * Only what the receiver may read of a unit is shown (R7.4): no DIN, no outside serial number, no history.
 *
 * @property-read Schema $form
 */
class TurnDownBatchUnits extends Page
{
    use HasGroupedBreadcrumbs;

    protected static string $resource = InboundBatchResource::class;

    /** The list is Batches, not this resource's own (B150). */
    public function hasResourceBreadcrumbs(): bool
    {
        return false;
    }

    protected function parentBreadcrumbs(): ?array
    {
        return InboundBatchResource::crumbs();
    }

    protected function recordBreadcrumb(): ?array
    {
        $batch = $this->batch();

        return $batch === null ? null : [InboundBatchResource::getUrl('view', ['record' => $batch]) => 'Batch '.$batch->reference()];
    }

    protected string $view = 'filament.donations.record';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'Turn units down';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public ?string $batchId = null;

    /** The units the batch has when the page opens: all in it to start with, and what Reset puts back. */
    public array $saved = [];

    public function mount(int|string $record): void
    {
        abort_unless(InboundBatchResource::canViewAny(), 403);

        $batch = InboundBatchResource::getEloquentQuery()->find($record);

        abort_if($batch === null, 404);

        // Turning units down is an administrator's, as the batch page's button is.
        abort_unless($this->staff()->role === BsfStaffRole::Administrator->value, 403);

        if (($why = RejectBatchUnitsAction::whyNot($batch)) !== null) {
            Notification::make()->warning()->title('Units cannot be turned down now')->body($why)->send();

            $this->redirect(InboundBatchResource::getUrl('view', ['record' => $batch]));

            return;
        }

        $this->batchId = (string) $batch->getKey();
        $this->saved = $batch->units()->orderBy('serial_number')->pluck('serial_number')->map(fn ($serial): string => (string) $serial)->values()->all();

        $this->form->fill(['units' => $this->saved]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([
                    Wizard::make([$this->unitsStep(), $this->reviewStep()])
                        // Enter inside a field must not submit the whole form.
                        ->extraAlpineAttributes([
                            'x-on:keydown.enter' => 'if ($event.target.matches(\'input:not([type=checkbox]):not([type=radio])\')) { $event.preventDefault() }',
                            // The wizard listens for a click on the box around Next, so a disabled Next must be stopped before it.
                            'x-on:click.capture' => 'const box = $event.target.closest(\'.fi-sc-wizard-footer > div\'); if (box && box.querySelector(\'button[disabled]\')) { $event.stopPropagation(); $event.preventDefault() }',
                        ])
                        // Reset sits beside Next, on the units step (the cancel slot shows on the first step only).
                        ->extraAttributes(['class' => '[&_.fi-sc-wizard-footer>div:nth-child(2)]:ms-auto'])
                        ->cancelAction(new HtmlString(view('filament.forms.partials.reset-units')->render()))
                        // Next waits for a unit taken out, as Reset does: the selection tells both when the units differ from the batch's.
                        ->nextAction(fn (Action $action): Action => $action->extraAttributes([
                            'x-data' => '{ changed: false }',
                            'x-on:unit-scanner-changed.window' => 'changed = $event.detail',
                            // Asks the selection again when it is drawn again, which would otherwise leave Next as if nothing changed.
                            'x-init' => "\$dispatch('unit-scanner-ask')",
                            'x-bind:disabled' => '! changed',
                        ]))
                        ->submitAction(new HtmlString(Blade::render('<x-filament::button type="submit" size="sm" color="danger">Turn units down</x-filament::button>'))),
                ])
                    ->livewireSubmitHandler('submit'),
            ])
            ->statePath('data');
    }

    private function unitsStep(): Step
    {
        return Step::make('Units')
            ->description('Take out the units to turn down')
            ->schema([
                $this->heading('Units', 'The units in this batch are chosen. Take out the ones to turn down with their X.'),

                ViewField::make('units')
                    ->hiddenLabel()
                    ->view('filament.forms.unit-scanner')
                    ->viewData(fn (): array => [
                        'initial' => $this->cards(array_values((array) ($this->data['units'] ?? []))),
                        'saved' => $this->cards($this->saved),
                        'managing' => true,
                        // Nothing is added: the units are the sender's.
                        'scan' => false,
                        'emptyText' => 'Every unit is taken out: all of them will be turned down.',
                    ])
                    ->default([]),
            ]);
    }

    private function reviewStep(): Step
    {
        return Step::make('Review')
            ->description('Check before you turn them down')
            ->schema([
                $this->heading('Review', 'The sending facility is told why, once.'),

                View::make('filament.forms.batch-review')->viewData(fn (): array => $this->reviewData()),

                Textarea::make('reason')
                    ->label('Why')
                    ->required()
                    ->rows(2)
                    ->maxLength(2000),
            ]);
    }

    /**
     * What the Review step shows: the batch, where it is from (the request's clipboard, or the sending facility), the units taken
     * out to be turned down and the ones that stay.
     *
     * @return array<string, mixed>
     */
    private function reviewData(): array
    {
        $batch = $this->batch();
        $request = $batch?->request;
        $down = $this->turnedDown();

        return [
            'title' => 'Batch: '.$this->batchId,
            'managing' => true,
            'removingLabel' => 'Turning down',
            'stayingLabel' => 'Staying in the batch',
            'units' => $this->cards(array_values(array_diff($this->saved, $down))),
            'adding' => [],
            'removing' => $this->cards($down),
            'sectionLabel' => $request === null ? 'From' : 'Request',
            'request' => $request === null ? null : [
                ...app(OpenRequestFinder::class)->cardFor($request, OpenRequestFinder::OURS),
                'url' => BloodRequestResource::getUrl('view', ['record' => $request]),
            ],
            'paper' => null,
            'facility' => $request === null ? (string) $batch?->sender?->display_name : null,
        ];
    }

    /**
     * The units taken out of the batch's: the ones to turn down.
     *
     * @return list<string>
     */
    private function turnedDown(): array
    {
        $kept = array_values(array_map('strval', (array) ($this->data['units'] ?? [])));

        return array_values(array_diff($this->saved, $kept));
    }

    /** Turns the units taken out down in one step, and says what happened. */
    public function submit(): void
    {
        $data = $this->form->getState();
        $batch = $this->batch();

        if ($batch === null) {
            return;
        }

        try {
            $units = app(RejectBatchUnitsAction::class)->handle($batch, $this->turnedDown(), (string) $data['reason'], $this->staff());
        } catch (ValidationException|AuthorizationException $exception) {
            Notification::make()->danger()
                ->title('Nothing was turned down')
                ->body($exception instanceof ValidationException ? collect($exception->errors())->flatten()->implode("\n") : $exception->getMessage())
                ->persistent()
                ->send();

            return;
        }

        Notification::make()->success()->title(sprintf('%d %s turned down', $units->count(), $units->count() === 1 ? 'unit' : 'units'))->send();

        $this->redirect(InboundBatchResource::getUrl('index'));
    }

    /**
     * What the box shows of the batch's units, by serial number: only what the receiver may read of a unit (R7.4).
     *
     * @param  list<string>  $serials
     * @return list<array<string, mixed>>
     */
    private function cards(array $serials): array
    {
        $batch = $this->batch();

        if ($batch === null) {
            return [];
        }

        $serials = array_values(array_map('strval', $serials));

        return $batch->units()
            ->whereIn('serial_number', $serials)
            ->get()
            ->sortBy(fn (BloodUnit $unit): int => (int) array_search((string) $unit->getKey(), $serials, true))
            ->values()
            ->map(fn (BloodUnit $unit): array => [
                'serial' => (string) $unit->getKey(),
                'short' => ShortCode::of((string) $unit->getKey()),
                'type' => $unit->type.($unit->rh_factor === 'POSITIVE' ? '+' : '-'),
                'component' => BloodComponent::tryFrom((string) $unit->component)?->getLabel() ?? (string) $unit->component,
                'expires' => $unit->expiration?->format('M j, Y g:i A'),
                'waiting' => $unit->status !== BloodUnitStatus::Stored,
                'url' => $unit->isOfferedTo((int) $batch->destination_bsf_id) || $unit->status === BloodUnitStatus::InTransit
                    ? IncomingUnitResource::getUrl('view', ['record' => $unit])
                    : null,
            ])
            ->all();
    }

    private function batch(): ?BloodBatch
    {
        return $this->batchId === null ? null : InboundBatchResource::getEloquentQuery()->with(['sender', 'request'])->find($this->batchId);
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
                ->icon(Heroicon::OutlinedArrowLeft)
                ->color('gray')
                ->url(fn (): string => $this->batchId === null ? InboundBatchResource::getUrl('index') : InboundBatchResource::getUrl('view', ['record' => $this->batchId])),
        ];
    }
}
