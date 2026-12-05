<?php

namespace App\Actions;

use App\Enums\ProfileBlockStatus;
use App\Models\Profile;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R4.1: give a profile its photo when it has none, as part of recording a
 * donation attempt. A photo already stored is never replaced here: that is the
 * person's own to change, and a desk intake must not overwrite it.
 *
 * The audit says a photo was added, not where it is stored. A blocked profile
 * is read-only (R2.2); the caller unblocks it first when taking part is what
 * unblocks it.
 */
class SetProfilePhotoAction
{
    public function __construct(private readonly AuditService $audits) {}

    /**
     * @param  string  $path  a path on the `public` disk, already stored by the upload
     * @param  string  $source  where it was taken: `donation_attempt`
     * @return bool whether the photo was set
     *
     * @throws ValidationException when the profile is blocked
     */
    public function handle(Profile $profile, string $path, User $actor, ?string $actorRole, string $source): bool
    {
        return DB::transaction(function () use ($profile, $path, $actor, $actorRole, $source): bool {
            $profile = Profile::query()->lockForUpdate()->findOrFail($profile->getKey());

            if ($profile->block_status === ProfileBlockStatus::Blocked) {
                throw ValidationException::withMessages([
                    'photo' => 'This person\'s profile is blocked, so its photo cannot be changed.',
                ]);
            }

            if (filled($profile->profile_img)) {
                return false;
            }

            $profile->update(['profile_img' => $path]);
            $profile->increment('version');

            $this->audits->record(
                code: 'PROFILE_UPDATED',
                subjectType: 'profiles',
                subjectId: $profile->id,
                description: "Added a photo to the profile of {$profile->full_name}",
                details: [
                    'changes' => ['photo' => ['from' => 'none', 'to' => 'added']],
                    'source' => $source,
                ],
                actor: $actor,
                actorRole: $actorRole,
            );

            return true;
        });
    }
}
