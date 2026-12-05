<?php

namespace App\Actions;

use App\Enums\BsfStatus;
use App\Exceptions\SimilarFacilityExists;
use App\Models\BloodServiceFacility;
use App\Models\BsfStaffAccount;
use App\Models\BsfUnverified;
use App\Services\AuditService;
use App\Services\Facilities\FacilityNameMatcher;
use App\Support\ActorRole;
use App\Support\FacilityNameKey;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R3.2 — registering a facility that is outside Aima Ormoc, so units and
 * requests can refer to it.
 *
 * Only staff of an active verified facility create one. An app administrator
 * has no use for one and cannot (the action takes a staff account, so there is
 * no way to call it for them); their role is correcting a placeholder, not
 * making it. Any staff may, not only administrators, since it is regular intake.
 *
 * Two layers against duplicates. The same name typed differently (case,
 * spacing, punctuation) is refused outright by the unique name key. A name that
 * only looks like an existing facility is refused until the caller confirms it
 * is a different one: the matcher is advisory and staff know the places.
 *
 * Every entry point (this page now; the intake, add-unit and earmark forms
 * next) calls this one action, so the rule cannot drift between them.
 */
class CreateUnverifiedFacilityAction
{
    public function __construct(
        private readonly FacilityNameMatcher $matcher,
        private readonly AuditService $audit,
    ) {}

    /**
     * @param  bool  $confirmedDistinct  the caller has seen the close matches and says this is a different facility
     *
     * @throws AuthorizationException when the actor is not active staff of an active verified facility
     * @throws SimilarFacilityExists when the name looks like an existing facility and was not confirmed
     * @throws ValidationException on a missing or duplicate name
     */
    public function handle(string $name, BsfStaffAccount $actor, bool $confirmedDistinct = false): BsfUnverified
    {
        $actor->loadMissing(['bsfVerified', 'user']);

        if (! $actor->isActive() || $actor->bsfVerified?->status !== BsfStatus::Active) {
            throw new AuthorizationException('Only staff of an active facility can register an unverified facility.');
        }

        $name = trim(preg_replace('/\s+/', ' ', $name) ?? $name);

        if ($name === '' || mb_strlen($name) > 255 || FacilityNameKey::for($name) === '') {
            throw ValidationException::withMessages(['full_name' => 'Enter the facility name.']);
        }

        $exists = BloodServiceFacility::query()
            ->where('name_key', FacilityNameKey::for($name))
            ->orWhere('full_name_key', FacilityNameKey::for($name))
            ->first();

        if ($exists !== null) {
            throw ValidationException::withMessages([
                'full_name' => "A facility named \"{$exists->display_name}\" already exists. Use it instead.",
            ]);
        }

        $similar = $this->matcher->likelyDuplicates($name);

        if ($similar->isNotEmpty() && ! $confirmedDistinct) {
            throw SimilarFacilityExists::forMatches($similar);
        }

        return DB::transaction(function () use ($name, $actor): BsfUnverified {
            $facility = BloodServiceFacility::create([
                'full_name' => $name,
                'display_name' => $name,
                'created_by' => $actor->user_id,
                'updated_by' => $actor->user_id,
            ]);

            $unverified = BsfUnverified::create([
                'bsf_id' => $facility->getKey(),
                'created_by' => $actor->user_id,
                'created_by_bsf_verified_id' => $actor->bsf_verified_id,
            ]);

            $this->audit->record(
                code: 'FACILITY_CREATED',
                subjectType: 'blood_service_facilities',
                subjectId: $facility->getKey(),
                description: "Created unverified BSF {$name}",
                details: ['verified' => false],
                actor: $actor->user,
                actorRole: ActorRole::forFacilityStaff($actor)->value,
            );

            return $unverified;
        });
    }
}
