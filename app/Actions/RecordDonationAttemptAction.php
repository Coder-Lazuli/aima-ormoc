<?php

namespace App\Actions;

use App\Enums\BloodUnitStatus;
use App\Enums\ProfileBlockStatus;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\DonationAttempt;
use App\Models\Donor;
use App\Models\Profile;
use App\Models\User;
use App\Services\Donations\DonationTargetService;
use App\Support\DonationIntakeSteps;
use App\Support\DonorAge;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R1.1, R4.1, R4.5: record a donation attempt for a person at the desk, in one
 * transaction, whoever they are.
 *
 * The person is an existing profile (picked, or matched from the typed
 * details) or a new one. A donor record is never made on its own: it is made
 * here, together with the attempt that gives it a reason to exist, so a donor
 * with no attempt cannot come out of the desk.
 *
 * In order, so a refusal leaves nothing behind:
 *  1. the person must be pickable: not currently donating and eligible;
 *  2. a blocked profile is unblocked (`resumed_processing`, R2.3) only when
 *     staff confirmed the person is here to donate; it is read-only until then;
 *  3. a photo is set where there is none (never replacing one); the address on
 *     file is never changed here;
 *  4. the donor record is made if there is none; a donor with no account has each contact
 *     their record claims reconfirmed or removed (R2.5), and the contacts given are claimed
 *     by it (R4.5);
 *  5. the attempt is started for this blood bank's own inventory, from a blood drive or the
 *     bank itself, beginning now or at the time staff state (never in the future, and never
 *     before the donor could have donated).
 */
class RecordDonationAttemptAction
{
    public function __construct(
        private readonly SearchProfilesForDonationAction $search,
        private readonly SetProfilePhotoAction $photo,
        private readonly DonorContactIntake $contacts,
        private readonly ReconfirmDonorContactsAction $reconfirm,
        private readonly UnblockProfileAction $unblock,
        private readonly StartDonationAttemptAction $start,
        private readonly DonationTargetService $targets,
    ) {}

    /**
     * @param  array{profile_id?: int|string|null, last_name?: string|null, first_name?: string|null, middle_name?: string|null, suffix?: string|null, sex?: string|null, birthdate?: string|null, barangay_id?: int|null, email?: string|null, phone?: string|null, photo?: string|null, unblock_blocked?: bool|null, contact_answers?: array<int|string, string>|null}  $data
     *
     * @throws ValidationException
     */
    public function handle(array $data, User $actor, BsfStaffAccount $staff, BsfVerified $bloodBank, string $actorRole): DonationAttempt
    {
        // Checked first, so a missing drive or time leaves nothing behind.
        [$driveId, $startedAt] = $this->sourceAndStart($data);

        return DB::transaction(function () use ($data, $actor, $staff, $bloodBank, $actorRole, $driveId, $startedAt): DonationAttempt {
            $profile = $this->resolveProfile($data);

            if ($profile !== null) {
                $this->assertPickable($profile, $data);
            }

            // Checked before anything is written, so a bad contact leaves nothing.
            $given = $this->contacts->parse($data, $profile);
            $answers = is_array($data['contact_answers'] ?? null) ? $data['contact_answers'] : [];
            $this->contacts->assertReachable($profile, $given, $answers);

            $this->assertPhoto($profile, $data);

            if ($profile !== null && $profile->block_status === ProfileBlockStatus::Blocked) {
                $this->unblock->handle($profile, 'resumed_processing', $actor, $actorRole);
                $profile = $profile->refresh();
            }

            $profile = $profile === null
                ? $this->createProfile($data)
                : $this->updateProfile($profile, $data, $actor, $actorRole);

            $donor = Donor::query()->where('profile_id', $profile->getKey())->first()
                ?? Donor::create([
                    'profile_id' => $profile->getKey(),
                    'blood_type' => null,
                    'rh_factor' => null,
                    'deferral_status' => null,
                    'deferred_until' => null,
                ]);

            // Whoever has an account is reached through it: only the donor record's own claims are answered for.
            if ($donor->user === null) {
                $this->reconfirm->handle($donor, $answers, $actor, $actorRole);
            }

            foreach ($given as $parsed) {
                $this->contacts->claim($donor, $parsed, $actor, 'Donation attempt intake gave');
            }

            [$facilityId, $path, $group] = $this->anotherFacilitysStock($data, $donor);
            $requestId = $this->requestTarget($data);
            $paperRequest = $this->paperRequest($data, $donor);

            return $this->start->handle(
                donor: $donor,
                bloodBank: $bloodBank,
                actor: $staff,
                fromBloodDriveId: $driveId,
                requestId: $requestId,
                walkinIntendedBsfId: $facilityId,
                startedAt: $startedAt,
                walkinCollectionPath: $path,
                walkinBloodGroup: $group,
                unverifiedRequest: $paperRequest,
                parentalConsent: (bool) ($data['parental_consent'] ?? false),
            );
        });
    }

