<?php

namespace App\Filament\Facility\Resources\BloodRequests\RelationManagers;

use App\Actions\CancelRequestUnitAction;
use App\Actions\DeclineRequestUnitAction;
use App\Actions\IssueRequestUnitsAction;
use App\Actions\RecordCrossmatchResultAction;
use App\Actions\ReleaseLinkedUnitAction;
use App\Actions\ReturnRequestUnitsAction;
use App\Enums\BloodComponent;
use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitAction;
use App\Enums\RequestUnitStatus;
use App\Filament\Facility\Resources\Batches\BatchResource;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestDisplay;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitWhenFields;
use App\Filament\Facility\Resources\BloodUnits\Pages\RecordCrossmatch;
use App\Filament\Facility\Resources\InboundBatches\InboundBatchResource;
use App\Filament\Facility\Resources\OutboundBatches\OutboundBatchResource;
use App\Filament\FacilityMark;
use App\Models\BloodBatch;
use App\Models\BloodRequestUnit;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Services\BloodRequests\BloodRequestVisibility;
use App\Services\BloodRequests\SlotUnitRelease;
use App\Services\BloodUnits\CrossmatchPatientFinder;
use App\Support\BloodDropIcon;
use App\Support\ShortCode;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Text;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;

/**
 * R5.2: the request's own slots, listed per unit asked for, and the three
 * decisions staff can take on one.
 *
 * A slot's status is never a staff pick. Each action here records the underlying
 * decision — link a unit, release or decline one, close the slot — and the status follows
 * from it in the same transaction, which is R5.2's central rule.
 *
 * Every action authorizes through BloodRequestPolicy and the recording action
 * re-checks the same gates, so hiding a button here is a courtesy rather than
 * the enforcement point.
 */
class UnitsRelationManager extends RelationManager
{
    protected static string $relationship = 'units';

    protected static ?string $title = 'Units requested';

