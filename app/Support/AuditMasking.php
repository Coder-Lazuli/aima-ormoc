<?php

namespace App\Support;

use App\Models\Audit;
use App\Models\UnmaskRequest;
use App\Models\User;

class AuditMasking
{
    public const PLACEHOLDER = 'This audit may contain personal information';

    /**
     * R7.3 — An audit row is masked when its action type carries personal
     * information, the subject is not the viewer's own records, and the
     * viewer has no active (15-minute) unmask window open on the row.
     * The acting admin is never exempt.
     */
    public static function shouldMask(Audit $audit, ?User $viewer): bool
    {
        if ($viewer === null) {
            return false;
        }

        $action = $audit->action;

        if ($action === null || ! $action->contains_personal_info) {
            return false;
        }

        if (self::isOwnRecord($audit, $viewer)) {
            return false;
        }

        return ! self::hasActiveUnmaskFor($audit, $viewer);
    }

    public static function descriptionFor(Audit $audit, ?User $viewer): ?string
    {
        return self::shouldMask($audit, $viewer) ? self::PLACEHOLDER : $audit->description;
    }

    public static function hasActiveUnmaskFor(Audit $audit, ?User $viewer): bool
    {
        $account = $viewer?->appAdminAccount;

        if ($account === null) {
            return false;
        }

        return UnmaskRequest::query()
            ->where('audit_id', $audit->id)
            ->where('requested_by', $account->id)
            ->active()
            ->exists();
    }

    private static function isOwnRecord(Audit $audit, User $viewer): bool
    {
        if ($audit->subject_type === 'users') {
            return (int) $audit->subject_id === (int) $viewer->id;
        }

        if ($audit->subject_type === 'profiles') {
            return $viewer->profile_id !== null && (int) $audit->subject_id === (int) $viewer->profile_id;
        }

        return false;
    }
}