    /**
     * R4.1: the open blood request the donation is for, when that is the target. Any other target has none,
     * whatever the form still holds from an earlier choice. `StartDonationAttemptAction` judges the request.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    private function requestTarget(array $data): ?string
    {
        if (($data['target'] ?? 'inventory') !== 'request') {
            return null;
        }

        if (blank($data['request_id'] ?? null)) {
            throw ValidationException::withMessages([
                'request_id' => 'Choose the blood request the donation is for.',
            ]);
        }

        return (string) $data['request_id'];
    }

    /**
     * R4.1: the target "another facility's stock" with what that facility wants: the facility, how the blood
     * is kept (processed into components unless said otherwise) and the blood type (none when left as Any, or
     * when the donor already has one on record, which the wizard does not ask for then). Any other target
     * has none of these, whatever the form still holds from an earlier choice.
     * `StartDonationAttemptAction` judges what is given.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: int|null, 1: string|null, 2: string|null}
     *
     * @throws ValidationException
     */
    private function anotherFacilitysStock(array $data, Donor $donor): array
    {
        if (($data['target'] ?? 'inventory') !== 'other_facility') {
            return [null, null, null];
        }

        if (blank($data['walkin_intended_bsf_id'] ?? null)) {
            throw ValidationException::withMessages([
                'walkin_intended_bsf_id' => 'Choose the facility the donation is for.',
            ]);
        }

        $group = $donor->blood_type !== null && $donor->rh_factor !== null
            ? null
            : (filled($data['walkin_blood_group'] ?? null) && $data['walkin_blood_group'] !== 'ANY' ? (string) $data['walkin_blood_group'] : null);

        return [
            (int) $data['walkin_intended_bsf_id'],
            (string) ($data['walkin_collection_path'] ?? BloodUnitStatus::Processing->value),
            $group,
        ];
    }

    /**
     * R4.1/R5.2: an unverified facility's paper request, when that is the target. Any other target has none, whatever
     * the form still holds from an earlier choice. `StartDonationAttemptAction` makes the request and judges what is given.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     *
     * @throws ValidationException
     */
    private function paperRequest(array $data, Donor $donor): ?array
    {
        if (($data['target'] ?? 'inventory') !== 'unverified_request') {
            return null;
        }

        $known = $donor->blood_type !== null && $donor->rh_factor !== null ? [$donor->blood_type, $donor->rh_factor] : null;

        return $this->targets->paperRequestFrom($data, $known);
    }

    /**
     * Where the attempt came from and when it began, as the wizard states them. The drive and
     * the stated time are the attempt's own (R5.3, R4.1); what they must satisfy is judged by
     * `StartDonationAttemptAction`, which is the authority.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: int|null, 1: Carbon|null}
     *
     * @throws ValidationException
     */
    private function sourceAndStart(array $data): array
    {
        $driveId = null;

        if (($data['source'] ?? 'facility') === 'drive') {
            if (blank($data['from_blood_drive_id'] ?? null)) {
                throw ValidationException::withMessages(['from_blood_drive_id' => 'Choose the blood drive, or record it as this blood bank\'s own.']);
            }

            $driveId = (int) $data['from_blood_drive_id'];
        }

        $startedAt = null;

        if (($data['start_mode'] ?? 'now') === 'earlier') {
            if (blank($data['started_at'] ?? null)) {
                throw ValidationException::withMessages(['started_at' => 'Give the time the donation attempt began.']);
            }

            try {
                $startedAt = Carbon::parse((string) $data['started_at']);
            } catch (\Throwable) {
                throw ValidationException::withMessages(['started_at' => 'That is not a valid time.']);
            }
        }

        return [$driveId, $startedAt];
    }