    public function table(Table $table): Table
    {
        return $table
            ->headerActions([$this->manageUnitsAction(), $this->issueUnitsAction(), $this->returnUnitsAction()])
            ->columns([
                // The slots in the order they were made, numbered from 1, so staff can say "unit 3 of this request".
                TextColumn::make('unit_no')
                    ->label('Unit no.')
                    ->rowIndex(),
                TextColumn::make('component')
                    ->label('Component')
                    ->badge(),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge(),
                TextColumn::make('assignedBloodUnit.serial_number')
                    ->label('Linked unit')
                    ->copyable()
                    // R7.4-AC/TAC: blood_units field-level data - status, type,
                    // expiration, and a standing label derived from them - is
                    // the current custodian's alone, with no exception for a
                    // requesting facility. The serial survives as the identifier
                    // the slot is referred by; the standing behind it does not.
                    ->description(fn (?BloodRequestUnit $record): ?string => $this->maySeeStanding($record)
                        ? $this->unitSummary($record->assignedBloodUnit)
                        : null)
                    ->url(fn (?BloodRequestUnit $record): ?string => $this->maySeeStanding($record) && $record->assignedBloodUnit !== null
                        ? BloodUnitResource::getUrl('view', ['record' => $record->assignedBloodUnit->getKey()])
                        : null)
                    ->placeholder(fn (?BloodRequestUnit $record): ?string => $record?->status === RequestUnitStatus::Cancelled
                        ? null
                        : 'No unit linked yet'),
                TextColumn::make('handlingBsf.display_name')
                    ->label('Handling facility')
                    ->formatStateUsing(FacilityMark::cell('handlingBsf'))
                    // R7.4-TAC admits the requesting facility and the facility
                    // named in the field, and nobody else - an uninvolved
                    // verified BSF reading a published request is not on that
                    // list. Blank rather than absent, for the reason given on
                    // the unit standing above.
                    ->state(fn (?BloodRequestUnit $record): ?string => $this->maySeeHandlingFacility($record)
                        ? $record->handlingBsf?->display_name
                        : null),
                // The batch a linked unit travels in, to the facility that sends or receives it: the slot leads to its batch.
                // Blank for a unit straight on the slot (this facility's own, on site) and for anyone else (R7.4).
                TextColumn::make('batch')
                    ->label('Batch')
                    ->state(fn (?BloodRequestUnit $record): ?string => $this->batchOf($record)?->reference())
                    ->tooltip(fn (?BloodRequestUnit $record): ?string => $this->batchOf($record)?->getKey())
                    ->url(fn (?BloodRequestUnit $record): ?string => ($batch = $this->batchOf($record)) === null ? null : (BatchResource::isOutbound($batch)
                        ? OutboundBatchResource::getUrl('view', ['record' => $batch])
                        : InboundBatchResource::getUrl('view', ['record' => $batch])))
                    ->color('primary')
                    ->placeholder('—'),
                // "Why did this slot reopen?" has no answer on screen today: the
                // decline reason lives on request_unit_timeline, reachable only
                // through the Domain Log page. Every derivation rewrites
                // updated_at in the same transaction as the status change, so
                // this timestamp is exact. Off on narrow screens rather than
                // behind a toggle - there is no column manager here to hide it
                // behind, and four columns already fit.
                TextColumn::make('updated_at')
                    ->label('Updated')
                    ->moment()
                    ->hiddenFrom('lg'),
            ])
            // A request may ask for several units of the same component, so
            // slots are identified by their own id rather than by component.
            ->defaultSort('id')
            // The two R7.4 rules below read the slot's own request and its linked
            // unit, so both are loaded up front rather than once per row.
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with([
                'request',
                'assignedBloodUnit.batch',
                'handlingBsf',
            ]))
            ->recordActions([
                ActionGroup::make([
                    $this->crossmatchAction(),
                    $this->releaseAction(),
                    $this->cancelAction(),
                ])->label('Slot actions'),
            ])
            ->paginated([10, 25, 50])
            // Four columns, no per-viewer column set: this table is the slot
            // list, not a configurable report, so the column manager would only
            // offer a way to hide the status this screen exists to show.
            ->columnManager(false)
            ->emptyStateIcon(Heroicon::OutlinedInbox)
            ->emptyStateHeading('No slots')
            ->emptyStateDescription('This request has no tracked unit slots.');
    }

    /**
     * R4.2.10, R5.2: units are linked to this facility's own request with Manage units, which also takes units off, straight onto
     * and off its slots, in the header of this table. Disabled, with the reason, once the request is done or cancelled: a full one is
     * managed too, to take units off (B92). Another facility's request, and a paper request, have no such button: a batch for them
     * is made with Create batch, on the Batches tab.
     */
    private function manageUnitsAction(): Action
    {
        return Action::make('manageUnits')
            ->label('Manage units')
            ->icon(BloodDropIcon::outline())
            ->color('gray')
            ->visible(fn (): bool => $this->isOwnRequest() && $this->getOwnerRecord()->from_unverified_bsf_id === null)
            ->disabled(fn (): bool => $this->manageBlock() !== null)
            ->tooltip(fn (): ?string => $this->manageBlock())
            ->url(fn (): string => BloodRequestResource::getUrl('manage-units', ['request' => $this->getOwnerRecord()->getKey()]));
    }

    /**
     * R4.2.6, R5.2 (drafted, B162): Issue units, beside Manage units, issues the units of this request that are on site as a group,
     * in a wizard of its own. Disabled, with the reason, once the request is over or no unit is ready; not on another facility's
     * request or a paper request.
     */
    private function issueUnitsAction(): Action
    {
        return Action::make('issueUnits')
            ->label('Issue units')
            ->icon('heroicon-o-paper-airplane')
            ->color('gray')
            ->visible(fn (): bool => $this->isOwnRequest() && $this->getOwnerRecord()->from_unverified_bsf_id === null)
            ->disabled(fn (): bool => $this->issueBlock() !== null)
            ->tooltip(fn (): ?string => $this->issueBlock())
            ->url(fn (): string => BloodRequestResource::getUrl('issue-units', ['request' => $this->getOwnerRecord()->getKey()]));
    }

    /**
     * R4.2.6, R5.2 (drafted, B165): Return units, beside Issue units, hands the issued units of this request back as a group, on a page
     * of its own. Hidden when this facility holds no issued unit of the request, and on another facility's request or a paper
     * request; there is no disabled state, since an issued unit can always be returned at some moment inside its window.
     */
    private function returnUnitsAction(): Action
    {
        return Action::make('returnUnits')
            ->label('Return units')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('gray')
            ->visible(function (): bool {
                $staff = $this->staff();

                return $staff !== null
                    && $this->isOwnRequest()
                    && $this->getOwnerRecord()->from_unverified_bsf_id === null
                    && app(ReturnRequestUnitsAction::class)->issued($this->getOwnerRecord(), $staff)->isNotEmpty();
            })
            ->url(fn (): string => BloodRequestResource::getUrl('return-units', ['request' => $this->getOwnerRecord()->getKey()]));
    }

    private function issueBlock(): ?string
    {
        $staff = $this->staff();

        return $staff === null ? 'No staff account is available.' : app(IssueRequestUnitsAction::class)->whyNone($this->getOwnerRecord(), $staff);
    }

    /**
     * R4.2.5 (drafted, B162, B172): the crossmatch of the slot's unit with this request's patient, in a window: the result, when and
     * notes. Hidden for a slot with no unit. Another patient is chosen in the Record crossmatch wizard, which the window leads to.
     * Disabled, with the reason, when the unit cannot be crossmatched with the patient (the wizard's own rule).
     */
    private function crossmatchAction(): Action
    {
        return Action::make('recordCrossmatch')
            ->label('Record crossmatch result')
            ->icon(Heroicon::OutlinedBeaker)
            ->color('gray')
            ->visible(fn (BloodRequestUnit $record): bool => $this->isOwnRequest() && $record->request?->from_unverified_bsf_id === null && $record->assignedBloodUnit !== null)
            ->disabled(fn (BloodRequestUnit $record): bool => $this->crossmatchBlock($record) !== null)
            ->tooltip(fn (BloodRequestUnit $record): ?string => $this->crossmatchBlock($record))
            ->modalHeading('Record crossmatch result')
            ->modalDescription(fn (BloodRequestUnit $record): string => $this->crossmatchLine($record).' A result cannot be changed afterwards.')
            ->modalSubmitActionLabel('Record result')
            ->modalWidth('lg')
            ->schema(fn (BloodRequestUnit $record): array => [
                // Starts on Compatible, the usual result.
                Radio::make('result')
                    ->label('Result')
                    ->options(['PASSED' => 'Compatible', 'FAILED' => 'Incompatible'])
                    ->default('PASSED')
                    ->inline()
                    ->inlineLabel(false)
                    ->required(),
                Text::make('An incompatible result unlinks this unit and reopens the slot, and it can never be linked to any request of this patient again.')
                    ->color('warning')
                    ->visibleJs("\$get('result') === 'FAILED'"),
                ...BloodUnitWhenFields::make($record->assignedBloodUnit ?? []),
                Textarea::make('notes')
                    ->label('Notes')
                    ->rows(2)
                    ->maxLength(2000),
            ])
            ->extraModalFooterActions(fn (BloodRequestUnit $record): array => [
                Action::make('anotherRequest')
                    ->label('Record for another patient')
                    ->color('gray')
                    ->url(RecordCrossmatch::getUrl(['unit' => $record->assignedBloodUnit?->getKey()])),
            ])
            ->action(fn (BloodRequestUnit $record, array $data) => $this->run(
                $record,
                function (BsfStaffAccount $actor) use ($record, $data): void {
                    try {
                        app(RecordCrossmatchResultAction::class)->handle(
                            $record->assignedBloodUnit,
                            (int) $record->request?->patient_id,
                            (string) $data['result'],
                            $actor,
                            notes: $data['notes'] ?? null,
                            occurredAt: BloodUnitWhenFields::stated($data),
                        );
                    } catch (AuthorizationException $exception) {
                        throw ValidationException::withMessages(['result' => $exception->getMessage()]);
                    }
                },
                ($data['result'] ?? null) === 'PASSED' ? 'Crossmatch recorded: compatible' : 'Crossmatch recorded: incompatible',
            ));
    }

    /** Why the slot's unit cannot be crossmatched with this request's patient now, or null when it can: the wizard's own rule. */
    private function crossmatchBlock(BloodRequestUnit $record): ?string
    {
        $unit = $record->assignedBloodUnit;
        $staff = $this->staff();

        return match (true) {
            $unit === null || $staff === null => 'This slot has no unit to crossmatch.',
            (int) $unit->kept_by_verified_bsf !== (int) $staff->bsf_verified_id => 'Only the facility holding the unit can crossmatch it.',
            $unit->status !== BloodUnitStatus::Stored => 'Only a stored unit can be crossmatched: this one is '.mb_strtolower($unit->status->getLabel()).'.',
            $record->request?->patient === null => 'This request has no patient on the facility\'s list.',
            default => app(CrossmatchPatientFinder::class)->blocker($record->request->patient, $unit),
        };
    }

    /** The unit and the patient the window is about. */
    private function crossmatchLine(BloodRequestUnit $record): string
    {
        $unit = $record->assignedBloodUnit;
        $component = BloodComponent::tryFrom((string) $unit?->component)?->getLabel() ?? (string) $unit?->component;

        return 'Unit '.ShortCode::of((string) $unit?->getKey()).' ('.$unit?->type.($unit?->rh_factor === 'POSITIVE' ? '+' : '-').' '.$component.') with '.($record->request?->patient?->name ?? 'this request\'s patient').'.';
    }

    /** Why units cannot be managed now, or null when they can. */
    private function manageBlock(): ?string
    {
        return $this->getOwnerRecord()->status->isOngoing() ? null : 'This blood request is no longer open.';
    }

    /** Whether this facility made the request: its units go straight onto its slots, where another's take a batch. */
    private function isOwnRequest(): bool
    {
        return (int) $this->getOwnerRecord()->from_verified_bsf_id === (int) $this->staff()?->bsf_verified_id;
    }

    /** The slot's unit's batch, when this facility sends or receives it; null otherwise. */
    private function batchOf(?BloodRequestUnit $record): ?BloodBatch
    {
        $batch = $record?->assignedBloodUnit?->batch;

        return $batch !== null && (BatchResource::isOutbound($batch) || (int) $batch->destination_bsf_id === BatchResource::facilityId())
            ? $batch
            : null;
    }

    private function maySeeHandlingFacility(?BloodRequestUnit $record): bool
    {
        $staff = $this->staff();

        return $record !== null
            && $staff !== null
            && app(BloodRequestVisibility::class)->mayViewHandlingFacility($record, $staff);
    }

    /** What the holding facility reads under a linked unit: "O+ Whole blood · expires Oct 28, 2026 · Stored, unreserved". */
    private function unitSummary(?BloodUnit $unit): ?string
    {
        if ($unit === null) {
            return null;
        }

        return collect([
            BloodRequestDisplay::bloodTypeFor((string) $unit->type, (string) $unit->rh_factor).' '.(BloodComponent::tryFrom((string) $unit->component)?->getLabel() ?? (string) $unit->component),
            $unit->expiration === null ? null : 'expires '.$unit->expiration->format('M j, Y'),
            $unit->standingLabel(),
        ])->filter()->implode(' · ');
    }

    /**
     * Nullable because Filament evaluates a column closure without a record when
     * rendering the header, and a header has no slot to be entitled to anything.
     */
    private function maySeeStanding(?BloodRequestUnit $record): bool
    {
        $staff = $this->staff();

        return $record !== null
            && $staff !== null
            && app(BloodRequestVisibility::class)->mayViewUnitStanding($record, $staff);
    }

    private function staff(): ?BsfStaffAccount
    {
        return Filament::auth()->user()?->bsfStaffAccount;
    }

    /**
     * R5.2, R4.2.7: one item for taking a unit off the slot, and what it asks follows who is looking. The facility
     * holding the unit releases it (the unit page's Release from request); the requesting facility, when the unit
     * comes from another one, declines it. Either way the unit is unlinked and the slot reopens, with a reason.
     */
    private function releaseAction(): Action
    {
        $declines = fn (BloodRequestUnit $record): bool => $this->release()->path($record, $this->staff()) === SlotUnitRelease::DECLINE;

        return Action::make('releaseFromRequest')
            ->label('Release from request')
            ->icon('heroicon-o-link-slash')
            ->color('gray')
            ->modalHeading(fn (BloodRequestUnit $record): string => $declines($record) ? 'Decline this unit?' : 'Release this unit from its request?')
            ->modalDescription(fn (BloodRequestUnit $record): string => $declines($record)
                ? 'The slot reopens for another unit. The request is not closed and the unit is not discarded: it goes back to available inventory.'
                : ReleaseLinkedUnitAction::modalDescription(false))
            ->modalSubmitActionLabel(fn (BloodRequestUnit $record): string => $declines($record) ? 'Decline unit' : 'Release unit')
            ->schema(fn (BloodRequestUnit $record): array => [
                Textarea::make('reason')
                    ->label($declines($record) ? 'Why this unit is not wanted' : 'Reason')
                    ->helperText($declines($record) ? 'Required. The unit is fine: the slot simply reopens for another one.' : null)
                    ->required()
                    ->rows(3)
                    ->maxLength(2000),
            ])
            ->authorize('releaseUnit')
            ->disabled(fn (BloodRequestUnit $record): bool => $this->release()->whyNot($record, $this->staff()) !== null)
            ->tooltip(fn (BloodRequestUnit $record): ?string => $this->release()->whyNot($record, $this->staff()))
            ->action(fn (BloodRequestUnit $record, array $data) => $declines($record)
                ? $this->run(
                    $record,
                    fn (BsfStaffAccount $actor) => app(DeclineRequestUnitAction::class)->handle(
                        slot: $record,
                        reason: (string) $data['reason'],
                        actor: $actor,
                        baseVersion: (int) $record->version,
                    ),
                    'Unit declined',
                )
                : $this->run(
                    $record,
                    fn (BsfStaffAccount $actor) => app(ReleaseLinkedUnitAction::class)->handle(
                        $record->assignedBloodUnit,
                        (string) $data['reason'],
                        $actor,
                        baseVersion: (int) $record->assignedBloodUnit->version,
                    ),
                    'Unit released from its request',
                ));
    }

    private function release(): SlotUnitRelease
    {
        return app(SlotUnitRelease::class);
    }

    private function cancelAction(): Action
    {
        return Action::make('cancel')
            ->label('Cancel this slot')
            ->color('danger')
            ->requiresConfirmation()
            ->schema([
                Textarea::make('reason')
                    ->label('Reason')
                    ->required()
                    ->rows(3)
                    ->maxLength(2000),
            ])
            ->modalHeading('Cancel this slot?')
            ->modalDescription('The slot is closed and the request is no longer expecting a unit for it. Any unit currently linked is returned to available inventory.')
            ->action(fn (BloodRequestUnit $record, array $data) => $this->run(
                $record,
                fn (BsfStaffAccount $actor) => app(CancelRequestUnitAction::class)->handle(
                    slot: $record,
                    reason: RequestUnitAction::RequesterCancelled,
                    actor: $actor,
                    baseVersion: (int) $record->version,
                    note: (string) $data['reason'],
                ),
                'Slot cancelled',
            ))
            ->authorize('cancelUnit');
    }

    /**
     * Surface a refusal as a message rather than a dead modal. The action has
     * already enforced the gate, so reaching here means the record changed
     * underneath the page or the caller reached the action directly.
     *
     * @param  callable(BsfStaffAccount): mixed  $operation
     */
    private function run(BloodRequestUnit $slot, callable $operation, string $successTitle): void
    {
        $actor = Filament::auth()->user()?->bsfStaffAccount;

        if ($actor === null) {
            throw new \LogicException('No BSF staff account is available for the current user.');
        }

        try {
            $operation($actor);
        } catch (ValidationException $exception) {
            Notification::make()
                ->danger()
                ->title('Unable to record that decision')
                ->body(collect($exception->errors())->flatten()->first())
                ->send();

            return;
        }

        Notification::make()->success()->title($successTitle)->send();

        // The request's status and buttons may have moved with the slot.
        $this->dispatch('blood-request-slot-changed');
    }

    /** An action on the request above (publish, emergency, correction): the slots are read again. */
    #[On('blood-request-changed')]
    public function onRequestChanged(): void
    {
        // Nothing to do: the round trip re-renders the table.
    }
}
