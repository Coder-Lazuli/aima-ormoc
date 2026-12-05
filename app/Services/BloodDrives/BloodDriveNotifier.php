<?php

namespace App\Services\BloodDrives;

use App\Enums\AccountRole;
use App\Enums\DonorNotificationGroup;
use App\Models\BloodDrive;
use App\Models\BsfVerified;
use App\Models\Donor;
use App\Services\Notifications\FacilityAudience;
use App\Services\Notifications\NotificationRecipient;
use App\Services\Notifications\NotificationService;

/**
 * R5.3: the `DRIVE_*` notification audiences.
 *
 * Two audience shapes, and they are not the same problem twice:
 *
 *  - **Donor audiences** (`DRIVE_REMINDER`, `DRIVE_RESCHEDULED`,
 *    `DRIVE_CANCELLED`, `DRIVE_CANCELLATION_REVERTED`) resolve through
 *    {@see Donor::scopeEligibleByDriveDate()}, pointed at the drive's own
 *    `start`. That is R5.3-TAC's "eligible by the drive's date" verbatim, and
 *    reusing the scope rather than restating it is the point: a 90-day interval
 *    rule written twice is a rule that will eventually disagree with itself.
 *
 *  - **Facility audiences** (`DRIVE_PARTNER_INVITED` to the invited facility's
 *    administrators; the three partner-outcome types to the *host's*) go through
 *    {@see FacilityAudience}, the same resolver R3.1 and R3.3 already use. Who
 *    counts as an administrator is not re-decided here.
 *
 * Every firing re-evaluates eligibility rather than replaying a creation-time
 * list (R5.3-AC1): a donor who becomes eligible between the drive being created
 * and the 5PM day-before reminder is caught by the second firing, which is the
 * whole difference between AC1 and a filtered repeat of the first.
 *
 * `donor_operational_notif_break` is honoured for the donor half, because all
 * five types are `OPERATIONAL` and R6.3 states the suppression as a property of
 * the category rather than of any one type.
 *
 * Audiences are plain lists, matching `FacilityAudience::for()` and
 * `NotificationService::create()`, which takes an iterable. NotificationService
 * deduplicates by user, so a donor who is both eligible-by-date and a voter is
 * reached once rather than twice without this class having to merge by id.
 */
