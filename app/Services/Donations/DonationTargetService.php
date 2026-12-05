<?php

namespace App\Services\Donations;

use App\Enums\BloodComponent;
use App\Enums\BloodRequestStatus;
use App\Enums\BloodUnitStatus;
use App\Enums\BsfStatus;
use App\Enums\DonationAttemptStatus;
use App\Models\BloodRequest;
use App\Models\BloodRequestUnit;
use App\Models\BloodServiceFacility;
use App\Models\BsfStaffAccount;
use App\Models\BsfUnverified;
use App\Models\BsfVerified;
use App\Models\DonationAttempt;
use App\Models\Donor;
use App\Services\BloodRequests\BloodRequestVisibility;
use App\Services\BloodRequests\PaperRequestReference;
use App\Support\ShortCode;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class DonationTargetService
{
    public function __construct(
        private readonly BloodRequestVisibility $visibility,
    ) {}

    /**
     * R4.1/R5.1: a REQUESTED attempt is bound to the request as a whole, and
     * may only be started against a request whose status is PENDING — not
     * UNITS_ON_SITE, where every slot already has a unit assigned and there is
     * nothing left for a new donor to attempt toward.
     */
    public function lockRequest(string $requestId, BsfVerified $collectingBank): BloodRequest
    {
        $request = BloodRequest::query()
            ->whereKey($requestId)
            ->lockForUpdate()
            ->first();

        if ($request === null) {
            throw ValidationException::withMessages([
                'request_id' => 'The selected blood request no longer exists.',
            ]);
        }

        $this->assertRequestTargetable($request, $collectingBank);

        return $request;
    }

    /**
     * R5.2: choosing a request as a donation's target - at intake, or when staff
     * retarget an attempt. A request made for an unverified facility belongs to
     * the one attempt that created it, so it is never a valid choice here.
     * (Collection resolves the attempt's own request through lockRequest(),
     * which is why the exclusion lives here and not in the shared check.)
     */
    public function lockRequestForNewTarget(string $requestId, BsfVerified $collectingBank): BloodRequest
    {
        $request = $this->lockRequest($requestId, $collectingBank);

        if ($request->from_unverified_bsf_id !== null) {
            throw ValidationException::withMessages([
                'request_id' => 'A request on behalf of an unverified facility\'s patient belongs to the donation that created it and cannot be chosen as a target.',
            ]);
        }

        return $request;
    }

    /**
     * R5.1: the number of donors attempting toward a request is not capped at
     * its slot count, so an existing attempt never makes a request
     * unavailable. Availability is a function of visibility and request status
     * only.
     */
    public function assertRequestTargetable(BloodRequest $request, BsfVerified $collectingBank): void
    {
        $staff = $this->staffAt($collectingBank);

        if ($staff === null || ! $this->visibility->mayView($request, $staff)) {
            throw ValidationException::withMessages([
                'request_id' => 'The selected blood request is not available to this facility.',
            ]);
        }

        if ($request->status !== BloodRequestStatus::Pending) {
            throw ValidationException::withMessages([
                'request_id' => 'A new donation attempt can only target a request that is still pending.',
            ]);
        }

        // R3.1: nothing new is linked to a suspended facility, its requests included.
        if (! $request->requesterIsActive()) {
            throw ValidationException::withMessages([
                'request_id' => 'The facility that asked for this blood is suspended, so it cannot be targeted now.',
            ]);
        }
    }

    /**
     * The visibility rule is expressed against a staff account, since that is
     * the shape every caller has and the one R5.1's own surface authorizes
     * against. A collecting bank always has at least one active staff account
     * if it is running a donation at all, so the lookup cannot be empty in
     * practice; the null branch just fails closed.
     */
    private function staffAt(BsfVerified $facility): ?BsfStaffAccount
    {
        return $facility->staffAccounts()->active()->first();
    }

    public function lockWalkinDestination(?int $destinationId, BsfVerified $collectingBank): ?BloodServiceFacility
    {
        if ($destinationId === null) {
            return null;
        }

        $destination = $this->destinationFacilities()
            ->whereKey($destinationId)
            ->lockForUpdate()
            ->first();

        if ($destination === null) {
            throw ValidationException::withMessages([
                'walkin_intended_bsf_id' => 'The selected intended facility is not available.',
            ]);
        }

        if ((int) $destination->getKey() === (int) $collectingBank->bsf_id) {
            throw ValidationException::withMessages([
                'walkin_intended_bsf_id' => 'Choose another facility or select this facility for an ordinary walk-in donation.',
            ]);
        }

        return $destination;
    }

    public function compatibilityLabel(DonationAttempt $attempt): string
    {
        if ($attempt->request_id === null) {
            return 'Not applicable';
        }

        $request = $attempt->request;

        if ($request === null) {
            return 'Request unavailable';
        }

        $group = $this->knownBloodType($attempt);

        if ($group === null) {
            return 'Awaiting initial screening';
        }

        return $this->canGive($group[0], $group[1], $request)
            ? 'Compatible'
            : 'Incompatible';
    }

    /**
     * B93: why the request cannot take this donor's blood now, or null when the donation can go on toward it. That is
     * when the request is no longer pending, the facility that asked is suspended, nothing waits for blood, or the
     * donor's blood type cannot give toward what still waits. A walk-in has no request to fall out of step with.
     */
    public function blockedReason(DonationAttempt $attempt): ?string
    {
        if ($attempt->request_id === null || ! $attempt->status->isOpen()) {
            return null;
        }

        $request = $attempt->request;

        if ($request === null) {
            return 'The blood request this donation is for is no longer available.';
        }

        if ($request->status !== BloodRequestStatus::Pending) {
            return 'The blood request this donation is for is no longer pending.';
        }

        if (! $request->requesterIsActive()) {
            return 'The facility that asked for this blood is suspended, so nothing can be collected toward its request.';
        }

        if ($this->openComponents($request) === []) {
            return 'The blood request this donation is for has no slots left waiting for blood.';
        }

        $known = $this->knownBloodType($attempt);

        return $known !== null && ! $this->canGive($known[0], $known[1], $request)
            ? $this->cannotGiveReason($known[0], $known[1], $request)
            : null;
    }

    /**
     * B93: why the stage the attempt waits on cannot be passed, or null. Only initial screening (which fixes the blood
     * type against the request) and collection (which makes the unit for it) depend on the target; the other stages
     * are about the donor, and a failed result (a deferral) or a cancellation is never held back.
     */
    public function passBlockedReason(DonationAttempt $attempt): ?string
    {
        return in_array($attempt->status, [DonationAttemptStatus::WaitingInitialScreening, DonationAttemptStatus::WaitingPhlebotomy], true)
            ? $this->blockedReason($attempt)
            : null;
    }

    /** B93: the server's side of passBlockedReason(): passing the stage is refused, in the same words. */
    public function assertCanPass(DonationAttempt $attempt): void
    {
        $reason = $this->passBlockedReason($attempt);

        if ($reason !== null) {
            throw ValidationException::withMessages(['request_id' => $reason.' Change the target to continue.']);
        }
    }

    /**
     * R4.1: the redirect's trigger condition, as one predicate: the donor's known blood type (screened for this
     * attempt, else on their record) cannot give toward what the request still waits for. The wizard's prompt and the
     * overview's warning share it, so they cannot disagree about what "incompatible" means.
     */
    public function isTargetIncompatible(DonationAttempt $attempt): bool
    {
        $known = $this->knownBloodType($attempt);

        if ($attempt->request_id === null || $known === null) {
            return false;
        }

        $request = $attempt->request;

        return $request !== null && ! $this->canGive($known[0], $known[1], $request);
    }

    /**
     * R4.1: whether a donor of this group can give toward a request: only the request's own blood type and Rh, since a
     * unit serves a request of exactly its type (R5.2).
     */
    public function canGive(string $type, string $rhFactor, BloodRequest $request): bool
    {
        return $type === (string) $request->blood_type && $rhFactor === (string) $request->rh_factor;
    }

    /**
     * The components a request still waits for a unit of, one entry for each (BloodComponent values).
     *
     * @return list<string>
     */
    public function openComponents(BloodRequest $request): array
    {
        // The slots a list already loaded are read as they are, so a table of attempts costs no query per row.
        $slots = $request->relationLoaded('units') ? $request->units : $request->units()->get();

        return $slots
            ->filter(fn (BloodRequestUnit $slot): bool => $slot->status->isOpenForMatch())
            ->map(fn (BloodRequestUnit $slot): string => (string) $slot->component)
            ->unique()
            ->values()
            ->all();
    }

    /** R4.1: why a donor of this group cannot be aimed at the request, so staff are never left guessing why a target was refused. */
    public function cannotGiveReason(string $type, string $rhFactor, BloodRequest $request): string
    {
        return sprintf(
            'A donor of %s cannot give toward this request: the patient is %s, and only the same blood type and Rh can be used.',
            $this->groupLabel($type, $rhFactor),
            $this->groupLabel((string) $request->blood_type, (string) $request->rh_factor),
        );
    }

    private function groupLabel(string $type, string $rhFactor): string
    {
        return $type.($rhFactor === 'POSITIVE' ? '+' : '-');
    }

    /**
     * The facilities a walk-in may be directed at: every destination facility except the
     * one collecting, which is what "another facility's inventory" means and why
     * this facility is excluded. Expressed once here because intake and the
     * collection-time redirect both need the same list, and two copies of the
     * same eligibility query are two chances to drift.
     *
     * @return array<string, string> keyed by facility id
     */
    public function walkinDestinationOptions(): array
    {
        $tenant = Filament::getTenant();

        return $this->destinationFacilities()
            ->with('verified:id,bsf_id')
            ->when($tenant !== null, fn ($query) => $query->whereKeyNot($tenant->bsf_id))
            ->orderBy('full_name')
            ->get()
            ->mapWithKeys(fn (BloodServiceFacility $facility): array => [
                $facility->getKey() => $facility->full_name.($facility->verified === null ? ' (unverified)' : ''),
            ])
            ->all();
    }

    /**
     * R4.1/R4.2.7: the facilities a unit or a donation can be set aside for as stock: an active verified facility (a
     * suspended one is frozen and is offered for nothing new, R3.1), or an unverified one that has not been verified
     * since (a frozen one is no longer a facility). Expressed once, for the intake, the collection, the Reserve wizard
     * and the pickers.
     *
     * @return Builder<BloodServiceFacility>
     */
    public function destinationFacilities(): Builder
    {
        return BloodServiceFacility::query()->where(fn (Builder $query): Builder => $query
            ->whereHas('verified', fn (Builder $verified): Builder => $verified->where('status', BsfStatus::Active))
            ->orWhereHas('unverified', fn (Builder $unverified): Builder => $unverified->whereNull('promoted_to_bsf_verified_id')));
    }

    /**
     * R4.1: a target change never releases a slot, because no slot was ever
     * bound to the attempt. Nothing to undo on the request side.
     */
    public function assertCompatible(DonationAttempt $attempt, BloodRequest $request): void
    {
        // The donor's type may not be known yet (before initial screening, with none on record): then there is
        // nothing to compare, as at intake. It is checked again once it is known, and at collection.
        $known = $this->knownBloodType($attempt);

        if ($known !== null && ! $this->canGive($known[0], $known[1], $request)) {
            throw ValidationException::withMessages([
                'request_id' => $this->cannotGiveReason($known[0], $known[1], $request),
            ]);
        }
    }

    /**
     * R4.1: what another facility wants of a walk-in donation made for it: how the blood is kept (processed into
     * components, or kept as whole blood) and, when not left to the donor's own, the blood type ("A+" … "O-"). Both
     * belong to that target and to no other.
     *
     * @return array{0: string|null, 1: string|null} the blood type and the Rh factor
     */
    public function walkinWishes(?int $walkinIntendedBsfId, ?string $path, ?string $group): array
    {
        if ($path === null && $group === null) {
            return [null, null];
        }

        if ($walkinIntendedBsfId === null) {
            throw ValidationException::withMessages([
                'walkin_collection_path' => 'A collection and a blood type can only be asked for by another facility\'s stock.',
            ]);
        }

        if ($path !== null && ! in_array($path, [BloodUnitStatus::Processing->value, BloodUnitStatus::Quarantined->value], true)) {
            throw ValidationException::withMessages([
                'walkin_collection_path' => 'Choose whether the blood is processed into components or kept as whole blood.',
            ]);
        }

        if ($group === null) {
            return [null, null];
        }

        return $this->parseBloodGroup($group, 'walkin_blood_type', 'Choose a blood type, or leave it as the donor\'s own.');
    }

    /**
     * A blood type as written on a bag ("A+" … "O-") taken apart into its type and Rh factor.
     *
     * @return array{0: string, 1: string}
     */
    public function parseBloodGroup(string $group, string $field, string $message = 'Choose a blood type.'): array
    {
        if (! preg_match('/^(AB|A|B|O)([+-])$/', $group, $found)) {
            throw ValidationException::withMessages([$field => $message]);
        }

        return [$found[1], $found[2] === '+' ? 'POSITIVE' : 'NEGATIVE'];
    }

    /**
     * R4.1: the components switched on in the form, which holds a switch for each ("PACKED_RBC" => true), or listed.
     *
     * @param  array<int|string, mixed>  $state
     * @return list<string> BloodComponent values
     */
    public function wantedComponents(array $state): array
    {
        $wanted = [];

        foreach ($state as $key => $value) {
            if (is_int($key) && is_string($value)) {
                $wanted[] = $value;
            } elseif (is_string($key) && filter_var($value, FILTER_VALIDATE_BOOLEAN)) {
                $wanted[] = $key;
            }
        }

        return $wanted;
    }

    /**
     * R4.1/R5.2: the paper request the wizards state, as the request is made from it: the unverified facility (the form
     * holds its facility id; the request refers to its unverified record), the patient, the patient's blood type and the
     * components, each of which becomes a slot (whole blood, or up to three components).
     *
     * The blood type is the donor's own when it is known (a unit serves only a request of exactly its type), otherwise the
     * one the form asks for.
     *
     * @param  array<string, mixed>  $data  the form's `paper_facility_id`, `physician`, `patient_*`, `paper_blood_group`, `paper_components`
     * @param  array{0: string, 1: string}|null  $known  the donor's blood type when known
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function paperRequestFrom(array $data, ?array $known): array
    {
        $facility = filled($data['paper_facility_id'] ?? null)
            ? BsfUnverified::query()->where('bsf_id', (int) $data['paper_facility_id'])->notPromoted()->value('id')
            : null;

        if ($facility === null) {
            throw ValidationException::withMessages([
                'paper_facility_id' => 'Choose the unverified facility whose request this is.',
            ]);
        }

        [$type, $rhFactor] = $known ?? $this->parseBloodGroup((string) ($data['paper_blood_group'] ?? ''), 'paper_blood_group', 'Choose the blood type the request asks for.');

        $wanted = $this->wantedComponents((array) ($data['paper_components'] ?? []));
        $this->assertWantedComponents($wanted, 'paper_components');

        return [
            'from_unverified_bsf_id' => (int) $facility,
            'physician' => $data['physician'] ?? null,
            'patient_name' => $data['patient_name'] ?? null,
            'blood_type' => $type,
            'rh_factor' => $rhFactor,
            'slots' => array_map(fn (string $component): array => ['component' => $component, 'quantity' => 1], array_values(array_unique($wanted))),
        ];
    }

    /**
     * R4.1, R5.2: a target in words, from its `describe()`: where the donation was going. A paper request is named with
     * its facility, and with the patient to the facility that made it (R7.4), which is how it is found again once the
     * donation has been pointed elsewhere.
     *
     * @param  array<string, mixed>  $target
     */
    public function targetLabel(array $target, ?int $viewerFacilityId): string
    {
        return match ($target['type'] ?? null) {
            'REQUESTED' => app(PaperRequestReference::class)->line((string) ($target['request_id'] ?? ''), $viewerFacilityId)
                ?? 'Blood request '.ShortCode::of((string) ($target['request_id'] ?? '')),
            'WALK_IN_OTHER_FACILITY' => 'Stock for '.(BloodServiceFacility::query()->find($target['facility_id'] ?? null)?->display_name ?? 'another facility'),
            default => 'This blood bank\'s inventory',
        };
    }

    /**
     * R5.2: what a paper request asks for must be one or more of the four components, and whole blood on its own: a
     * request is for whole blood or for processed components, since one donation is collected as one or the other.
     *
     * @param  list<string>  $wanted  BloodComponent values
     *
     * @throws ValidationException
     */
    public function assertWantedComponents(array $wanted, string $field): void
    {
        $wanted = array_values(array_unique($wanted));

        if ($wanted === [] || array_diff($wanted, array_keys(BloodComponent::options())) !== []) {
            throw ValidationException::withMessages([$field => 'Choose what the request asks for.']);
        }

        if (in_array(BloodComponent::WholeBlood->value, $wanted, true) && count($wanted) > 1) {
            throw ValidationException::withMessages([$field => 'Whole blood cannot be asked for together with components.']);
        }
    }

    /**
     * R4.1 (B29): the blood type ("O+") the initial screening is fixed to, or null when staff choose it. A donation toward
     * a blood request is fixed to the request's type: passing the screening confirms the donor is that type, and if the
     * result differs staff tell the donor and change the target first. A donation for another facility's stock is fixed
     * to the type that facility asked for, when it asked for one and the donor has none on record.
     */
    public function wantedBloodGroup(DonationAttempt $attempt): ?string
    {
        $donor = $attempt->donor;

        if ($attempt->request_id !== null) {
            $request = $attempt->request;

            return $request === null ? null : $this->groupLabel((string) $request->blood_type, (string) $request->rh_factor);
        }

        if ($donor?->blood_type !== null && $donor?->rh_factor !== null) {
            return null;
        }

        if ($attempt->walkin_blood_type === null || $attempt->walkin_rh_factor === null) {
            return null;
        }

        return $this->groupLabel($attempt->walkin_blood_type, $attempt->walkin_rh_factor);
    }

    /**
     * R4.1: a donor whose blood type is on record can only donate toward a request they can give toward (canGive()). A
     * donor with none on record is not judged here: their type is found at initial screening, which is where a mismatch
     * is met.
     */
    public function assertDonorMatches(Donor $donor, BloodRequest $request): void
    {
        if ($donor->blood_type === null || $donor->rh_factor === null) {
            return;
        }

        if (! $this->canGive($donor->blood_type, $donor->rh_factor, $request)) {
            throw ValidationException::withMessages([
                'request_id' => $this->cannotGiveReason($donor->blood_type, $donor->rh_factor, $request),
            ]);
        }
    }

    /** The blood type the donor is known to have: the attempt's screening result, else the donor's record. */
    public function knownBloodType(DonationAttempt $attempt): ?array
    {
        $type = $attempt->blood_type ?? $attempt->donor?->blood_type;
        $rh = $attempt->rh_factor ?? $attempt->donor?->rh_factor;

        return $type === null || $rh === null ? null : [$type, $rh];
    }

    public function describe(DonationAttempt $attempt): array
    {
        if ($attempt->request_id !== null) {
            return [
                'type' => 'REQUESTED',
                'request_id' => $attempt->request_id,
            ];
        }

        if ($attempt->walkin_intended_bsf_id !== null) {
            return [
                'type' => 'WALK_IN_OTHER_FACILITY',
                'facility_id' => $attempt->walkin_intended_bsf_id,
                ...($attempt->walkin_collection_path === null ? [] : [
                    'collection' => $attempt->walkin_collection_path,
                    'blood_type' => $attempt->walkin_blood_type === null
                    ? null
                    : $attempt->walkin_blood_type.($attempt->walkin_rh_factor === 'POSITIVE' ? '+' : '-'),
                ]),
            ];
        }

        return ['type' => 'WALK_IN_CURRENT_FACILITY'];
    }
}
