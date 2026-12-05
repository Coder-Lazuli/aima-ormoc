<?php

namespace App\Actions;

use App\Enums\AccountRole;
use App\Exceptions\SimilarFacilityExists;
use App\Models\BloodServiceFacility;
use App\Models\BsfUnverified;
use App\Models\BsfVerified;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Facilities\FacilityNameMatcher;
use App\Support\FacilityNameKey;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R3.1 / R3.2 — an app administrator creates a verified facility, taking the
 * unverified facilities into account.
 *
 * A facility outside the system is very often one that is joining it. The
 * administrator can verify an existing unverified facility, and what that does
 * is deliberately small: a new verified facility is created with the name, and
 * the unverified one is frozen and linked to it. Nothing is migrated. Units,
 * requests and attempts that refer to the unverified facility keep doing so and
 * behave as if it had never been verified: a unit still leaves the system, a
 * request is still fulfilled out of the system. If both sides want something
 * recorded in the system, the verified facility makes a request and the sender
 * links units to it. A record's mode is therefore a fact fixed when it was
 * written, never inferred from a facility's current role.
 *
 * The frozen facility keeps its name for the records that refer to it, and
 * releases its name keys so the verified facility can take the name.
 *
 * Without a promotion, a name that is an unverified facility's is refused with
 * a pointer to verify it, and a look-alike is held until confirmed, so a
 * duplicate is a decision and not an accident.
 */
class CreateVerifiedFacilityAction
{
    public function __construct(
        private readonly FacilityNameMatcher $matcher,
        private readonly ProvisionScarcityThresholdsAction $thresholds,
        private readonly AuditService $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data  `full_name`, `display_name` and the verified facility's own fields
     * @param  BsfUnverified|null  $promote  the unverified facility this one is
     * @param  bool  $confirmedDistinct  the administrator has seen the close matches and says this is a different facility
     *
     * @throws AuthorizationException when the user is not an active app administrator
     * @throws SimilarFacilityExists when the name looks like an existing facility and was not confirmed
     * @throws ValidationException on a missing or duplicate name, a missing logo, or a facility that is already verified
     */
    public function handle(array $data, User $admin, ?BsfUnverified $promote = null, bool $confirmedDistinct = false): BsfVerified
    {
        $account = $admin->appAdminAccount;

        if ($account === null || $account->suspended) {
            throw new AuthorizationException('Only an app administrator can create a verified facility.');
        }

        $fullName = trim((string) ($data['full_name'] ?? ''));
        $displayName = trim((string) ($data['display_name'] ?? ''));

        if ($fullName === '' || $displayName === '' || FacilityNameKey::for($displayName) === '') {
            throw ValidationException::withMessages(['display_name' => 'Enter the facility name.']);
        }

        // B65: the logo is what the public list, Network Stock and the facility's page show in place of initials.
        if (blank($data['logo_img'] ?? null)) {
            throw ValidationException::withMessages(['logo_img' => 'Add the facility\'s logo.']);
        }

        $exceptId = $promote?->bsf_id;

        $this->assertNameFree($fullName, $displayName, $exceptId, $promote !== null);

        $similar = $this->matcher->likelyDuplicates($displayName)
            ->reject(fn (array $m): bool => $exceptId !== null && $m['id'] === (int) $exceptId)
            ->values();

        if ($similar->isNotEmpty() && ! $confirmedDistinct) {
            throw SimilarFacilityExists::forMatches($similar);
        }

        $own = collect($data)->except(['full_name', 'display_name', 'promote_from_bsf_id', 'confirmed_distinct'])->all();

        return DB::transaction(function () use ($own, $fullName, $displayName, $promote, $admin, $account): BsfVerified {
            $placeholder = null;

            if ($promote !== null) {
                $placeholder = BsfUnverified::query()->whereKey($promote->getKey())->lockForUpdate()->firstOrFail();

                if ($placeholder->isPromoted()) {
                    throw ValidationException::withMessages(['promote_from_bsf_id' => 'This facility is already verified.']);
                }

                // Release the name for the verified facility. A plain query:
                // no model event may recompute the keys and claim them back.
                DB::table('blood_service_facilities')
                    ->where('id', $placeholder->bsf_id)
                    ->update(['name_key' => null, 'full_name_key' => null]);
            }

            $facility = BloodServiceFacility::create([
                'full_name' => $fullName,
                'display_name' => $displayName,
                'created_by' => $admin->getKey(),
                'updated_by' => $admin->getKey(),
            ]);

            $verified = BsfVerified::create([
                ...$own,
                'bsf_id' => $facility->getKey(),
                'created_by' => $account->getKey(),
                'updated_by' => $admin->getKey(),
            ]);

            $this->thresholds->handle($verified);

            if ($placeholder !== null) {
                $placeholder->forceFill([
                    'promoted_to_bsf_verified_id' => $verified->getKey(),
                    'promoted_at' => now(),
                    'promoted_by' => $admin->getKey(),
                ])->save();

                // The frozen facility's own history records what happened to it.
                $this->audit->record(
                    code: 'FACILITY_UPDATED',
                    subjectType: 'blood_service_facilities',
                    subjectId: (int) $placeholder->bsf_id,
                    description: "Unverified BSF {$placeholder->bsf->display_name} was verified as BSF {$displayName}",
                    details: ['verified' => false, 'verified_as_bsf_id' => (int) $facility->getKey()],
                    actor: $admin,
                    actorRole: AccountRole::AppAdministrator->value,
                );
            }

            $this->audit->record(
                code: 'FACILITY_CREATED',
                subjectType: 'blood_service_facilities',
                subjectId: (int) $facility->getKey(),
                description: $placeholder !== null
                    ? "Verified unverified BSF {$displayName}"
                    : "Created verified BSF {$displayName}",
                // The established shape for a new facility is unchanged; only a
                // promotion says where it came from.
                details: $placeholder !== null
                    ? ['verified' => true, 'promoted_from_unverified' => true, 'unverified_bsf_id' => (int) $placeholder->bsf_id]
                    : ['verified' => true],
                actor: $admin,
                actorRole: AccountRole::AppAdministrator->value,
            );

            return $verified;
        });
    }

    /**
     * @throws ValidationException
     */
    private function assertNameFree(string $fullName, string $displayName, ?int $exceptId, bool $promoting): void
    {
        $taken = BloodServiceFacility::query()
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->where(fn ($query) => $query
                ->where('name_key', FacilityNameKey::for($displayName))
                ->orWhere('full_name_key', FacilityNameKey::for($fullName)))
            ->with(['verified:id,bsf_id', 'unverified:id,bsf_id'])
            ->first();

        if ($taken === null) {
            return;
        }

        $isPlaceholder = $taken->unverified !== null && $taken->verified === null;

        throw ValidationException::withMessages([
            'display_name' => $isPlaceholder && ! $promoting
                ? "\"{$taken->display_name}\" is already registered as an unverified facility. Select it to verify it instead of creating another."
                : "A facility named \"{$taken->display_name}\" already exists.",
        ]);
    }
}
