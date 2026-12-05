<?php

namespace App\Services\Facilities;

use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Models\BloodRequest;
use App\Models\BsfVerified;
use App\Models\DonationAttempt;
use App\Services\BloodRequests\UnverifiedRequestSettler;
use Illuminate\Support\Facades\DB;

/**
 * R3.1: ends a blood bank's open donation attempts as cancelled by the facility, with a system entry, and releases the
 * paper requests they created (R5.2). Completed donations and their units stay. Used when a bank is decommissioned
 * and when it becomes a blood station; the caller gives the wording.
 *
 * Each attempt is settled in its own transaction, so a caller already inside one makes them savepoints (all or
 * nothing), and a caller outside one commits them one by one, which a decommission that stops relies on.
 */
class OpenAttemptCanceller
{
    public function __construct(private readonly UnverifiedRequestSettler $unverified) {}

    /**
     * @param  string  $note  the reason shown on the attempt
     * @param  string  $reason  the machine-readable reason on the attempt's entry
     * @param  string  $releaseNote  the reason shown on the paper request's slots
     * @return array{attempts: int, requests: int}
     */
    public function cancel(BsfVerified $facility, string $note, string $reason, string $releaseNote): array
    {
        $cancelled = 0;
        $released = 0;

        $ids = DonationAttempt::query()->withoutGlobalScopes()
            ->where('blood_bank_id', $facility->getKey())
            ->whereIn('status', DonationAttemptStatus::openValues())
            ->orderBy('id')
            ->pluck('id');

        foreach ($ids as $id) {
            DB::transaction(function () use ($id, $note, $reason, $releaseNote, &$cancelled, &$released): void {
                $attempt = DonationAttempt::query()->withoutGlobalScopes()->whereKey($id)->lockForUpdate()->first();

                // Another run, or the donor's block, may have ended it since it was listed.
                if ($attempt === null || ! $attempt->status->isOpen()) {
                    return;
                }

                $attempt->update([
                    'status' => DonationAttemptStatus::BloodBankCancelled,
                    'ended_at' => now(),
                    'outcome_notes' => $note,
                    'updated_at' => now(),
                    'version' => $attempt->version + 1,
                ]);

                $attempt->timeline()->create([
                    'action' => DonationAction::BloodBankCancelled,
                    'details' => ['reason' => $reason],
                    'recorded_by' => null,
                    'occured_at' => now(),
                ]);

                $paper = $attempt->request_id !== null
                    && BloodRequest::query()->whereKey($attempt->request_id)->whereNotNull('from_unverified_bsf_id')->exists();

                $this->unverified->releaseFor($attempt, null, $releaseNote);

                $cancelled++;
                $released += $paper ? 1 : 0;
            });
        }

        return ['attempts' => $cancelled, 'requests' => $released];
    }
}
