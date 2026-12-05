<?php

namespace App\Services\Facilities\Decommission;

use App\Enums\BloodDriveAction;
use App\Models\BloodDrive;
use App\Models\BloodDriveBsfPartner;
use App\Models\BsfVerified;
use App\Models\FacilityDecommission;
use App\Services\BloodDrives\BloodDriveNotifier;
use App\Services\BloodDriveTimelineRecorder;
use App\Services\Facilities\DecommissionStep;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * R3.1: the facility's drives that have not started are cancelled, with the usual notices, and it is removed as a partner
 * of other facilities' upcoming drives (an accepted partnership is a withdrawal, a pending invitation a decline), which
 * tells the host. A drive that has started has happened and is left to end, as a drive's own rules say.
 */
class CancelDrivesStep implements DecommissionStep
{
    public function __construct(
        private readonly BloodDriveTimelineRecorder $timeline,
        private readonly BloodDriveNotifier $notifier,
    ) {}

    public function key(): string
    {
        return 'drives';
    }

    public function settle(BsfVerified $facility, FacilityDecommission $run): array
    {
        $cancelled = 0;
        $removed = 0;
        $name = (string) $facility->display_name;

        $hosted = BloodDrive::query()
            ->where('headed_by_verified_bsf', $facility->getKey())
            ->notCancelled()
            ->upcoming()
            ->orderBy('id')
            ->pluck('id');

        foreach ($hosted as $id) {
            DB::transaction(function () use ($id, $name, &$cancelled): void {
                $drive = BloodDrive::query()->whereKey($id)->lockForUpdate()->first();

                if ($drive === null || $drive->isCancelled() || $drive->hasStarted()) {
                    return;
                }

                // R5.3-TAC7 names the cancelling staff member; a decommission has none, so the drive is cancelled by nobody.
                $drive->cancelled_at = now();
                $drive->cancelled_by = null;
                $drive->version = $drive->version + 1;
                $drive->save();

                $this->timeline->record($drive, BloodDriveAction::Cancelled, null, null, "Cancelled: the hosting facility, {$name}, was decommissioned.");
                $this->notifier->notifyCombined('DRIVE_CANCELLED', $drive);

                $cancelled++;
            });
        }

        $partnerships = BloodDriveBsfPartner::query()
            ->where('partner_bsf_id', $facility->getKey())
            ->whereHas('drive', fn (Builder $drive): Builder => $drive->notCancelled()->upcoming())
            ->orderBy('id')
            ->pluck('id');

        foreach ($partnerships as $id) {
            DB::transaction(function () use ($id, $facility, $name, &$removed): void {
                $row = BloodDriveBsfPartner::query()->whereKey($id)->lockForUpdate()->first();
                $drive = $row?->drive;

                if ($row === null || $drive === null || $drive->isCancelled() || $drive->hasStarted()) {
                    return;
                }

                $accepted = $row->isAccepted();

                $this->timeline->record(
                    $drive,
                    $accepted ? BloodDriveAction::InvitedBsfWithdrawn : BloodDriveAction::InvitedBsfDeclined,
                    null,
                    $facility,
                    "Removed as a partner: {$name} was decommissioned.",
                );

                // Before the delete: the row is what the notice names the facility from.
                $this->notifier->notifyHostOfPartnerOutcome($drive, $accepted ? 'DRIVE_PARTNER_WITHDRAWN' : 'DRIVE_PARTNER_DECLINED', $facility);

                $row->delete();

                $removed++;
            });
        }

        return ['drives_cancelled' => $cancelled, 'partnerships_removed' => $removed];
    }
}
