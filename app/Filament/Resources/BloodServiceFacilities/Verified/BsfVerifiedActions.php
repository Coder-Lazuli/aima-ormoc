<?php

namespace App\Filament\Resources\BloodServiceFacilities\Verified;

use App\Actions\ChangeFacilityKindAction;
use App\Actions\StartFacilityDecommissionAction;
use App\Enums\BsfKind;
use App\Enums\BsfStatus;
use App\Filament\Forms\TypedNameConfirmation;
use App\Filament\Resources\BloodServiceFacilities\Verified\Pages\ViewBsfVerified;
use App\Models\BsfVerified;
use App\Services\AuditService;
use App\Services\Facilities\FacilityInFlight;
use App\Services\Notifications\FacilityAudience;
use App\Services\Notifications\NotificationService;
use App\Support\CurrentUser;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R3.1: what an app admin does to a verified facility, as buttons on its details page (the list rows only open it).
 * Each is audited and tells the facility's administrators, and the page is read again after it so it shows the result.
 */
class BsfVerifiedActions
{
    /** @return list<Action> */
    public static function all(): array
    {
        return [self::changeKind(), self::suspend(), self::reactivate(), self::decommission()];
    }

    public static function suspend(): Action
    {
        return Action::make('suspend')
            ->label('Suspend')
            ->icon(Heroicon::OutlinedPauseCircle)
            ->color('warning')
            ->requiresConfirmation()
            ->modalDescription(fn (BsfVerified $record): string => 'Its staff cannot sign in. Nothing is cancelled or moved: what it has in flight waits until it is reactivated. '.app(FacilityInFlight::class)->summary($record))
            ->visible(fn (BsfVerified $record): bool => $record->status === BsfStatus::Active)
            ->action(function (
                BsfVerified $record,
                ViewBsfVerified $livewire,
                AuditService $audits,
                NotificationService $notifications,
                FacilityAudience $audience,
            ): void {
                DB::transaction(function () use ($record, $audits, $notifications, $audience): void {
                    $fromStatus = $record->status;
                    $record->update(['status' => BsfStatus::Suspended]);

                    $record->bsf->increment('version');
                    $record->increment('version');

                    $audits->record(
                        code: 'FACILITY_SUSPENDED',
                        subjectType: 'blood_service_facilities',
                        subjectId: $record->bsf_id,
                        description: "Suspended BSF {$record->display_name}",
                    );

                    $notifications->create(
                        code: 'FACILITY_SUSPENDED',
                        payload: [
                            'facility_id' => $record->bsf_id,
                            'from_status' => $fromStatus->value,
                            'to_status' => BsfStatus::Suspended->value,
                        ],
                        recipients: $audience->for($record, administratorsOnly: true),
                    );
                });

                self::reload($livewire);
            });
    }

    public static function reactivate(): Action
    {
        return Action::make('reactivate')
            ->label('Reactivate')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('success')
            ->requiresConfirmation()
            ->visible(fn (BsfVerified $record): bool => $record->status === BsfStatus::Suspended)
            ->action(function (
                BsfVerified $record,
                ViewBsfVerified $livewire,
                AuditService $audits,
                NotificationService $notifications,
                FacilityAudience $audience,
            ): void {
                DB::transaction(function () use ($record, $audits, $notifications, $audience): void {
                    $fromStatus = $record->status;
                    $record->update(['status' => BsfStatus::Active]);

                    $record->bsf->increment('version');
                    $record->increment('version');

                    $audits->record(
                        code: 'FACILITY_REACTIVATED',
                        subjectType: 'blood_service_facilities',
                        subjectId: $record->bsf_id,
                        description: "Reactivated BSF {$record->display_name}",
                        details: ['from_status' => $fromStatus->value],
                    );

                    $notifications->create(
                        code: 'FACILITY_REACTIVATED',
                        payload: [
                            'facility_id' => $record->bsf_id,
                            'from_status' => $fromStatus->value,
                            'to_status' => BsfStatus::Active->value,
                        ],
                        recipients: $audience->for($record, administratorsOnly: true),
                    );
                });

                self::reload($livewire);
            });
    }

