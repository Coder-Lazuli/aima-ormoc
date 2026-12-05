<?php

namespace App\Filament\Resources\Audit;

use App\Enums\BsfStatus;
use App\Filament\Resources\BloodServiceFacilities\Unverified\UnverifiedFacilityResource;
use App\Filament\Resources\BloodServiceFacilities\Verified\BsfVerifiedResource;
use App\Filament\Resources\Users\Accounts\AccountResource;
use App\Models\Audit;
use App\Models\BsfUnverified;
use App\Models\BsfVerified;
use App\Models\User;
use App\Services\Access\GrantableAccess;

/**
 * B83, R7.2: where an audit entry's subject and actor open. The pages are the app administrator's, so only an active
 * app administrator gets a link (the facility panel's audit view gets none). A person opens the Persons page, a
 * verified facility its page and an unverified one its edit page; a person with no account, a decommissioned facility
 * and anything else stay plain text.
 *
 * Masking (R7.3) hides an entry's description and details, never its subject, so a link names nothing the entry does
 * not already show, and it carries no text of the entry.
 */
class AuditLinks
{
    public static function subject(Audit $audit, ?User $viewer): ?string
    {
        if (! self::allowed($viewer)) {
            return null;
        }

        return match ($audit->subject_type) {
            'users' => self::person($audit->subjectUser?->profile_id),
            'profiles' => $audit->subjectProfile?->user !== null ? self::person($audit->subjectProfile->getKey()) : null,
            'bsf_verified' => self::verified($audit->subjectBsfVerified),
            'bsf_unverified' => self::unverified($audit->subjectBsfUnverified),
            'blood_service_facilities' => self::verified($audit->subjectFacility?->verified)
                ?? self::unverified($audit->subjectFacility?->unverified),
            default => null,
        };
    }

    public static function actor(Audit $audit, ?User $viewer): ?string
    {
        return self::allowed($viewer) ? self::person($audit->actor?->profile_id) : null;
    }

    private static function allowed(?User $viewer): bool
    {
        return $viewer !== null && app(GrantableAccess::class)->isActiveAppAdmin($viewer);
    }

    private static function person(int|string|null $profileId): ?string
    {
        return $profileId === null ? null : AccountResource::getUrl('view', ['record' => $profileId]);
    }

    private static function verified(?BsfVerified $facility): ?string
    {
        return $facility === null || $facility->status === BsfStatus::Decommissioned
            ? null
            : BsfVerifiedResource::getUrl('view', ['record' => $facility->getKey()]);
    }

    private static function unverified(?BsfUnverified $facility): ?string
    {
        return $facility === null || $facility->promoted_to_bsf_verified_id !== null
            ? null
            : UnverifiedFacilityResource::getUrl('edit', ['record' => $facility->getKey()]);
    }
}
