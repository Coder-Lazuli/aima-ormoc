<?php

namespace App\Actions;

use App\Enums\BloodDriveAction;
use App\Enums\BsfStaffRole;
use App\Models\BloodDrive;
use App\Models\BsfStaffAccount;
use App\Services\BloodDrives\BloodDriveNotifier;
use App\Services\BloodDriveTimelineRecorder;
use App\Services\Notifications\NotificationRecipient;
use App\Support\BloodDriveSchedule;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * R5.3-EX12: the schedule, venue, and organization partners of a drive.
 *
 * Three fields, three separate timeline actions, and gates they all share:
 * the drive must be editable at all. R5.3-EX12 makes that independent
 * conditions, and they are checked separately rather than collapsed:
 *
 *  - **no donation attempt or blood unit links to the drive** (`hasLinks()`), and
 *  - **the drive has not started** (`hasStarted()`): once it has, nothing about it can
 *    be changed and cancelling is the only option left (drafted R5.3, replacing "has
 *    not finished" for all three fields).
 *
 * Any one alone blocks the edit. Collapsing them into "editable" would make
 * it impossible to say afterwards which rule refused.
 *
 * A new schedule is also held to the schedule rules (`BloodDriveSchedule`): not in
 * the past, 1 to 24 hours long.
 *
 * A schedule or venue edit clears every `willing` row on the drive in the same
 * transaction (R5.3-EX12's second half). That is not a side effect to be
 * careful with - a donor who voted for a drive at the old date has not voted for
 * the drive at the new one, and leaving the row would assert otherwise. An
 * organization-partner edit clears nothing, because R5.3-EX12 scopes the
 * clearing to schedule and venue only.
 *
 * The OCC check (R5.3-TAC17) is a compare-and-set on `version` inside the
 * transaction rather than a read-then-write, because the race this guards is
 * against a *first link* bumping the same column concurrently. A plain read
 * followed by a save would let both writers win; the `where ... and version`
 * update lets exactly one, and the loser is told to re-read.
 */
class UpdateBloodDriveAction
{
    public function __construct(
        private readonly BloodDriveTimelineRecorder $timeline,
        private readonly BloodDriveNotifier $notifier,
    ) {}

    /**
     * @param  array{start?: mixed, end?: mixed, venue_name?: mixed, venue_latitude?: mixed, venue_longitude?: mixed, complete_address?: mixed, organization_partners?: mixed, banner_path?: mixed}  $data
     *
     * @throws AuthorizationException when the actor is not an ADMINISTRATOR at the host facility
     * @throws ValidationException on a frozen drive, a stale version, or bad input
     */
    public function handle(
        BloodDrive $drive,
        array $data,
        BsfStaffAccount $actor,
        ?int $baseVersion = null,
    ): BloodDrive {
        $this->authorize($drive, $actor);

        $validated = Validator::make($data, [
            'start' => ['sometimes', 'date'],
            'end' => ['sometimes', 'date'],
            'venue_name' => ['sometimes', 'string', 'max:255'],
            'venue_latitude' => ['sometimes', 'numeric'],
            'venue_longitude' => ['sometimes', 'numeric'],
            'complete_address' => ['sometimes', 'string', 'max:255'],
            'organization_partners' => ['sometimes', 'nullable', 'array'],
            'organization_partners.*' => ['string', 'max:255'],
            'banner_path' => ['sometimes', 'nullable', 'string', 'max:255'],
        ])->validate();

        // R5.3-EX12: frozen once finished, whatever else is or is not linked.
        if ($drive->isFinished()) {
            throw ValidationException::withMessages([
                'start' => 'A finished blood drive can no longer be edited.',
            ]);
        }

        // R5.3: once started, nothing about a drive can be changed. Cancelling is the only
        // option left (CancelBloodDriveAction), so this is not a postponement rule but a gate.
        $this->assertNotStarted($drive);

        // A changed window is judged as a whole against the start and end that will be in
        // force: the new ones, or the drive's own where only one moves. The start is only held
        // to "not in the past" when it is the one being set.
        if (isset($validated['start']) || isset($validated['end'])) {
            BloodDriveSchedule::assertValid(
                Carbon::parse($validated['start'] ?? $drive->start),
                Carbon::parse($validated['end'] ?? $drive->end),
                checkStart: isset($validated['start']),
            );
        }

        // R5.3-EX13: organization partners become immutable once finished, and
        // the check above is what makes that true - so this is a consequence of
        // the same rule rather than a second one.

        // The venue is a pin plus a geocoded address (R3.6), so a change to any
        // one of them is a change to the venue as a whole.
        $venueKeys = ['venue_name', 'venue_latitude', 'venue_longitude', 'complete_address'];

        $changes = array_intersect_key($validated, array_flip([
            'start',
            'end',
            'organization_partners',
            'banner_path',
            ...$venueKeys,
        ]));

        if ($changes === []) {
            return $drive;
        }

        // R5.3-EX12: schedule and venue are frozen the moment anything links to
        // the drive, while organization partners are not.
        $touchesScheduleOrVenue = array_key_exists('start', $changes)
            || array_key_exists('end', $changes)
            || array_intersect_key($changes, array_flip($venueKeys)) !== [];

        return $this->persistChanges($drive, $changes, $actor, $baseVersion, $touchesScheduleOrVenue);
    }

    /**
     * Keep version checking, mutation, timeline writes, and notifications in
     * the same transaction so a failed update cannot leave partial side effects.
     *
     * @param  array<string, mixed>  $changes
     */
    private function persistChanges(
        BloodDrive $drive,
        array $changes,
        BsfStaffAccount $actor,
        ?int $baseVersion,
        bool $touchesScheduleOrVenue,
    ): BloodDrive {
        return DB::transaction(function () use ($drive, $changes, $actor, $baseVersion, $touchesScheduleOrVenue): BloodDrive {
            $locked = $this->lockAndVersionCheck($drive, $baseVersion);

            // Judged on the locked row, which is the one that is written.
            $this->assertNotStarted($locked);

            // R5.3-EX12: checked under the row lock, where a concurrent first link
            // (which takes the same lock) can no longer slip in behind it.
            if ($touchesScheduleOrVenue && $locked->hasLinks()) {
                throw ValidationException::withMessages([
                    'start' => 'The schedule and venue of a blood drive cannot be changed once a donation or unit is linked to it.',
                ]);
            }

            // Capture before clearing the vote rows; the notification audience
            // must include voters who are not otherwise eligible by drive date.
            $capturedWilling = $touchesScheduleOrVenue
                ? $this->notifier->willingRecipients($locked)
                : null;

            $locked->fill($changes);
            $bannerChanged = $locked->isDirty('banner_path');
            $locked->version = $locked->version + 1;
            $locked->save();

            if ($touchesScheduleOrVenue) {
                $this->recordScheduleOrVenueChange($locked, $changes, $actor, $capturedWilling);
            } elseif (array_key_exists('organization_partners', $changes)) {
                $this->timeline->record($locked, BloodDriveAction::OrgPartnersUpdated, $actor);
            }

            // R5.3: the cover photo is a drive edit like any other, so it is on the timeline; no donor is told.
            if ($bannerChanged) {
                $this->timeline->record($locked, BloodDriveAction::BannerChanged, $actor);
            }

            return $locked->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $changes
     * @param  list<NotificationRecipient>|null  $capturedWilling
     */
    private function recordScheduleOrVenueChange(
        BloodDrive $drive,
        array $changes,
        BsfStaffAccount $actor,
        ?array $capturedWilling,
    ): void {
        $drive->willingDonors()->delete();

        // Each kind of change is its own timeline entry (R5.3-TAC5); one
        // notification covers them.
        if (array_key_exists('start', $changes) || array_key_exists('end', $changes)) {
            $this->timeline->record($drive, BloodDriveAction::Postponed, $actor);
        }

        if (array_intersect_key($changes, array_flip(['venue_name', 'venue_latitude', 'venue_longitude', 'complete_address'])) !== []) {
            $this->timeline->record($drive, BloodDriveAction::VenueChanged, $actor);
        }

        if (array_key_exists('organization_partners', $changes)) {
            $this->timeline->record($drive, BloodDriveAction::OrgPartnersUpdated, $actor);
        }
        $this->notifier->notifyCombined('DRIVE_RESCHEDULED', $drive->refresh(), $capturedWilling);
    }

    /**
     * R5.3: a drive that has started cannot be changed in any way but cancelled.
     *
     * @throws ValidationException
     */
    private function assertNotStarted(BloodDrive $drive): void
    {
        if ($drive->hasStarted()) {
            throw ValidationException::withMessages([
                'start' => 'A blood drive that has started can no longer be changed.',
            ]);
        }
    }

    /**
     * R5.3-TAC17's compare-and-set. The row is locked *and* the version is
     * compared, because the loser of a concurrent first-link race still has to
     * be told to re-read rather than silently overwriting.
     *
     * @throws ValidationException
     */
    private function lockAndVersionCheck(BloodDrive $drive, ?int $baseVersion): BloodDrive
    {
        $locked = BloodDrive::query()->whereKey($drive->getKey())->lockForUpdate()->firstOrFail();

        if ($baseVersion !== null && (int) $baseVersion !== (int) $locked->version) {
            throw ValidationException::withMessages([
                'version' => 'This blood drive was modified by another user. Please refresh and try again.',
            ]);
        }

        return $locked;
    }

    /**
     * R5.3-EX2: only the host's own administrator may change a drive.
     *
     * @throws AuthorizationException
     */
    private function authorize(BloodDrive $drive, BsfStaffAccount $actor): void
    {
        $actor->loadMissing('bsfVerified');

        if (
            ! $actor->isActive()
            || $actor->role !== BsfStaffRole::Administrator->value
            || (int) $drive->headed_by_verified_bsf !== (int) $actor->bsf_verified_id
        ) {
            throw new AuthorizationException(
                'Only an administrator of the hosting facility can change a blood drive.'
            );
        }
    }
}
