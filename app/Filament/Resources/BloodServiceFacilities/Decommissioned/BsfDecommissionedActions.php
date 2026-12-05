<?php

namespace App\Filament\Resources\BloodServiceFacilities\Decommissioned;

use App\Enums\BsfStatus;
use App\Enums\FacilityDecommissionStatus;
use App\Filament\Resources\Audit\AuditTrailAction;
use App\Jobs\DecommissionFacilityJob;
use App\Models\BsfVerified;
use App\Models\FacilityDecommission;
use App\Services\AuditService;
use App\Services\Notifications\FacilityAudience;
use App\Services\Notifications\NotificationService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;

/**
 * R3.1: what an app admin does to a decommissioned facility, on its list's rows and on its page.
 */
class BsfDecommissionedActions
{
    /** @return list<Action> */
    public static function all(): array
    {
        return [AuditTrailAction::forFacility(), self::resume(), self::reinstate()];
    }

    // R3.1: a stopped run is carried on from where it stopped, never started over.
    public static function resume(): Action
    {
        return Action::make('resume')
            ->label('Resume')
            ->icon(Heroicon::OutlinedPlay)
            // Gray while there is nothing to resume, so the amber does not suggest it can be used.
            ->color(fn (BsfVerified $record): string => self::resumeBlockedReason($record) === null ? 'warning' : 'gray')
            ->requiresConfirmation()
            ->modalDescription('Carries the decommission on from where it stopped. What is already settled is not done twice.')
            // One or the other: Resume while the decommission is unfinished, Reinstate once it has finished.
            ->visible(fn (BsfVerified $record): bool => FacilityDecommission::unfinishedFor($record) !== null)
            ->disabled(fn (BsfVerified $record): bool => self::resumeBlockedReason($record) !== null)
            ->tooltip(fn (BsfVerified $record): ?string => self::resumeBlockedReason($record))
            ->action(function (BsfVerified $record): void {
                $reason = self::resumeBlockedReason($record);
                $run = FacilityDecommission::unfinishedFor($record);

                if ($reason !== null || $run === null) {
                    Notification::make()->danger()->title('Not resumed')->body($reason ?? 'Its decommission is not stopped.')->send();

                    return;
                }

                $run->update(['status' => FacilityDecommissionStatus::Running, 'last_error' => null]);
                DecommissionFacilityJob::dispatch($run->getKey())->afterCommit();

                $record->unsetRelation('latestDecommission');

                Notification::make()->success()->title('Decommissioning resumed')
                    ->body('It carries on in the background; you are told when it finishes.')->send();
            });
    }

    /** Why Resume cannot be used now, for the button's hover and for the refusal; null when the run is stopped. */
    public static function resumeBlockedReason(BsfVerified $facility): ?string
    {
        return match (FacilityDecommission::unfinishedFor($facility)?->status) {
            FacilityDecommissionStatus::Failed => null,
            FacilityDecommissionStatus::Running => 'Its decommission is still under way, not stopped.',
            default => 'Its decommission is not stopped, so there is nothing to resume.',
        };
    }

    public static function reinstate(): Action
    {
        return Action::make('reinstate')
            ->label('Reinstate')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('success')
            ->requiresConfirmation()
            // R3.1: not while the decommission is under way or stopped (Resume is offered then instead); reinstating
            // would put the facility back in the middle of being emptied. The refusal below is for a request that
            // arrives after the run was resumed.
            ->visible(fn (BsfVerified $record): bool => FacilityDecommission::unfinishedFor($record) === null)
            ->action(function (
                BsfVerified $record,
                AuditService $audits,
                NotificationService $notifications,
                FacilityAudience $audience,
            ): void {
                if (FacilityDecommission::unfinishedFor($record) !== null) {
                    Notification::make()->danger()->title('Not reinstated')
                        ->body('Its decommission has not finished.')->send();

                    return;
                }

                DB::transaction(function () use ($record, $audits, $notifications, $audience): void {
                    $fromStatus = $record->status;
                    $record->update(['status' => BsfStatus::Active]);

                    $record->bsf->increment('version');
                    $record->increment('version');

                    $audits->record(
                        code: 'FACILITY_REACTIVATED',
                        subjectType: 'blood_service_facilities',
                        subjectId: $record->bsf_id,
                        description: "Reinstated BSF {$record->display_name}",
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
            });
    }
}
