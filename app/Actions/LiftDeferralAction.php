<?php

namespace App\Actions;

use App\Enums\BsfStaffRole;
use App\Enums\BsfStatus;
use App\Enums\DonationAction;
use App\Models\BsfStaffAccount;
use App\Models\DonationAttempt;
use App\Models\Donor;
use App\Services\Donors\EligibilityReminderService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * R4.2.4 - lifting a deferral.
 *
 * Only an ADMINISTRATOR-role account may do this, never a STAFF account: the
 * judgment that someone is now safe to donate again is safety-relevant, and is
 * deliberately not delegated.
 *
 * The original DEFERRED entry is voided rather than deleted, so the timeline
 * keeps the historical fact that the donor was deferred and why, with the lift
 * recorded beside it. R4.3 is the reason this never goes through `audits`:
 * a masked audits row about a donor is always eventually disclosed to that
 * donor, which would defeat the restriction R4.3 exists to enforce.
 */
class LiftDeferralAction
{
    /**
     * @param  array{reason?: ?string}  $data
     */
    public function handle(Donor $donor, array $data, BsfStaffAccount $actor): Donor
    {
        return DB::transaction(function () use ($donor, $data, $actor): Donor {
            $donor = Donor::query()
                ->whereKey($donor->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->authorize($actor);

            $validated = $this->validate($data);

            $this->assertDonorIsDeferred($donor);
            $attempt = $this->findDeferralSourceAttempt($donor);
            $this->assertActorRecordedTheDeferral($actor, $attempt);
            $this->voidDeferralEntry($attempt, $validated['reason'], $actor);
            $this->recordLiftEvent($attempt, $actor);
            $this->clearDonorDeferral($donor);
            $this->tellDonorWhenEligible($donor);

            return $donor->refresh();
        });
    }

    /**
     * R6.3: the lift is the one case where the eligibility notice is not held to 5 PM the day before.
     * Once the lift has committed, the donor is run through the same path as the daily job, so a donor
     * who is eligible today, or tomorrow once it is past 5 PM, hears at once; anyone else is left to the
     * daily run, and the cycle ledger stops that run telling them a second time. The notice can fail
     * without undoing the lift: the daily run still reaches the donor.
     */
    private function tellDonorWhenEligible(Donor $donor): void
    {
        DB::afterCommit(function () use ($donor): void {
            try {
                $reminders = app(EligibilityReminderService::class);
                $reminders->remind($donor->getKey());
                $reminders->dispatchPendingContacts();
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    private function assertDonorIsDeferred(Donor $donor): void
    {
        if ($donor->deferral_status !== null) {
            return;
        }

        throw ValidationException::withMessages([
            'deferral_status' => 'This donor is not currently deferred.',
        ]);
    }

    private function findDeferralSourceAttempt(Donor $donor): ?DonationAttempt
    {
        if ($donor->deferral_source_attempt_id === null) {
            return null;
        }

        // Whichever facility holds it: inside a panel a plain query is narrowed to the actor's own
        // facility, which would make another facility's deferral look like one with no source.
        return DonationAttempt::query()
            ->withoutGlobalScopes()
            ->whereKey($donor->deferral_source_attempt_id)
            ->first();
    }

    /**
     * Only an administrator of the facility that recorded the deferral lifts it. A deferral with no
     * source attempt on record has no facility to ask, so it is refused: the app never writes one,
     * so it can only come from a hand-edited row, which is mended in the data, not lifted here.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    private function assertActorRecordedTheDeferral(BsfStaffAccount $actor, ?DonationAttempt $attempt): void
    {
        if ($attempt === null) {
            throw ValidationException::withMessages([
                'deferral_status' => 'This deferral has no recorded source, so it cannot be lifted here.',
            ]);
        }

        if ((int) $attempt->blood_bank_id !== (int) $actor->bsf_verified_id) {
            throw new AuthorizationException('Only an administrator of the facility that recorded this deferral can lift it.');
        }
    }

    private function voidDeferralEntry(
        ?DonationAttempt $attempt,
        string $reason,
        BsfStaffAccount $actor,
    ): void {
        $deferredEntry = $attempt?->timeline()
            ->where('action', DonationAction::Deferred)
            ->whereNull('deferral_timeline_voided_at')
            ->orderByDesc('occured_at')
            ->orderByDesc('id')
            ->first();

        if ($deferredEntry === null) {
            return;
        }

        $deferredEntry->update([
            'deferral_timeline_voided_at' => now(),
            'deferral_timeline_voided_by' => $actor->getKey(),
            'deferral_lift_reason' => $reason,
        ]);
    }

    private function recordLiftEvent(?DonationAttempt $attempt, BsfStaffAccount $actor): void
    {
        if ($attempt === null) {
            return;
        }

        $attempt->timeline()->create([
            'action' => DonationAction::DeferralLifted,
            'recorded_by' => $actor->getKey(),
            'occured_at' => now(),
        ]);
    }

    private function clearDonorDeferral(Donor $donor): void
    {
        // Keep the donor's eligibility state atomic with its timeline record.
        $donor->update([
            'deferral_status' => null,
            'deferral_source_attempt_id' => null,
            'deferred_until' => null,
        ]);
    }

    /**
     * R4.2.4: an active ADMINISTRATOR. Which facility is checked once the deferral's
     * source attempt is known (assertActorRecordedTheDeferral()).
     *
     * @throws AuthorizationException
     */
    private function authorize(BsfStaffAccount $actor): void
    {
        $actor->loadMissing('bsfVerified');

        if (
            $actor->suspended
            || $actor->bsfVerified?->status !== BsfStatus::Active
            || $actor->role !== BsfStaffRole::Administrator->value
        ) {
            throw new AuthorizationException(
                'Only an active facility administrator can lift a donor deferral.'
            );
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{reason: string}
     */
    private function validate(array $data): array
    {
        return Validator::make($data, [
            'reason' => ['required', 'string', 'max:2000', 'regex:/\S/'],
        ])->validate();
    }
}
