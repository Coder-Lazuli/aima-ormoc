<?php

namespace App\Filament\Facility\Resources\OutboundBatches\Pages;

use App\Actions\CancelBatchAction;
use App\Actions\DispatchBatchAction;
use App\Actions\ReturnBatchAction;
use App\Enums\BloodBatchStatus;
use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Facility\Resources\Concerns\HasBatchPageLayout;
use App\Filament\Facility\Resources\OutboundBatches\OutboundBatchResource;
use App\Models\BloodBatch;
use App\Services\BloodUnits\BatchMembership;
use App\Services\BloodUnits\BatchReceivingCopy;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Js;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.10 (drafted, B149), slice 1a: one outbound batch: who it is for, where it stands, its units and its history. The
 * sender prints its receiving copy and hands it to the courier here, or, if delivery failed, returns it to stock; it changes
 * its units, or moves some to another batch, with the buttons of the Units tab.
 */
class ViewOutboundBatch extends ViewRecord
{
    use HasBatchPageLayout;
    use HasGroupedBreadcrumbs;

    protected static string $resource = OutboundBatchResource::class;

    /** The list's crumb is said by crumbs() (B164). */
    public function hasResourceBreadcrumbs(): bool
    {
        return false;
    }

    protected function parentBreadcrumbs(): ?array
    {
        return OutboundBatchResource::crumbs();
    }

    public function getTitle(): string|Htmlable
    {
        return 'Batch '.$this->getRecord()->reference();
    }

    /** Who the batch is for, under its title, as a request's page names its patient or facility. */
    public function getSubheading(): string
    {
        return 'To '.($this->getRecord()->destination?->display_name ?? 'a facility');
    }

    protected function getHeaderActions(): array
    {
        return [
            // The sheet that goes with the units for the receiving facility to check them against.
            $this->printReceivingCopyAction(),

            Action::make('dispatch')
                ->label('Hand to courier')
                ->icon(Heroicon::OutlinedTruck)
                // Only until a courier has the batch: after that its step is Not delivered, so this is gone, not disabled.
                ->visible(fn (BloodBatch $record): bool => $record->status === BloodBatchStatus::Open)
                // B92: disabled, with the reason, while the batch cannot go.
                ->disabled(fn (BloodBatch $record): bool => $this->dispatchBlock($record) !== null)
                ->tooltip(fn (BloodBatch $record): ?string => $this->dispatchBlock($record))
                ->requiresConfirmation()
                ->modalHeading('Hand this batch to the courier?')
                ->modalDescription('The units leave with the courier and stay yours until the facility confirms receipt. After this the batch cannot be changed.')
                ->modalSubmitActionLabel('Hand to courier')
                ->schema([
                    Textarea::make('notes')->label('Notes')->helperText('Optional: who carried it, how it was packed.')->rows(2)->maxLength(2000),
                ])
                ->action(fn (BloodBatch $record, array $data) => $this->run(
                    fn (): BloodBatch => app(DispatchBatchAction::class)->handle($record, $this->staff(), (int) $record->version, $data['notes'] ?? null),
                    'Batch handed to the courier',
                )),

            // The step after Hand to courier: shown once a courier has the batch, and not before.
            Action::make('returnToStock')
                ->label('Not delivered, return to stock')
                ->icon(Heroicon::OutlinedArrowUturnLeft)
                ->color('warning')
                ->visible(fn (BloodBatch $record): bool => $record->status === BloodBatchStatus::InTransit)
                ->requiresConfirmation()
                ->modalHeading('Return this batch to stock?')
                ->modalDescription('Use this when delivery failed and the units are back with you. They become free stock, the batch is closed, and the facility is told.')
                ->modalSubmitActionLabel('Return to stock')
                ->schema([
                    Textarea::make('notes')->label('Why it failed')->helperText('Optional.')->rows(2)->maxLength(2000),
                ])
                ->action(fn (BloodBatch $record, array $data) => $this->run(
                    fn (): BloodBatch => app(ReturnBatchAction::class)->handle($record, $this->staff(), (int) $record->version, $data['notes'] ?? null),
                    'Batch returned to stock',
                )),

            // The sender ends a batch before a courier has it: every unit in it goes back to stock. Once a courier has it, the way
            // back is Not delivered, so this is gone, not disabled.
            Action::make('cancelBatch')
                ->label('Cancel batch')
                ->icon(Heroicon::OutlinedXCircle)
                ->color('danger')
                ->visible(fn (BloodBatch $record): bool => $record->status === BloodBatchStatus::Open)
                ->requiresConfirmation()
                ->modalHeading('Cancel this batch?')
                ->modalDescription('Every unit in it is released and is free stock again, the batch is cancelled, and the facility it is for is told why.')
                ->modalSubmitActionLabel('Cancel batch')
                ->schema([
                    Textarea::make('reason')->label('Why')->required()->rows(2)->maxLength(2000),
                ])
                ->action(fn (BloodBatch $record, array $data) => $this->run(
                    fn (): BloodBatch => app(CancelBatchAction::class)->handle($record, $this->staff(), (string) $data['reason'], (int) $record->version),
                    'Batch cancelled',
                )),
        ];
    }

