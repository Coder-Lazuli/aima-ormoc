<?php

namespace App\Actions;

use App\Enums\BloodUnitStatus;
use App\Enums\BsfStatus;
use App\Enums\DonationAction;
use App\Models\BsfStaffAccount;
use App\Models\DonationAttempt;
use App\Services\BloodRequests\UnverifiedRequestSettler;
use App\Services\Donations\DonationTargetService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ChangeDonationTargetAction
{
    public function __construct(
        private readonly DonationTargetService $targets,
        private readonly UnverifiedRequestSettler $unverified,
        private readonly CreateBloodRequestAction $createRequest,
    ) {}

    public function handle(
        DonationAttempt $attempt,
        DonationAction $action,
        array $data,
        BsfStaffAccount $actor,
        ?int $baseVersion = null,
    ): DonationAttempt {
        if (! $action->requiresDetails()) {
            throw ValidationException::withMessages([
                'action' => 'The selected action is not a donation target-change action.',
            ]);
        }

        return DB::transaction(function () use ($attempt, $action, $data, $actor, $baseVersion): DonationAttempt {
            $attempt = DonationAttempt::query()
                ->whereKey($attempt->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertVersion($attempt, $baseVersion);
            $this->authorize($attempt, $actor);

            // The target can be changed at any point of the donation, until it ends.
            if (! $attempt->status->isOpen()) {
                throw ValidationException::withMessages([
                    'status' => 'The donation target can only be changed while the attempt is in progress.',
                ]);
            }

            $validated = Validator::make($data, [
                'details' => ['required', 'string', 'max:2000', 'regex:/\S/'],
                'request_id' => ['nullable', 'string'],
                'walkin_intended_bsf_id' => ['nullable', 'integer'],
                'walkin_collection_path' => ['nullable', 'string'],
                // R5.2: an unverified facility's paper request to make for the donation, as the wizard states it.
                'paper_request' => ['nullable', 'array'],
                'walkin_blood_group' => ['nullable', 'string'],
            ])->validate();

            $oldTarget = $this->targets->describe($attempt);
            $oldRequest = $attempt->request;
            $resolved = $this->resolveTarget($attempt, $action, $validated, $actor);
            $requestId = $resolved['request_id'];

            // A target can be chosen again, with other details; the same target is not a change.
            if ($this->isCurrentTarget($attempt, $resolved)) {
                throw ValidationException::withMessages([
                    'target' => 'The donation already has that target. Change something about it, or choose another.',
                ]);
            }

            $attempt->update([
                'request_id' => $requestId,
                'walkin_intended_bsf_id' => $resolved['walkin_intended_bsf_id'],
                // R4.1: what another facility wants (how the blood is kept, the blood type) goes with that target;
                // a target that is not another facility's stock keeps none of it.
                'walkin_collection_path' => $resolved['walkin_collection_path'],
                'walkin_blood_type' => $resolved['walkin_blood_type'],
                'walkin_rh_factor' => $resolved['walkin_rh_factor'],
                'updated_at' => now(),
                'updated_by' => $actor->getKey(),
                'version' => $attempt->version + 1,
            ]);

            $this->recordTargetChange($attempt, $action, $validated['details'], $oldTarget, $actor);

            // R5.2: the request the attempt leaves behind was made for it alone.
            if ($oldRequest !== null && $oldRequest->getKey() !== $attempt->request_id) {
                $this->unverified->cancelOpenSlots($oldRequest, $actor, 'The donation that created this request was redirected elsewhere.');
            }

            return $attempt->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array{request_id: string|null, walkin_intended_bsf_id: int|null, walkin_collection_path: string|null, walkin_blood_type: string|null, walkin_rh_factor: string|null}
     */
    private function resolveTarget(
        DonationAttempt $attempt,
        DonationAction $action,
        array $validated,
        BsfStaffAccount $actor,
    ): array {
        if ($action === DonationAction::ChangeToWalkIn) {
            $walkinIntendedBsfId = $validated['walkin_intended_bsf_id'] ?? null;
            $this->targets->lockWalkinDestination($walkinIntendedBsfId, $attempt->bloodBank);

            // Another facility's stock: how the blood is kept (processed unless said otherwise, or as it was) and the
            // blood type wanted (not asked once the donor's type is known).
            $path = null;
            $group = null;

            if ($walkinIntendedBsfId !== null) {
                $path = $validated['walkin_collection_path'] ?? $attempt->walkin_collection_path ?? BloodUnitStatus::Processing->value;

                if ($this->targets->knownBloodType($attempt) === null) {
                    $given = $validated['walkin_blood_group'] ?? null;
                    $group = $given === 'ANY'
                        ? null
                        : ($given ?? ($attempt->walkin_blood_type === null ? null : $attempt->walkin_blood_type.($attempt->walkin_rh_factor === 'POSITIVE' ? '+' : '-')));
                }
            }

            [$type, $rh] = $this->targets->walkinWishes($walkinIntendedBsfId, $path, $group);

            return [
                'request_id' => null,
                'walkin_intended_bsf_id' => $walkinIntendedBsfId,
                'walkin_collection_path' => $path,
                'walkin_blood_type' => $type,
                'walkin_rh_factor' => $rh,
            ];
        }

        if ($action === DonationAction::ChangeToRequested && $attempt->request_id !== null) {
            throw ValidationException::withMessages([
                'request_id' => 'This attempt is already a requested donation.',
            ]);
        }

        if ($action === DonationAction::RequestChanged && $attempt->request_id === null) {
            throw ValidationException::withMessages([
                'request_id' => 'This attempt is not currently linked to a blood request.',
            ]);
        }

        if (($paper = $validated['paper_request'] ?? null) !== null) {
            // R5.2: the donation's own paper request, made here for it. It is not a request anyone could have chosen.
            $this->assertNotTheCurrentPaperRequest($attempt, $paper);

            $created = $this->createRequest->handle($paper, $actor, (int) ($paper['from_unverified_bsf_id'] ?? 0));
            $request = $this->targets->lockRequest($created->getKey(), $attempt->bloodBank);
            $this->targets->assertCompatible($attempt, $request);

            return [
                'request_id' => $request->getKey(),
                'walkin_intended_bsf_id' => null,
                'walkin_collection_path' => null,
                'walkin_blood_type' => null,
                'walkin_rh_factor' => null,
            ];
        }

        $requestId = $validated['request_id'] ?? null;

        if ($requestId === null) {
            throw ValidationException::withMessages([
                'request_id' => 'Select the blood request for the revised target.',
            ]);
        }

        $request = $this->targets->lockRequestForNewTarget($requestId, $attempt->bloodBank);
        $this->targets->assertCompatible($attempt, $request);

        return [
            'request_id' => $requestId,
            'walkin_intended_bsf_id' => null,
            'walkin_collection_path' => null,
            'walkin_blood_type' => null,
            'walkin_rh_factor' => null,
        ];
    }

    /**
     * Whether what was resolved is what the attempt already has: the same request, or the same facility kept the same
     * way for the same blood type.
     *
     * @param  array{request_id: string|null, walkin_intended_bsf_id: int|null, walkin_collection_path: string|null, walkin_blood_type: string|null, walkin_rh_factor: string|null}  $resolved
     */
    private function isCurrentTarget(DonationAttempt $attempt, array $resolved): bool
    {
        return $resolved['request_id'] === $attempt->request_id
            && (int) $resolved['walkin_intended_bsf_id'] === (int) $attempt->walkin_intended_bsf_id
            && $resolved['walkin_collection_path'] === $attempt->walkin_collection_path
            && $resolved['walkin_blood_type'] === $attempt->walkin_blood_type
            && $resolved['walkin_rh_factor'] === $attempt->walkin_rh_factor;
    }

    /**
     * R5.2: a paper request that repeats the one the donation already has (the same facility, patient, blood type and
     * components) changes nothing, so it is refused rather than made twice.
     *
     * @param  array<string, mixed>  $paper
     */
    private function assertNotTheCurrentPaperRequest(DonationAttempt $attempt, array $paper): void
    {
        $current = $attempt->request;

        if ($current === null || $current->from_unverified_bsf_id === null) {
            return;
        }

        $normal = fn (mixed $value): string => mb_strtolower(trim((string) $value));
        $slots = fn (iterable $components): array => collect($components)->sort()->values()->all();

        $same = (int) $current->from_unverified_bsf_id === (int) ($paper['from_unverified_bsf_id'] ?? 0)
            && $current->blood_type === ($paper['blood_type'] ?? null)
            && $current->rh_factor === ($paper['rh_factor'] ?? null)
            && $normal($current->patient_name) === $normal($paper['patient_name'] ?? '')
            && $slots($current->units()->pluck('component')) === $slots(array_column($paper['slots'] ?? [], 'component'));

        if ($same) {
            throw ValidationException::withMessages([
                'target' => 'The donation already has that paper request. Change something about it, or choose another.',
            ]);
        }
    }

    /**
     * @param  array{type: string, request_id?: string, facility_id?: int}  $oldTarget
     */
    private function recordTargetChange(
        DonationAttempt $attempt,
        DonationAction $action,
        string $reason,
        array $oldTarget,
        BsfStaffAccount $actor,
    ): void {
        $attempt->timeline()->create([
            'action' => $action,
            'details' => [
                'reason' => $reason,
                'from' => $oldTarget,
                'to' => $this->targets->describe($attempt),
            ],
            'recorded_by' => $actor->getKey(),
            'occured_at' => now(),
        ]);
    }

    private function assertVersion(DonationAttempt $attempt, ?int $baseVersion): void
    {
        if ($baseVersion !== null && (int) $baseVersion !== (int) $attempt->version) {
            throw ValidationException::withMessages([
                'version' => 'This record was modified by another user. Please refresh and try again.',
            ]);
        }
    }

    private function authorize(DonationAttempt $attempt, BsfStaffAccount $actor): void
    {
        $actor->loadMissing('bsfVerified');

        if (
            $actor->suspended
            || $actor->bsfVerified?->status !== BsfStatus::Active
            || ! $actor->canPerformBankOnlyActions()
            || (int) $attempt->blood_bank_id !== (int) $actor->bsf_verified_id
        ) {
            throw new AuthorizationException('Only active staff of the blood bank holding this attempt can update it.');
        }
    }
}