class BloodDriveNotifier
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly FacilityAudience $facilityAudience,
    ) {}

    /**
     * R5.3-AC1: every donor eligible by the drive's date, on creation and again
     * at 5PM the day before. One method for both firings, so they cannot drift.
     */
    public function remindEligibleDonors(BloodDrive $drive): void
    {
        $this->notify('DRIVE_REMINDER', $drive, $this->eligibleDonors($drive, DonorNotificationGroup::DriveAnnouncements));
    }

    /**
     * R5.3-AC2/AC3: the combined audience for a schedule change, a venue change,
     * a cancellation and a cancellation reversal - eligible-by-date donors, plus
     * everyone who had voted, plus accepted partners' administrators.
     *
     * `$capturedWilling` exists for R5.3-AC2's "captured before it is cleared". A
     * reschedule deletes every `willing` row on the drive in the same transaction
     * (EX12), so an audience resolved after the delete reaches nobody at all. A
     * caller about to clear takes {@see willingRecipients()} first and passes the
     * result here; cancelling clears nothing, so it passes nothing.
     *
     * @param  list<NotificationRecipient>|null  $capturedWilling
     */
    public function notifyCombined(
        string $code,
        BloodDrive $drive,
        ?array $capturedWilling = null,
    ): void {
        $recipients = array_merge(
            // The Drive changes switch applies to the eligible half only: a donor who marked themselves willing is
            // told about that drive's changes whatever it says (R6.4).
            $this->eligibleDonors($drive, DonorNotificationGroup::DriveChanges),
            $capturedWilling ?? $this->willingRecipients($drive),
            $this->acceptedPartnerAdmins($drive),
        );

        $this->notify($code, $drive, $recipients);
    }

    /**
     * R5.3-AC2's "captured before it is cleared", exposed for a caller that is
     * about to delete those rows.
     *
     * @return list<NotificationRecipient>
     */
    public function willingRecipients(BloodDrive $drive): array
    {
        return $drive->willingDonorsWithActiveAccounts()
            ->with(['donorAccount.user', 'donorAccount.operationalNotifBreak'])
            ->get()
            // The same OPERATIONAL suppression as the eligible half, read off the
            // already-loaded break rather than by a query per row.
            ->reject(fn ($vote): bool => $vote->donorAccount?->operationalNotifBreak?->isRunning() ?? false)
            ->map(fn ($vote): ?NotificationRecipient => $vote->donorAccount?->user === null
                ? null
                : new NotificationRecipient($vote->donorAccount->user, AccountRole::Donor))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * R5.3-AC4: the invited facility's administrators.
     */
    public function notifyInvitedFacility(BloodDrive $drive, BsfVerified $partner): void
    {
        $this->notify(
            'DRIVE_PARTNER_INVITED',
            $drive,
            $this->facilityAudience->for($partner, administratorsOnly: true),
        );
    }

    /**
     * Drafted R5.3: the invited facility's administrators hear that the host took the invitation
     * back, so the earlier notice does not stand as a live invitation.
     */
    public function notifyInvitationCancelled(BloodDrive $drive, BsfVerified $partner): void
    {
        $this->notify(
            'DRIVE_PARTNER_INVITATION_CANCELLED',
            $drive,
            $this->facilityAudience->for($partner, administratorsOnly: true),
        );
    }

    /**
     * R5.3-AC5: the *host's* administrators hear that a partner accepted, declined
     * or withdrew. The partner decided, not the host, so the audience is resolved
     * from the drive rather than from whoever acted.
     *
     * @param  string  $code  DRIVE_PARTNER_ACCEPTED / _DECLINED / _WITHDRAWN
     */
    public function notifyHostOfPartnerOutcome(BloodDrive $drive, string $code, BsfVerified $partner): void
    {
        $host = $drive->headedBy;

        if ($host === null) {
            return;
        }

        $this->notify(
            $code,
            $drive,
            $this->facilityAudience->for($host, administratorsOnly: true),
            ['partner_bsf_id' => $partner->getKey(), 'partner_name' => $partner->display_name],
        );
    }

    /**
     * @param  list<NotificationRecipient>  $recipients
     * @param  array<string, mixed>  $extra
     */
    private function notify(string $code, BloodDrive $drive, array $recipients, array $extra = []): void
    {
        if ($recipients === []) {
            return;
        }

        $this->notifications->create(
            code: $code,
            payload: [
                // R7.4's shape for a patient-free notification: what the reader
                // can act on. No patient identity, and no donor identity either -
                // the audience is the row set.
                'message' => $this->message($code, $drive, $extra),
                'blood_drive_id' => $drive->getKey(),
                'venue_name' => $drive->venue_name,
                'start' => $drive->start,
                ...$extra,
            ],
            recipients: $recipients,
        );
    }

    /**
     * What each notice actually says. One shared sentence would announce a
     * cancellation as "is coming up", and donors might turn up at a drive that
     * is off.
     *
     * @param  array<string, mixed>  $extra
     */
    private function message(string $code, BloodDrive $drive, array $extra): string
    {
        $venue = $drive->venue_name;
        $date = $drive->start->toFormattedDateString();
        $partner = $extra['partner_name'] ?? 'A partner facility';

        return match ($code) {
            'DRIVE_CANCELLED' => "The blood drive at {$venue} on {$date} has been cancelled.",
            'DRIVE_CANCELLATION_REVERTED' => "The cancellation of the blood drive at {$venue} was reverted. It goes ahead on {$date}.",
            'DRIVE_RESCHEDULED' => "The blood drive at {$venue} has changed. It is now on {$date}.",
            'DRIVE_PARTNER_INVITED' => sprintf('%s invited your facility to partner on a blood drive at %s on %s.', $drive->headedBy?->display_name ?? 'A facility', $venue, $date),
            'DRIVE_PARTNER_INVITATION_CANCELLED' => sprintf('%s cancelled its invitation to your facility for the blood drive at %s on %s.', $drive->headedBy?->display_name ?? 'A facility', $venue, $date),
            'DRIVE_PARTNER_ACCEPTED' => "{$partner} accepted your invitation to the blood drive at {$venue} on {$date}.",
            'DRIVE_PARTNER_DECLINED' => "{$partner} declined your invitation to the blood drive at {$venue} on {$date}.",
            'DRIVE_PARTNER_WITHDRAWN' => "{$partner} withdrew from the blood drive at {$venue} on {$date}.",
            default => "A blood drive at {$venue} on {$date} is coming up.",
        };
    }

    /**
     * R5.3-TAC's "eligible by the drive's date", resolved to recipients.
     *
     * The break is filtered in SQL rather than in PHP: the scope already resolves
     * the account relationship, so a second pass over loaded rows would be an N+1
     * for a predicate the query can answer outright.
     *
     * @return list<NotificationRecipient>
     */
    private function eligibleDonors(BloodDrive $drive, DonorNotificationGroup $group): array
    {
        return Donor::query()
            ->eligibleByDriveDate($drive->start)
            ->notMuted($group)
            ->whereDoesntHave(
                'user.donorAccount.operationalNotifBreak',
                fn ($query) => $query->where('break_until', '>', now()),
            )
            ->with('user')
            ->get()
            ->map(fn (Donor $donor): ?NotificationRecipient => $donor->user === null
                ? null
                : new NotificationRecipient($donor->user, AccountRole::Donor))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * R5.3-TAC: "every accepted partner's admins" - `accepted_at IS NOT NULL`, not
     * merely invited. A pending invitation has not agreed to anything yet.
     *
     * @return list<NotificationRecipient>
     */
    private function acceptedPartnerAdmins(BloodDrive $drive): array
    {
        return $drive->partners()
            ->whereNotNull('accepted_at')
            ->with('partnerBsf')
            ->get()
            ->map(fn ($row): ?BsfVerified => $row->partnerBsf)
            ->filter()
            ->flatMap(fn (BsfVerified $partner) => $this->facilityAudience->for($partner, administratorsOnly: true))
            ->values()
            ->all();
    }
}