    /**
     * Why a batch in this state cannot take the change, or null when it can: the answer the server's refusal gives.
     *
     * @param  list<BloodBatchStatus>  $allowed
     */
    private function statusBlock(BloodBatch $batch, array $allowed = [BloodBatchStatus::Open]): ?string
    {
        return app(BatchMembership::class)->statusRefusal($batch->status, $allowed);
    }

    /**
     * R4.2.10 (drafted, B158): print the receiving copy, a sheet for the receiving facility. Disabled, with the reason, when the
     * batch is closed or cancelled or has no unit that is ready. The staff member is asked only when there is something to ask or
     * to say: units still in screening that are left off, and a contact for a facility that lists none.
     */
    private function printReceivingCopyAction(): Action
    {
        $copy = fn (): BatchReceivingCopy => app(BatchReceivingCopy::class);

        return Action::make('printReceivingCopy')
            ->label('Print receiving copy')
            ->icon(Heroicon::OutlinedPrinter)
            ->color('gray')
            ->disabled(fn (BloodBatch $record): bool => $copy()->blocker($record) !== null)
            ->tooltip(fn (BloodBatch $record): ?string => $copy()->blocker($record))
            ->modalHidden(fn (BloodBatch $record): bool => $this->printQuestions($record) === [])
            ->modalHeading('Print the receiving copy')
            ->modalSubmitActionLabel('Print')
            ->schema(fn (BloodBatch $record): array => $this->printQuestions($record))
            ->action(function (BloodBatch $record, array $data) use ($copy): void {
                // The button is already disabled; a crafted call is turned away here.
                if (($why = $copy()->blocker($record)) !== null) {
                    Notification::make()->danger()->title('The receiving copy was not printed')->body($why)->send();

                    return;
                }

                $sheet = view('filament.facility.batch-receiving-copy', $copy()->data($record, $data))->render();

                $this->js('window.printUnitLabel('.Js::from($sheet).', '.Js::from('Receiving copy').')');
            });
    }

    /**
     * What the print asks or says: a callout when units are left off for still being in screening, and a contact for each
     * facility that lists none (an unverified facility never does), which is printed and not kept.
     *
     * @return list<Component>
     */
    private function printQuestions(BloodBatch $batch): array
    {
        $copy = app(BatchReceivingCopy::class);
        $questions = [];

        if (($waiting = $copy->screeningCount($batch)) > 0) {
            $questions[] = Callout::make(sprintf('%d %s still in screening and not on the copy', $waiting, $waiting === 1 ? 'unit is' : 'units are'))
                ->warning()
                ->description('Print the copy again once they are stored to have them on it.');
        }

        $needs = $copy->needsContact($batch);

        if ($needs['sender']) {
            $questions[] = TextInput::make('sender_contact')
                ->label('Contact of '.($batch->sender?->display_name ?? 'the sending facility'))
                ->helperText('This facility lists no contact. Give one for the copy (a phone number or an email address); it is printed and not kept.')
                ->required()
                ->maxLength(255);
        }

        if ($needs['receiver']) {
            $questions[] = TextInput::make('receiver_contact')
                ->label('Contact of '.($batch->destination?->display_name ?? 'the receiving facility'))
                ->helperText('This facility lists no contact. Give one for the copy (a phone number or an email address); it is printed and not kept.')
                ->required()
                ->maxLength(255);
        }

        return $questions;
    }

    /** Why the batch cannot be handed over yet, or null when it can. */
    private function dispatchBlock(BloodBatch $batch): ?string
    {
        if (($why = $this->statusBlock($batch)) !== null) {
            return $why;
        }

        $count = $batch->units()->count();

        if ($count === 0) {
            return 'Add units to this batch first.';
        }

        $waiting = $batch->waitingUnitCount();

        return $waiting > 0
            ? sprintf('%d %s not in stock yet (still in screening) or no longer: release or move %s first.', $waiting, $waiting === 1 ? 'unit is' : 'units are', $waiting === 1 ? 'it' : 'them')
            : null;
    }

    private function staff()
    {
        return Filament::auth()->user()->bsfStaffAccount;
    }

    /** Runs a change to the batch, says what happened, and opens the page again as it now is. */
    private function run(\Closure $change, string $done): void
    {
        try {
            $change();
        } catch (ValidationException|AuthorizationException $exception) {
            Notification::make()->danger()
                ->title('Nothing was changed')
                ->body($exception instanceof ValidationException ? collect($exception->errors())->flatten()->implode("\n") : $exception->getMessage())
                ->persistent()
                ->send();

            return;
        }

        Notification::make()->success()->title($done)->send();

        $this->redirect(OutboundBatchResource::getUrl('view', ['record' => $this->getRecord()]));
    }
}
