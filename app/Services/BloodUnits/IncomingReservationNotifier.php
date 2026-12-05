<?php

namespace App\Services\BloodUnits;

use App\Models\BloodBatch;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Services\Notifications\FacilityAudience;
use App\Services\Notifications\NotificationService;
use Illuminate\Support\Collection;

/**
 * R4.2.7: the destination facility is told a unit is coming, but only when
 * custody will actually move to a DIFFERENT facility. A same-facility link -
 * including a facility self-fulfilling its own request from its own stock -
 * needs no advance notice, because the facility already knows.
 *
 * Extracted so R4.1's collection-time auto-reservation and R4.2.7's explicit
 * reservation share one definition of "the destination differs".
 */
class IncomingReservationNotifier
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly FacilityAudience $audience,
    ) {}

    /**
     * @param  array<string, mixed>  $context  extra payload keys the caller contributes; R4.1's
     *                                         collection-time reservation adds the donation attempt.
     */
    public function notify(BloodUnit $unit, BsfVerified $destinationVerified, array $context = []): void
    {
        if (! $this->changesCustody($unit, $destinationVerified)) {
            return;
        }

        $recipients = $this->audience->for($destinationVerified, operatingOnly: true);

        if ($recipients === []) {
            return;
        }

        $this->notifications->create(
            code: 'INCOMING_UNIT_RESERVED',
            payload: [
                'blood_unit_id' => $unit->getKey(),
                // Context sits between the unit identity and the reservation,
                // which is the order R4.1's collection-time notification
                // payload already used.
                ...$context,
                'request_id' => $unit->request_id,
                'request_unit_id' => $unit->request_unit_id,
            ],
            recipients: $recipients,
        );
    }

    /**
     * R4.1/R4.2.4: the destination of a donation's units is told once, when they are stored and reserved for
     * it, with the units listed. Nothing is sent when custody does not move, or when there are no units.
     *
     * @param  Collection<int, BloodUnit>  $units  units of one donation, all reserved for $destinationVerified
     * @param  array<string, mixed>  $context  extra payload keys the caller contributes (the donation attempt)
     */
    public function notifyStored(Collection $units, BsfVerified $destinationVerified, array $context = []): void
    {
        $first = $units->first();

        if ($first === null || ! $this->changesCustody($first, $destinationVerified)) {
            return;
        }

        $recipients = $this->audience->for($destinationVerified, operatingOnly: true);

        if ($recipients === []) {
            return;
        }

        $this->notifications->create(
            code: 'INCOMING_UNIT_RESERVED',
            payload: [
                'blood_unit_ids' => $units->map(fn (BloodUnit $unit): string => (string) $unit->getKey())->sort()->values()->all(),
                ...$context,
            ],
            recipients: $recipients,
        );
    }

    /**
     * R4.2.7: the facility a unit was set aside for is told the sending side can no longer supply it (the reservation
     * was cleared, the unit was released from the request, discarded, expired or failed its screening), and why.
     * Nothing is sent when the facility ended it itself, or is the holder.
     */
    public function notifyWithdrawn(BloodUnit $unit, BsfVerified $facility, string $reason, ?BsfStaffAccount $actor = null): void
    {
        $holder = $unit->keptBy;

        if (
            $holder === null
            || (int) $holder->getKey() === (int) $facility->getKey()
            || ($actor !== null && (int) $actor->bsf_verified_id === (int) $facility->getKey())
        ) {
            return;
        }

        $recipients = $this->audience->for($facility, operatingOnly: true);

        if ($recipients === []) {
            return;
        }

        $this->notifications->create(
            code: 'INCOMING_UNIT_WITHDRAWN',
            payload: [
                'blood_unit_id' => $unit->getKey(),
                'message' => sprintf('%s can no longer supply blood unit %s: %s', $holder->display_name, $unit->getKey(), rtrim($reason, '.')),
            ],
            recipients: $recipients,
        );
    }

    /**
     * R4.2.7: the facility holding a unit is told that the facility it was set aside for refused it, and why. Nothing
     * is sent when the refusing facility is the holder itself (a request fulfilled from its own stock).
     */
    public function notifyRejected(BloodUnit $unit, BsfVerified $rejecting, string $reason): void
    {
        $holder = $unit->keptBy;

        if ($holder === null || (int) $holder->getKey() === (int) $rejecting->getKey()) {
            return;
        }

        $recipients = $this->audience->for($holder, operatingOnly: true);

        if ($recipients === []) {
            return;
        }

        $this->notifications->create(
            code: 'INCOMING_UNIT_REJECTED',
            payload: [
                'blood_unit_id' => $unit->getKey(),
                'message' => sprintf('%s declined blood unit %s: %s', $rejecting->display_name, $unit->getKey(), $reason),
            ],
            recipients: $recipients,
        );
    }

    /**
     * Compare the two facilities by their underlying blood_service_facilities
     * row: a verified facility and its decommissioned predecessor describe the same
     * physical building, so a transfer between them does not move custody.
     */
    public function changesCustody(BloodUnit $unit, BsfVerified $destinationVerified): bool
    {
        $current = $unit->keptBy;

        if ($current === null) {
            return true;
        }

        return (int) $destinationVerified->getKey() !== (int) $current->getKey()
            && (int) $destinationVerified->bsf_id !== (int) $current->bsf_id;
    }

    /**
     * R4.2.10: the sending facility is told, in one notice for the whole action, that the receiving facility turned units
     * of a batch down before pickup, with the reason.
     *
     * @param  Collection<int, BloodUnit>  $units
     */
    public function notifyBatchRejected(Collection $units, BsfVerified $sender, BsfVerified $rejecting, string $reason, ?BloodBatch $batch = null): void
    {
        if ($units->isEmpty() || (int) $sender->getKey() === (int) $rejecting->getKey()) {
            return;
        }

        $recipients = $this->audience->for($sender, operatingOnly: true);

        if ($recipients === []) {
            return;
        }

        $this->notifications->create(
            code: 'INCOMING_UNIT_REJECTED',
            payload: [
                'blood_unit_ids' => $units->map(fn (BloodUnit $unit): string => (string) $unit->getKey())->sort()->values()->all(),
                // R6.1 (B169): the batch, so the notice opens it on the sender's side.
                ...($batch === null ? [] : ['blood_batch_id' => $batch->getKey()]),
                'message' => sprintf(
                    '%s declined %d blood %s: %s',
                    $rejecting->display_name,
                    $units->count(),
                    $units->count() === 1 ? 'unit' : 'units',
                    $reason,
                ),
            ],
            recipients: $recipients,
        );
    }

    /**
     * R4.2.10: the facility units were set aside for is told, in one notice for the whole action, that the sending side
     * will not supply them after all (released, moved to another facility, returned), with the reason. Not when the
     * facility did it itself, and not when it is the sender.
     *
     * @param  Collection<int, BloodUnit>  $units
     */
    public function notifyBatchWithdrawn(Collection $units, BsfVerified $sender, BsfVerified $facility, string $reason, ?BsfStaffAccount $actor = null, ?BloodBatch $batch = null): void
    {
        if (
            $units->isEmpty()
            || (int) $sender->getKey() === (int) $facility->getKey()
            || ($actor !== null && (int) $actor->bsf_verified_id === (int) $facility->getKey())
        ) {
            return;
        }

        $recipients = $this->audience->for($facility, operatingOnly: true);

        if ($recipients === []) {
            return;
        }

        $this->notifications->create(
            code: 'INCOMING_UNIT_WITHDRAWN',
            payload: [
                'blood_unit_ids' => $units->map(fn (BloodUnit $unit): string => (string) $unit->getKey())->sort()->values()->all(),
                // R6.1 (B169): the batch, so the notice opens it on the receiver's side: the units themselves are no longer coming.
                ...($batch === null ? [] : ['blood_batch_id' => $batch->getKey()]),
                'message' => sprintf(
                    '%s can no longer supply %d blood %s: %s',
                    $sender->display_name,
                    $units->count(),
                    $units->count() === 1 ? 'unit' : 'units',
                    rtrim($reason, '.'),
                ),
            ],
            recipients: $recipients,
        );
    }
}
