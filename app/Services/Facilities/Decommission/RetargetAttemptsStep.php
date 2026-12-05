<?php

namespace App\Services\Facilities\Decommission;

use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Models\BloodRequest;
use App\Models\BsfVerified;
use App\Models\DonationAttempt;
use App\Models\FacilityDecommission;
use App\Services\Donations\DonationTargetService;
use App\Services\Facilities\DecommissionStep;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * R3.1: a donation in progress at another bank that was for the facility's requests or its stock changes to that bank's
 * own inventory. The attempt's history says when, from what, and why.
 */
class RetargetAttemptsStep implements DecommissionStep
{
    public function __construct(private readonly DonationTargetService $targets) {}

    public function key(): string
    {
        return 'targets';
    }

    public function settle(BsfVerified $facility, FacilityDecommission $run): array
    {
        $changed = 0;

        $ids = DonationAttempt::query()->withoutGlobalScopes()
            ->where('blood_bank_id', '!=', $facility->getKey())
            ->whereIn('status', DonationAttemptStatus::openValues())
            ->where(fn (Builder $query): Builder => $query
                ->where('walkin_intended_bsf_id', $facility->bsf_id)
                ->orWhereIn('request_id', BloodRequest::query()->withoutGlobalScopes()->where('from_verified_bsf_id', $facility->getKey())->select('id')))
            ->orderBy('id')
            ->pluck('id');

        foreach ($ids as $id) {
            DB::transaction(function () use ($id, &$changed): void {
                $attempt = DonationAttempt::query()->withoutGlobalScopes()->whereKey($id)->lockForUpdate()->first();

                if ($attempt === null || ! $attempt->status->isOpen()) {
                    return;
                }

                $from = $this->targets->describe($attempt);

                $attempt->update([
                    'request_id' => null,
                    'walkin_intended_bsf_id' => null,
                    'walkin_collection_path' => null,
                    'walkin_blood_type' => null,
                    'walkin_rh_factor' => null,
                    'updated_at' => now(),
                    'version' => $attempt->version + 1,
                ]);

                $attempt->timeline()->create([
                    'action' => DonationAction::ChangeToWalkIn,
                    'details' => [
                        'reason' => 'The facility this donation was for was decommissioned.',
                        'from' => $from,
                        'to' => $this->targets->describe($attempt),
                    ],
                    'recorded_by' => null,
                    'occured_at' => now(),
                ]);

                $changed++;
            });
        }

        return ['attempts_retargeted' => $changed];
    }
}
