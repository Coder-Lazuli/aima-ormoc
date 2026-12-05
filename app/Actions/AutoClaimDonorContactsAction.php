<?php

namespace App\Actions;

use App\Models\Contact;
use App\Models\Donor;
use App\Models\DonorClaimedContact;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class AutoClaimDonorContactsAction
{
    /**
     * Claim every donor-only contact the newly registered user's linked donor
     * previously claimed (R1.10). A contact is skipped when any of these hold:
     * it is also claimed by a different donor (shared ownership, ambiguous),
     * or it is already claimed by a user — verified or unverified (R1.2's
     * exclusions apply here too; auto-claim never overrides a user claim).
     *
     * @param  array<int, int>  $exceptContactIds  contacts the staff already claimed during this registration
     * @return Collection<int, Contact> contacts auto-claimed for the user
     */
    public function handle(User $user, array $exceptContactIds = []): Collection
    {
        $donor = Donor::query()->where('profile_id', $user->profile_id)->first();

        if ($donor === null) {
            return new Collection;
        }

        return DB::transaction(function () use ($donor, $user, $exceptContactIds): Collection {
            $claims = DonorClaimedContact::query()
                ->select('contact_id')
                ->whereIn('contact_id', DonorClaimedContact::query()
                    ->select('contact_id')
                    ->where('donor_id', $donor->id))
                ->groupBy('contact_id')
                ->havingRaw('COUNT(DISTINCT donor_id) = 1')
                ->pluck('contact_id');

            $contacts = Contact::query()
                ->whereIn('id', $claims)
                ->whereNull('claiming_user_id')
                ->when($exceptContactIds !== [], fn (Builder $query) => $query->whereNotIn('id', $exceptContactIds))
                ->orderBy('id')
                ->get();

            foreach ($contacts as $contact) {
                $contact->update([
                    'claiming_user_id' => $user->id,
                    'user_claimed_at' => now(),
                    // Same consent gate R1.2's claim path uses (decisions.md, R6.1).
                    'notify' => (bool) $user->termsconditions_consented,
                ]);

                app(AuditService::class)->record(
                    code: 'CONTACT_CLAIMED',
                    subjectType: 'users',
                    subjectId: $user->id,
                    description: "Auto-claimed donor contact {$contact->contact}",
                    details: ['contact_id' => $contact->id, 'kind' => $contact->kind->value, 'donor_id' => $donor->id],
                    isSystem: true,
                );
            }

            // R4.5: a donor with an account holds no contact of their own. What was handed over is the
            // user's now; what was not (shared with another donor, or already a user's) is dropped, and
            // the user decides their own.
            DonorClaimedContact::query()->where('donor_id', $donor->id)->with('contact')->get()->each(function (DonorClaimedContact $claim): void {
                $claim->contact?->releaseDonorClaimOf($claim->donor_id, 'the donor now has an account');
            });

            return $contacts;
        });
    }
}
