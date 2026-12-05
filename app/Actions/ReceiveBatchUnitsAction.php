<?php

namespace App\Actions;

use App\Enums\BloodBatchStatus;
use App\Models\BloodBatch;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Services\BloodUnits\BatchReceiptRules;
use App\Support\ShortCode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.10 (drafted, B149), slice 1b: the receiving facility takes in the units of a batch a courier has brought, by scanning
 * them. Each scanned unit is received as R4.2.7 says (custody moves, expired units are held for discard) by the one receipt
 * action. A unit that cannot be received is returned with the reason and the rest go in; units not scanned stay in transit,
 * so the batch stays open until every unit is received, returned or turned down.
 */
class ReceiveBatchUnitsAction
{
    public function __construct(
        private readonly ReceiveTransferredUnitAction $receipts,
        private readonly BatchReceiptRules $rules,
    ) {}

    /** Why units cannot be received from this batch now, or null when they can (the page's disabled button and the refusal). */
    public static function whyNot(BloodBatch $batch): ?string
    {
        return $batch->status === BloodBatchStatus::InTransit ? null : 'A courier does not have this batch, so there is nothing to receive yet.';
    }

    /**
     * @param  list<string>  $serialNumbers  the scanned units, by the system's serial number
     * @return array{received: Collection<int, BloodUnit>, refused: array<string, string>}
     */
    public function handle(BloodBatch $batch, array $serialNumbers, BsfStaffAccount $actor, ?string $notes = null): array
    {
        $actor->loadMissing('bsfVerified');
        $facility = $actor->bsfVerified;

        if ($facility === null || ! $actor->isActive() || (int) $facility->bsf_id !== (int) $batch->destination_bsf_id) {
            throw new AuthorizationException('Only active staff of the facility this batch is for can receive its units.');
        }

        if (($reason = self::whyNot($batch->fresh() ?? $batch)) !== null) {
            throw ValidationException::withMessages(['batch' => $reason]);
        }

        $serialNumbers = array_values(array_unique(array_map('strval', $serialNumbers)));

        if ($serialNumbers === []) {
            throw ValidationException::withMessages(['units' => 'Scan at least one unit.']);
        }

        $units = $batch->units()->whereIn('serial_number', $serialNumbers)->get()->keyBy('serial_number');
        $received = collect();
        $refused = [];

        foreach ($serialNumbers as $serial) {
            $unit = $units->get($serial);

            // A number that is not a unit of this batch is not found; nothing about any other unit is said.
            if ($unit === null) {
                $refused[$serial] = 'Not in this batch.';

                continue;
            }

            if (($reason = $this->rules->refusal($unit)) !== null) {
                $refused[$serial] = $reason;

                continue;
            }

            try {
                $received->push($this->receipts->handle($unit, $facility, $actor, notes: $notes));
            } catch (ValidationException $exception) {
                $refused[$serial] = (string) collect($exception->errors())->flatten()->first();
            }
        }

        if ($received->isEmpty()) {
            throw ValidationException::withMessages(['units' => collect($refused)
                ->map(fn (string $reason, string $serial): string => ShortCode::of($serial).': '.$reason)
                ->values()
                ->all()]);
        }

        return ['received' => $received, 'refused' => $refused];
    }
}
