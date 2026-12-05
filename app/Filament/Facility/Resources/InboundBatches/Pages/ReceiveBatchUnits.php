<?php

namespace App\Filament\Facility\Resources\InboundBatches\Pages;

use App\Actions\ReceiveBatchUnitsAction;
use App\Enums\BloodBatchStatus;
use App\Enums\BloodComponent;
use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Facility\Resources\InboundBatches\InboundBatchResource;
use App\Models\BloodBatch;
use App\Models\BsfStaffAccount;
use App\Services\BloodUnits\BatchReceiptRules;
use App\Support\ShortCode;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\ViewField;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.10 (drafted, B149), slice 1b: take in the units of a batch a courier has brought, by scanning them. Each scan is
 * checked at once (it must be a unit of this batch, with the courier); Submit receives every scanned unit that can be and
 * names the rest. Units not scanned stay in transit.
 *
 * @property-read Schema $form
 */
class ReceiveBatchUnits extends Page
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
        $batch = InboundBatchResource::getEloquentQuery()->find($this->batchId);

        return $batch === null ? null : [InboundBatchResource::getUrl('view', ['record' => $batch]) => 'Batch '.$batch->reference()];
    }

    protected string $view = 'filament.donations.record';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'Receive units';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public ?string $batchId = null;

    public function mount(int|string $record): void
    {
        abort_unless(InboundBatchResource::canViewAny(), 403);

        $batch = InboundBatchResource::getEloquentQuery()->find($record);

        abort_if($batch === null, 404);

        if ($batch->status !== BloodBatchStatus::InTransit) {
            Notification::make()->warning()
                ->title('Nothing to receive yet')
                ->body('A courier does not have this batch. Units are received once it is on its way.')
                ->send();

            $this->redirect(InboundBatchResource::getUrl('view', ['record' => $batch]));

            return;
        }

        $this->batchId = (string) $batch->getKey();
        $this->form->fill(['units' => []]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([
                    ViewField::make('units')
                        ->hiddenLabel()
                        ->view('filament.forms.unit-scanner')
                        ->viewData(['note' => 'Scan each unit that has arrived, or type its number. Units you do not scan stay with the courier.'])
                        ->default([])
                        ->required()
                        ->validationMessages(['required' => 'Scan at least one unit.']),
                    Textarea::make('notes')
                        ->label('Notes')
                        ->helperText('Optional: the condition the units arrived in. Kept on this facility\'s history of each unit.')
                        ->rows(2)
                        ->maxLength(2000),
                ])
                    ->livewireSubmitHandler('submit')
                    ->footer([
                        Actions::make([
                            Action::make('receive')->label('Receive units')->submit('submit'),
                        ]),
                    ]),
            ])
            ->statePath('data');
    }

    /** The one scan's answer, for the box: whether the unit is one of this batch that can be received, and what to show of it. */
    public function checkScan(string $mode, ?string $serial, ?string $din, ?string $product, array $scanned = []): array
    {
        $rules = app(BatchReceiptRules::class);
        $unit = $rules->find($this->batch(), $mode === 'serial' ? $serial : null, $mode === 'label' ? $din : null, $mode === 'label' ? $product : null);

        // A number that is a DIN names several units until its product code is given: the box asks for it (R8.1).
        if ($unit === null && $mode === 'serial' && $rules->dinKnown($this->batch(), (string) $serial)) {
            return ['ok' => false, 'needsProduct' => true, 'reason' => ''];
        }

        if ($unit === null) {
            return ['ok' => false, 'reason' => 'Not in this batch.'];
        }

        if (in_array((string) $unit->getKey(), array_map('strval', $scanned), true)) {
            return ['ok' => false, 'reason' => 'Already scanned.'];
        }

        if (($reason = $rules->refusal($unit)) !== null) {
            return ['ok' => false, 'reason' => $reason];
        }

        return ['ok' => true, 'unit' => [
            'serial' => (string) $unit->getKey(),
            'short' => ShortCode::of((string) $unit->getKey()),
            'type' => $unit->type.($unit->rh_factor === 'POSITIVE' ? '+' : '-'),
            'component' => BloodComponent::tryFrom((string) $unit->component)?->getLabel() ?? (string) $unit->component,
            'expires' => $unit->expiration?->format('M j, Y g:i A'),
            'waiting' => false,
        ]];
    }

    /** Receives every scanned unit that can be, and names the others. */
    public function submit(): void
    {
        $data = $this->form->getState();

        try {
            $result = app(ReceiveBatchUnitsAction::class)->handle($this->batch(), array_values((array) ($data['units'] ?? [])), $this->staff(), $data['notes'] ?? null);
        } catch (ValidationException|AuthorizationException $exception) {
            Notification::make()->danger()
                ->title('Nothing was received')
                ->body($exception instanceof ValidationException ? collect($exception->errors())->flatten()->implode("\n") : $exception->getMessage())
                ->persistent()
                ->send();

            return;
        }

        $received = $result['received']->count();

        Notification::make()->success()
            ->title(sprintf('%d %s received into this facility', $received, $received === 1 ? 'unit' : 'units'))
            ->send();

        if ($result['refused'] !== []) {
            Notification::make()->warning()
                ->title('Some units were not received')
                ->body(collect($result['refused'])->map(fn (string $reason, string $serial): string => ShortCode::of($serial).': '.$reason)->implode("\n"))
                ->persistent()
                ->send();
        }

        // Once the last unit is in, the batch is closed and its page is the closed one; either way it is the place to go back to.
        $this->redirect(InboundBatchResource::getUrl('view', ['record' => $this->batchId]));
    }

    private function batch(): BloodBatch
    {
        return InboundBatchResource::getEloquentQuery()->findOrFail($this->batchId);
    }

    private function staff(): BsfStaffAccount
    {
        return Filament::auth()->user()->bsfStaffAccount;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')
                ->label('Back to the batch')
                ->link()
                ->icon(Heroicon::OutlinedArrowLeft)
                ->color('gray')
                ->url(fn (): string => InboundBatchResource::getUrl('view', ['record' => $this->batchId])),
        ];
    }
}