    /**
     * The profile picked, else none: typed details that match someone on file are
     * refused, so no route attaches an attempt to a person nobody chose.
     *
     * @param  array<string, mixed>  $data
     */
    private function resolveProfile(array $data): ?Profile
    {
        if (filled($data['profile_id'] ?? null)) {
            return Profile::query()->find($data['profile_id'])
                ?? throw ValidationException::withMessages(['profile_id' => 'The selected person no longer exists.']);
        }

        $existing = Profile::findByIdentity(
            $data['last_name'] ?? null,
            $data['first_name'] ?? null,
            $data['middle_name'] ?? null,
            $data['suffix'] ?? null,
            $data['sex'] ?? null,
            $data['birthdate'] ?? null,
        );

        if ($existing !== null) {
            throw ValidationException::withMessages(['birthdate' => self::alreadyOnFileMessage($existing->full_name)]);
        }

        return null;
    }

    public static function alreadyOnFileMessage(string $name): string
    {
        return "{$name} is already on file. Search for them above and pick them.";
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assertPickable(Profile $profile, array $data): void
    {
        $match = $this->search->matchProfile($profile);
        $field = filled($data['profile_id'] ?? null) ? 'profile_id' : 'birthdate';

        if ($match->blocker !== null) {
            throw ValidationException::withMessages([$field => $match->blocker->message()]);
        }

        if ($match->isBlocked() && ! (bool) ($data['unblock_blocked'] ?? false)) {
            throw ValidationException::withMessages(['unblock_blocked' => self::blockedMessage()]);
        }
    }

    public static function blockedMessage(): string
    {
        return 'This person\'s profile is blocked. Confirm that they are here to donate, which unblocks it; otherwise it stays blocked.';
    }

    /**
     * The photo is required where one is needed and the environment asks for it.
     *
     * @param  array<string, mixed>  $data
     */
    private function assertPhoto(?Profile $profile, array $data): void
    {
        if (DonationIntakeSteps::photoNeeded($profile) && DonationIntakeSteps::photoRequired() && blank($data['photo'] ?? null)) {
            throw ValidationException::withMessages(['photo' => 'A photo of the person is required.']);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createProfile(array $data): Profile
    {
        if (blank($data['barangay_id'] ?? null)) {
            throw ValidationException::withMessages(['location' => 'Choose a valid province, city/municipality and barangay.']);
        }

        // R1.16, R4.1: a new donor is 16 to 65, both included, whatever way the action is reached.
        if (DonorAge::tooYoungOn($data['birthdate'], now())) {
            throw ValidationException::withMessages(['birthdate' => 'A person must be at least '.DonorAge::MINIMUM.'.']);
        }

        if (DonorAge::tooOldOn($data['birthdate'], now())) {
            throw ValidationException::withMessages(['birthdate' => 'A donor must be '.DonorAge::MAXIMUM.' or younger.']);
        }

        return Profile::create([
            'last_name' => $data['last_name'],
            'first_name' => $data['first_name'],
            'middle_name' => $data['middle_name'] ?? '',
            'suffix' => $data['suffix'] ?? null,
            'sex' => $data['sex'],
            'birthdate' => $data['birthdate'],
            'barangay_id' => $data['barangay_id'],
            'profile_img' => filled($data['photo'] ?? null) ? $data['photo'] : null,
            'block_status' => ProfileBlockStatus::Active->value,
        ]);
    }

    /**
     * A person picked from the list gets a photo when they have none. Their address
     * is never changed here. A blocked profile that was not unblocked was refused above.
     *
     * @param  array<string, mixed>  $data
     */
    private function updateProfile(Profile $profile, array $data, User $actor, string $actorRole): Profile
    {
        if (filled($data['photo'] ?? null)) {
            $this->photo->handle($profile, (string) $data['photo'], $actor, $actorRole, 'donation_attempt');
        }

        return $profile->refresh();
    }
}
