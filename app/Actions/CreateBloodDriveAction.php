<?php

namespace App\Actions;

use App\Enums\BloodDriveAction;
use App\Enums\BsfStaffRole;
use App\Models\BloodDrive;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Services\BloodDrives\BloodDriveNotifier;
use App\Services\BloodDriveTimelineRecorder;
use App\Support\BloodDriveSchedule;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * R5.3 - a facility hosts a blood drive.
 *
 * R5.3-EX1: any verified BSF may host, `BLOOD_BANK` or `BLOOD_STATION`.
 * Hosting is organisational only, so the two kinds are treated identically
 * here. What a station may not do is *record* a donation, and that gate is
 * already the bank-only axis in StartDonationAttemptAction (R4.4) - collection
 * at a station-hosted drive happens through a partner blood bank, which the
 * link guard in BloodDriveLinkGuard then checks for real participation.
 *
 * R5.3-EX2: creation is a mutating action, so it needs an ADMINISTRATOR at the
 * host. The `created_by` column carries a "must be ADMIN" comment, so the row
 * records the administrator who is actually allowed to make it.
 *
 * `end` must be after `start`. R5.3 never says so in those words, but the
 * derived state is unusable if the window is inverted - a drive whose `end` has
 * passed reads as finished while its `start` is still in the future - and every
 * one of EX5/EX9/EX11/EX12 depends on that reading being coherent.
 *
 * The `CREATED` timeline row is written here (R5.3-TAC5) in the same
 * transaction as the drive itself, so a drive cannot exist without the history
 * of its own existence. A rolled-back creation takes the row with it.
 */
class CreateBloodDriveAction
{
    public function __construct(
        private readonly BloodDriveTimelineRecorder $timeline,
        private readonly BloodDriveNotifier $notifier,
    ) {}

    /**
     * @param  array{start: mixed, end: mixed, venue_name: mixed, venue_latitude: mixed, venue_longitude: mixed, complete_address: mixed, organization_partners?: mixed, banner_path?: mixed}  $data
     *
     * @throws AuthorizationException when the actor is not an ADMINISTRATOR at the host facility
     * @throws ValidationException on an inverted or absent window, or missing location fields
     */
    public function handle(BsfVerified $host, array $data, BsfStaffAccount $actor): BloodDrive
    {
        $this->authorize($host, $actor);

        $validated = Validator::make($data, [
            'start' => ['required', 'date'],
            'end' => ['required', 'date'],
            // R3.6: the venue is a pin plus a geocoded address, and the map
            // picker already bounds the coordinates to the Philippines. These
            // three are re-checked here because the action is reachable from
            // outside the form, and a drive with no location is unusable.
            'venue_name' => ['required', 'string', 'max:255'],
            'venue_latitude' => ['required', 'numeric'],
            'venue_longitude' => ['required', 'numeric'],
            'complete_address' => ['required', 'string', 'max:255'],
            // R5.3-EX4: organization partners are names only - a JSON field, no
            // accounts and no accept/decline state, so nothing to resolve here.
            'organization_partners' => ['nullable', 'array'],
            'organization_partners.*' => ['string', 'max:255'],
            'banner_path' => ['nullable', 'string', 'max:255'],
        ])->validate();

        // R5.3: announced ahead of time (not in the past), 1 to 24 hours long.
        BloodDriveSchedule::assertValid(Carbon::parse($validated['start']), Carbon::parse($validated['end']));

        return DB::transaction(function () use ($host, $validated, $actor): BloodDrive {
            $drive = BloodDrive::query()->create([
                'venue_name' => $validated['venue_name'],
                'venue_latitude' => $validated['venue_latitude'],
                'venue_longitude' => $validated['venue_longitude'],
                'complete_address' => $validated['complete_address'],
                'start' => $validated['start'],
                'end' => $validated['end'],
                'organization_partners' => $validated['organization_partners'] ?? null,
                'banner_path' => $validated['banner_path'] ?? null,
                'headed_by_verified_bsf' => $host->getKey(),
                'created_by' => $actor->getKey(),
            ]);

            $this->timeline->record($drive, BloodDriveAction::Created, $actor);

            // R5.3-AC1: every donor eligible by this drive's date, once. Inside
            // the transaction, so a drive that never commits never announces
            // itself. The 5PM day-before reminder re-runs the same resolution
            // against whatever is true then, rather than replaying this list.
            $this->notifier->remindEligibleDonors($drive);

            return $drive->refresh();
        });
    }

    private function authorize(BsfVerified $host, BsfStaffAccount $actor): void
    {
        $actor->loadMissing('bsfVerified');

        if (
            ! $actor->isActive()
            || $actor->role !== BsfStaffRole::Administrator->value
            || (int) $host->getKey() !== (int) $actor->bsf_verified_id
        ) {
            throw new AuthorizationException(
                'Only an administrator of the hosting facility can create a blood drive.'
            );
        }
    }
}
