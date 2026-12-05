<?php

namespace App\Actions;

use App\Enums\DonationAction;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Models\DonationAttempt;
use App\Models\ScreeningReveal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.4, B76 - revealing a donation's screening markers.
 *
 * Everyone sees a screening only as passed or failed. An ADMINISTRATOR of the blood bank that recorded the donation
 * can see the five markers for 15 minutes (R7.3's window), after giving a reason. The reveal is one entry on the
 * attempt's domain log and never an `audits` row: R7.3's subject rule would show it to the donor, which R4.3 prevents.
 * Nobody is notified.
 */
class RevealScreeningResultAction
{
    /**
     * @param  array{reason?: ?string}  $data
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function handle(DonationAttempt $attempt, array $data, BsfStaffAccount $actor): ScreeningReveal
    {
        $actor->loadMissing('user');

        Gate::forUser($actor->user)->authorize('revealScreening', $attempt);

        $validated = Validator::make($data, [
            'reason' => ['required', 'string', 'max:2000', 'regex:/\S/'],
        ])->validate();

        $this->assertScreened($attempt);

        return DB::transaction(function () use ($attempt, $validated, $actor): ScreeningReveal {
            $now = now();

            $reveal = ScreeningReveal::create([
                'donation_attempt_id' => $attempt->getKey(),
                'revealed_by' => $actor->getKey(),
                'reason' => trim($validated['reason']),
                'requested_at' => $now,
                'expires_at' => $now->copy()->addMinutes(ScreeningReveal::WINDOW_MINUTES),
            ]);

            $attempt->timeline()->create([
                'action' => DonationAction::ScreeningRevealed,
                'details' => ['reason' => trim($validated['reason'])],
                'recorded_by' => $actor->getKey(),
                'occured_at' => $now,
            ]);

            return $reveal;
        });
    }

    /** A donation with no result recorded, or none in this system (a unit added from outside), has nothing to reveal. */
    private function assertScreened(DonationAttempt $attempt): void
    {
        $unit = $attempt->collected_blood_id === null
            ? null
            : BloodUnit::query()->whereKey($attempt->collected_blood_id)->first();

        if ($unit?->screeningResult() === null) {
            throw ValidationException::withMessages([
                'reason' => 'This donation has no screening result to reveal yet.',
            ]);
        }
    }
}