    public static function changeKind(): Action
    {
        return Action::make('changeKind')
            // Said as the move it is: a station becomes a bank (up), a bank becomes a station (down).
            ->label(fn (BsfVerified $record): string => self::otherKind($record) === BsfKind::BloodBank ? 'Promote to blood bank' : 'Demote to blood station')
            ->icon(fn (BsfVerified $record): Heroicon => self::otherKind($record) === BsfKind::BloodBank ? Heroicon::OutlinedArrowUpCircle : Heroicon::OutlinedArrowDownCircle)
            ->color('gray')
            ->visible(fn (BsfVerified $record): bool => $record->status !== BsfStatus::Decommissioned)
            ->modalHeading(fn (BsfVerified $record): string => 'Change '.$record->display_name.' to a '.strtolower(self::otherKind($record)->getLabel()).'?')
            ->modalDescription(fn (BsfVerified $record): string => self::kindChangeDescription($record))
            ->modalSubmitActionLabel(fn (BsfVerified $record): string => self::otherKind($record) === BsfKind::BloodBank ? 'Promote' : 'Demote')
            ->schema([TypedNameConfirmation::make()])
            ->action(function (BsfVerified $record, ViewBsfVerified $livewire, array $data, ChangeFacilityKindAction $change): void {
                $admin = CurrentUser::resolve()?->appAdminAccount;

                try {
                    $changed = $change->handle($record, $admin, (string) $data['facility_name']);
                } catch (ValidationException $exception) {
                    Notification::make()->danger()->title('Kind not changed')
                        ->body((string) collect($exception->errors())->flatten()->first())->send();

                    return;
                }

                self::reload($livewire);

                Notification::make()->success()->title('Kind changed')
                    ->body($record->display_name.' is now a '.strtolower($changed['to']->getLabel()).'.'
                        .($changed['attempts'] === 0 ? '' : " {$changed['attempts']} open donation ".($changed['attempts'] === 1 ? 'attempt was' : 'attempts were').' cancelled.'))
                    ->send();
            });
    }

    public static function decommission(): Action
    {
        return Action::make('decommission')
            ->label('Decommission')
            ->icon(Heroicon::OutlinedPower)
            ->color('danger')
            ->visible(fn (BsfVerified $record): bool => $record->status !== BsfStatus::Decommissioned)
            ->modalHeading(fn (BsfVerified $record): string => 'Decommission '.$record->display_name.'?')
            ->modalDescription(function (BsfVerified $record): string {
                $inFlight = app(FacilityInFlight::class);
                $deferred = $inFlight->lastingDeferrals($record);

                return 'This ends the facility\'s part in the network, and it cannot be undone: its staff cannot sign in, open donation attempts and requests are cancelled, its units are discarded or transferred out of the system, and its drives are cancelled. '
                    .$inFlight->summary($record)
                    .($deferred === 0 ? '' : " {$deferred} ".($deferred === 1 ? 'donor it deferred indefinitely or permanently stays' : 'donors it deferred indefinitely or permanently stay').' deferred, and nobody can lift '.($deferred === 1 ? 'it' : 'them').'.');
            })
            ->modalSubmitActionLabel('Decommission')
            ->schema([TypedNameConfirmation::make()])
            ->action(function (BsfVerified $record, ViewBsfVerified $livewire, array $data, StartFacilityDecommissionAction $start): void {
                $admin = CurrentUser::resolve()?->appAdminAccount;

                try {
                    $start->handle($record, $admin, (string) $data['facility_name']);
                } catch (ValidationException $exception) {
                    Notification::make()->danger()->title('Not decommissioned')
                        ->body((string) collect($exception->errors())->flatten()->first())->send();

                    return;
                }

                Notification::make()->success()->title('Decommissioning started')
                    ->body($record->display_name.' is decommissioned and no longer offered anywhere. The rest finishes in the background.')->send();

                // It has left this list, so its page is no longer here to show: go back to the list.
                $livewire->redirect(BsfVerifiedResource::getUrl('index'));
            });
    }

    /** The record is read again, so the page shows the result. */
    private static function reload(ViewBsfVerified $livewire): void
    {
        $livewire->getRecord()->refresh();
    }

    private static function otherKind(BsfVerified $facility): BsfKind
    {
        return $facility->kind === BsfKind::BloodBank ? BsfKind::BloodStation : BsfKind::BloodBank;
    }

    /** R3.1: what the change does, in the admin's words, before they type the name. */
    private static function kindChangeDescription(BsfVerified $facility): string
    {
        if (self::otherKind($facility) === BsfKind::BloodBank) {
            return 'Its staff and administrators get the Donors and Donations pages and can record donations. Every public alert is turned on. It has no donation hours until they are set.';
        }

        $inFlight = app(FacilityInFlight::class);
        $attempts = $inFlight->counts($facility)[FacilityInFlight::ATTEMPTS];
        $deferred = $inFlight->lastingDeferrals($facility);

        return 'Its staff and administrators lose the Donors and Donations pages at once, and its donor records cannot be opened while it is a blood station. '
            .($attempts === 0 ? 'It has no open donation attempts.' : "{$attempts} open donation ".($attempts === 1 ? 'attempt is' : 'attempts are').' cancelled.')
            .' Its donation hours are cleared.'
            .($deferred === 0 ? '' : " {$deferred} ".($deferred === 1 ? 'donor it deferred indefinitely or permanently stays' : 'donors it deferred indefinitely or permanently stay').' deferred until it is a blood bank again.');
    }
}
