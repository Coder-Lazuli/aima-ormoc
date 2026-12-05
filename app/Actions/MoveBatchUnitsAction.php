<?php

namespace App\Actions;

use App\Enums\BloodBatchTarget;
use App\Models\BloodBatch;
use App\Models\BloodRequest;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Support\ShortCode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.10, R5.2 (drafted, B149): move units from one open batch of the sender to any other batch, or to a new one for any
 * target (a facility's stock, another facility's published request, or a new paper request), in one step and all or nothing.
 *
 * Between two batches for facilities' stock it is MoveUnitsToBatchAction, with its single MOVED entry. Whenever a request is on
 * either side (a unit of a request's batch holds one of the request's slots), the units are taken out of the batch
 * (ReleaseUnitsFromBatchAction: the slot reopens) and put into the other (AddUnitsToBatchAction, LinkUnitsToRequestAction or
 * ReservePaperRequestBatchAction), so each side keeps its own rules: the request's blood type, component and open slot, the
 * paper request being made whole with its batch. The old target is told its units are withdrawn and the new one that units are
 * coming; when any unit is refused, none moves and the refusals are named. A batch left empty is cancelled.
 *
 * A paper request's batch cannot be moved into: it is made with the request and never added to.
 */
class MoveBatchUnitsAction
{
    public function __construct(
        private readonly MoveUnitsToBatchAction $moves,
        private readonly ReleaseUnitsFromBatchAction $releases,
        private readonly AddUnitsToBatchAction $adds,
        private readonly LinkUnitsToRequestAction $links,
        private readonly ReservePaperRequestBatchAction $papers,
    ) {}

    /**
     * @param  list<string>  $serialNumbers  units of the batch, by serial number
     * @param  BloodBatch|null  $to  another open batch of the sender
     * @param  array<string, mixed>|null  $target  for a new batch: `kind` ("facility", "request" or "paper"), and for a facility
     *                                             `destination_bsf_id`, for a request `request` (a BloodRequest), for a paper request `paper_facility_id` and
     *                                             `patient` (physician, patient_name, paper_blood_group)
     * @return array{from: BloodBatch, to: BloodBatch, moved: Collection<int, BloodUnit>}
     */
    public function handle(BloodBatch $from, array $serialNumbers, ?BloodBatch $to, ?array $target, BsfStaffAccount $actor, ?int $baseVersion = null): array
    {
        $serialNumbers = array_values(array_unique(array_map('strval', $serialNumbers)));

        if ($serialNumbers === []) {
            throw ValidationException::withMessages(['units' => 'Choose the units to move.']);
        }

        if (($to === null) === ($target === null)) {
            throw ValidationException::withMessages(['batch' => 'Choose the batch to move them to, or a new one.']);
        }

        if ($to !== null && (string) $to->getKey() === (string) $from->getKey()) {
            throw ValidationException::withMessages(['batch' => 'Choose another batch to move them to.']);
        }

        $kind = $to === null
            ? (string) ($target['kind'] ?? 'facility')
            : match (true) {
                $to->target_kind === BloodBatchTarget::Facility => 'facility',
                $to->request?->from_unverified_bsf_id !== null => 'paper',
                default => 'request',
            };

        if ($to !== null && $kind === 'paper') {
            throw ValidationException::withMessages(['batch' => 'A paper request\'s batch is made with the request and cannot be added to.']);
        }

        // Checked before anything moves: this facility's own request takes units straight onto its slots, with no batch.
        if ($kind === 'request') {
            $request = $to === null ? ($target['request'] ?? null) : $to->request;

            if (! $request instanceof BloodRequest) {
                throw ValidationException::withMessages(['request_id' => 'Choose the blood request the batch is for.']);
            }

            if ((int) $request->from_verified_bsf_id === (int) $actor->bsf_verified_id) {
                throw ValidationException::withMessages(['request_id' => 'Your own request takes units straight onto its open slots: use Manage units on its page.']);
            }
        }

        // Stock to stock keeps its own single entry per unit.
        if ($from->target_kind === BloodBatchTarget::Facility && $kind === 'facility') {
            return $this->moves->handle($from, $serialNumbers, $to, $actor, $baseVersion, $to === null ? (int) ($target['destination_bsf_id'] ?? 0) : null);
        }

        return DB::transaction(function () use ($from, $serialNumbers, $to, $target, $kind, $actor, $baseVersion): array {
            // The units leave first, so their slots reopen and they are free stock for the other side's rules.
            $moved = $this->releases->handle($from, $serialNumbers, $actor, 'Moved to another batch.', $baseVersion);

            [$batch, $refused] = $this->putIn($kind, $to, $target, $serialNumbers, $actor);

            if ($refused !== []) {
                throw ValidationException::withMessages(['units' => collect($refused)
                    ->map(fn (string $reason, string $serial): string => ShortCode::of($serial).': '.$reason)
                    ->values()
                    ->all()]);
            }

            return ['from' => $from->refresh(), 'to' => $batch, 'moved' => $moved];
        });
    }

    /**
     * Puts the units into the other batch or the new one, by what it is for.
     *
     * @param  list<string>  $serialNumbers
     * @param  array<string, mixed>|null  $target
     * @return array{0: BloodBatch, 1: array<string, string>} the batch, and the units it refused with the reason
     */
    private function putIn(string $kind, ?BloodBatch $to, ?array $target, array $serialNumbers, BsfStaffAccount $actor): array
    {
        if ($kind === 'paper') {
            $result = $this->papers->handle($actor, (int) ($target['paper_facility_id'] ?? 0), (array) ($target['patient'] ?? []), $serialNumbers);

            return [$result['batch'], []];
        }

        if ($kind === 'request') {
            $result = $this->links->handle($actor, $to === null ? $target['request'] : $to->request, $serialNumbers, $to);

            return [$result['batch'], $result['refused']];
        }

        $result = $this->adds->handle($actor, (int) ($to?->destination_bsf_id ?? $target['destination_bsf_id'] ?? 0), $serialNumbers, $to);

        return [$result['batch'], $result['refused']];
    }
}
