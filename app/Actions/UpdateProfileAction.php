<?php

namespace App\Actions;

use App\Enums\AccountRole;
use App\Models\Profile;
use App\Models\User;
use App\Services\Access\ManageableAccounts;
use App\Services\AuditService;
use App\Support\AddressLabel;
use App\Support\DonorAge;
use App\Support\NameSuffix;
use App\Support\PersonName;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R1.18: correct a person's identity details (name, suffix, sex, birthdate) and address (barangay).
 *
 * The actor must reach everyone who holds an account on the profile
 * (ManageableAccounts::canEditProfile), the same identity rules as registration
 * apply (one person, one profile; a generational suffix only; at least 16 for
 * someone with an account), and the edit uses the profile's version for optimistic
 * concurrency. Every changed field is recorded with its old and new value.
 */
class UpdateProfileAction
{
    private const FIELDS = ['last_name', 'first_name', 'middle_name', 'suffix', 'sex', 'birthdate'];

    public function __construct(private readonly AuditService $audits) {}

    /**
     * @param  array{last_name: string, first_name: string, middle_name?: string|null, suffix?: string|null, sex: string, birthdate: string, barangay_id?: int|null}  $data
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function handle(Profile $profile, array $data, User $actor, int $baseVersion, ?string $actorRole = null): Profile
    {
        if (! app(ManageableAccounts::class)->canEditProfile($actor, $profile)) {
            throw new AuthorizationException('You are not allowed to edit this profile.');
        }

        return DB::transaction(function () use ($profile, $data, $actor, $baseVersion, $actorRole): Profile {
            $profile = Profile::query()->lockForUpdate()->findOrFail($profile->getKey());

            if ((int) $profile->version !== $baseVersion) {
                throw ValidationException::withMessages(['last_name' => 'This profile was changed by someone else. Reload and try again.']);
            }

            if (! NameSuffix::isValid($data['suffix'] ?? null)) {
                throw ValidationException::withMessages(['suffix' => NameSuffix::message()]);
            }

            $new = [
                // R1.1: names are compared as they will be kept, in capitals, so retyping the same name changes nothing.
                'last_name' => (string) PersonName::normalize((string) $data['last_name']),
                'first_name' => (string) PersonName::normalize((string) $data['first_name']),
                'middle_name' => (string) PersonName::normalize((string) ($data['middle_name'] ?? '')),
                'suffix' => filled($data['suffix'] ?? null) ? NameSuffix::normalize((string) $data['suffix']) : null,
                'sex' => (string) $data['sex'],
                'birthdate' => Carbon::parse($data['birthdate'])->toDateString(),
            ];

            if ($new['last_name'] === '' || $new['first_name'] === '') {
                throw ValidationException::withMessages(['last_name' => 'A last name and a first name are required.']);
            }

            // R1.18: nobody on file is made younger than 16, with an account or without one.
            if (DonorAge::tooYoungOn($new['birthdate'], now())) {
                throw ValidationException::withMessages(['birthdate' => 'A person must be at least '.DonorAge::MINIMUM.'.']);
            }

            $other = Profile::findByIdentity($new['last_name'], $new['first_name'], $new['middle_name'], $new['suffix'], $new['sex'], $new['birthdate']);

            if ($other !== null && (int) $other->getKey() !== (int) $profile->getKey()) {
                throw ValidationException::withMessages(['last_name' => "{$other->full_name} is already registered with these details."]);
            }

            $changes = [];

            // The address is changed only when one is given, and recorded by name, not by id.
            if (filled($data['barangay_id'] ?? null) && (int) $data['barangay_id'] !== (int) $profile->barangay_id) {
                $changes['address'] = [
                    'from' => AddressLabel::forBarangay($profile->barangay_id),
                    'to' => AddressLabel::forBarangay((int) $data['barangay_id']),
                ];
                $new['barangay_id'] = (int) $data['barangay_id'];
            }

            foreach (self::FIELDS as $field) {
                $before = $field === 'birthdate' ? Carbon::parse($profile->birthdate)->toDateString() : (string) ($profile->{$field} ?? '');
                $after = (string) ($new[$field] ?? '');

                if ($before !== $after) {
                    $changes[$field] = ['from' => $before, 'to' => $after];
                }
            }

            if ($changes === []) {
                return $profile;
            }

            $profile->update($new);
            $profile->increment('version');

            $this->audits->record(
                code: 'PROFILE_UPDATED',
                subjectType: 'profiles',
                subjectId: $profile->id,
                description: "Updated the profile of {$profile->full_name}",
                details: ['changes' => $changes],
                actor: $actor,
                actorRole: $actorRole ?? AccountRole::AppAdministrator->value,
            );

            return $profile->refresh();
        });
    }
}
