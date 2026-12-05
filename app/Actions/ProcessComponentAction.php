<?php

namespace App\Actions;

use App\Enums\AdditiveSolution;
use App\Enums\BloodComponent;
use App\Enums\BloodUnitAction;
use App\Enums\DerivationType;
use App\Models\BloodRequest;
use App\Models\BloodServiceFacility;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Models\DonationAttempt;
use App\Services\BloodRequests\UnverifiedRequestSettler;
use App\Services\BloodUnits\BatchPlacement;
use App\Services\BloodUnits\BloodRequestStatusRecomputer;
use App\Services\BloodUnits\BloodUnitCustody;
use App\Services\BloodUnits\BloodUnitExpiry;
use App\Services\BloodUnits\BloodUnitLifecycleService;
use App\Services\Donations\BloodRequestSlotMatcher;
use App\Support\BloodUnitEventTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.2 - component processing.
 *
 * Staff record the completed yield as a list (zero, one, or several) and the
 * whole thing lands in one transaction: the produced children, the root's
 * terminal PROCESSED_TO_COMPONENT, the automatic slot matching, and the
 * request's own derived status.
 */
class ProcessComponentAction
{
    /**
     * R4.2.2: the components a whole-blood unit can yield. WHOLE_BLOOD is not
     * among them - a whole-blood need is served by the QUARANTINED collection
     * path, which is the whole point of R4.2.1's decision being made at
     * collection. See BloodComponent::yieldableValues().
     */
    public function __construct(
        private readonly BloodUnitLifecycleService $lifecycle,
        private readonly BloodUnitCustody $custody,
        private readonly BloodRequestSlotMatcher $matcher,
        private readonly BatchPlacement $placement,
        private readonly BloodRequestStatusRecomputer $requests,
        private readonly UnverifiedRequestSettler $unverified,
        private readonly BloodUnitExpiry $expiry,
    ) {}

    /**
     * @param  array{components?: array<int, array<string, mixed>>, notes?: ?string}  $data
     * @return Collection<int, BloodUnit> the produced children
     */
    public function handle(
        BloodUnit $unit,
        array $data,
        BsfStaffAccount $actor,
        ?int $baseVersion = null,
    ): Collection {
        // B79: components are recorded before the collected unit expires. Past that it is held for discard here, before
        // the transaction, so a unit the timer has not reached yet cannot be processed on a stale page.
        $this->expiry->assertUsable($unit);

        return DB::transaction(function () use ($unit, $data, $actor, $baseVersion): Collection {
            $unit = BloodUnit::query()
                ->whereKey($unit->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertVersion($unit, $baseVersion);
            $this->custody->assertHeldBy($unit, $actor);
            $this->lifecycle->assertDerivable($unit);

            $validated = $this->validate($data);
            // Now, or the time staff state: never in the future, never before the unit's previous event.
            $occuredAt = BloodUnitEventTime::resolve($unit, isset($validated['occurred_at']) ? Carbon::parse($validated['occurred_at']) : null, now());

            // Children first: the child's starting status is derived from the
            // root's PROCESSING state, and only once the whole yield exists is
            // the root closed out as terminal.
            $children = collect($validated['components'])->map(
                fn (array $component): BloodUnit => $this->createChild($unit, $component, $actor, $occuredAt)
            );

            $this->lifecycle->record(
                $unit,
                BloodUnitAction::ProcessedToComponent,
                $actor,
                description: $children->isEmpty()
                    ? 'Processed to component; no components yielded.'
                    : sprintf('Processed to component; %d component(s) yielded.', $children->count()),
                notes: $validated['notes'] ?? null,
                occuredAt: $occuredAt,
            );

            $this->settleRequestSlots($unit, $actor, $occuredAt);

            return $children;
        });
    }

    /**
     * @param  array<string, mixed>  $component
     */
    private function createChild(
        BloodUnit $root,
        array $component,
        BsfStaffAccount $actor,
        Carbon $occuredAt,
    ): BloodUnit {
        // R4.2.10: what a bag collected for another facility's stock yields goes into a batch for that facility, the one the
        // other components joined or a new one. The bag itself was never in one: the facility it was collected for is the
        // donation's walk-in target.
        $destinationBsfId = $this->walkinDestination($root);

        $batch = $destinationBsfId === null || $root->keptBy === null
            ? null
            : $this->placement->forFacility(
                $root->keptBy,
                $actor,
                $destinationBsfId,
                sprintf('for %s when a donation was processed', BloodServiceFacility::query()->whereKey($destinationBsfId)->value('full_name')),
                $occuredAt,
            );

        $child = $this->lifecycle->createDerived(
            parent: $root,
            startingAction: BloodUnitAction::ProcessedFromWholeBlood,
            derivationType: DerivationType::ComponentProcessing,
            attributes: [
                'component' => $component['component'],
                // Not typed: the collection time plus this component's shelf life, which follows the
                // anticoagulant for packed RBC. A produced component is as full as it can be, so the one
                // volume is both the maximum and the current volume.
                'additive_solution' => $component['additive_solution'] ?? null,
                'expiration' => ($root->collection ?? $occuredAt)->copy()->addDays(
                    BloodComponent::from($component['component'])->shelfLifeDays((string) $root->anticoagulant, $component['additive_solution'] ?? null),
                ),
                'min_temp_c' => $component['min_temp_c'],
                'max_temp_c' => $component['max_temp_c'],
                'max_approx_volume_ml' => $component['volume_ml'],
                'current_approx_volume_ml' => $component['volume_ml'],
                // R4.2.2: a bag collected for another facility's stock (R4.1) passes the reservation on to
                // everything it yields, in a batch for the facility. It is told when they are stored, not now.
                'batch_id' => $batch?->getKey(),
            ],
            actor: $actor,
            description: sprintf(
                '%s produced from whole blood unit %s.',
                $component['component'],
                $root->getKey(),
            ),
            occuredAt: $occuredAt,
        );

        if ($batch !== null) {
            $child->timeline()->create([
                'action' => BloodUnitAction::Reserved,
                'recorded_by' => $actor->getKey(),
                'bsf_verified_id_at_time' => $child->kept_by_verified_bsf,
                'description' => 'Reserved for the facility the donation is for.',
                'occured_at' => $occuredAt,
                'batch_id' => $batch?->getKey(),
            ]);
        }

        // R4.2.2: auto-matching runs once, here, at the moment processing
        // completes. A child with no open slot left keeps both request_id and
        // request_unit_id NULL - fully untagged ordinary inventory, with the
        // provenance still reachable through the root.
        $this->matcher->linkComponentAtProcessing(
            $root,
            $child,
            $root->keptBy,
            $actor,
        );

        return $child;
    }

    /** R4.1: the facility the bag was collected for, from the donation's walk-in target; null for a bag kept here or for a request. */
    private function walkinDestination(BloodUnit $root): ?int
    {
        $bsfId = DonationAttempt::query()
            ->withoutGlobalScopes()
            ->where('collected_blood_id', $root->getKey())
            ->value('walkin_intended_bsf_id');

        return $bsfId === null ? null : (int) $bsfId;
    }

    /**
     * R5.2: on an unverified-facility request, slots the donation did not end
     * up matching are CANCELLED rather than left PENDING - the request is
     * exclusive to the one donation that created it, so a PENDING slot there
     * could never be refilled. A standard request keeps them PENDING, which is
     * what makes them open to any other donor.
     */
    private function settleRequestSlots(BloodUnit $root, BsfStaffAccount $actor, Carbon $occuredAt): void
    {
        if ($root->request_id === null) {
            return;
        }

        $request = BloodRequest::query()->whereKey($root->request_id)->first();

        if ($request?->from_unverified_bsf_id === null) {
            $this->requests->recompute($request, $actor);

            return;
        }

        $this->unverified->cancelOpenSlots(
            $request,
            $actor,
            'The donation that created this request did not yield this component.',
            $occuredAt,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{components: array<int, array<string, mixed>>, notes: ?string}
     */
    private function validate(array $data): array
    {
        // R4.2.2: a whole-blood unit may yield zero, one, or several
        // components, so an empty list is a valid - and final - outcome.
        $validator = Validator::make($data, [
            // At most one of each of the three processed components.
            'components' => ['present', 'array', 'max:'.count(BloodComponent::yieldableValues())],
            'components.*' => ['array:component,volume_ml,additive_solution,min_temp_c,max_temp_c'],
            'components.*.component' => ['required', 'distinct', 'in:'.implode(',', BloodComponent::yieldableValues())],
            'components.*.volume_ml' => ['required', 'integer', 'between:1,1000'],
            'components.*.min_temp_c' => ['required', 'integer'],
            'components.*.max_temp_c' => ['required', 'integer'],
            // Packed RBC is always kept in an additive solution or in none; no other component has one.
            'components.*.additive_solution' => [
                'required_if:components.*.component,PACKED_RBC',
                'nullable',
                'prohibited_unless:components.*.component,PACKED_RBC',
                'in:'.implode(',', array_column(AdditiveSolution::cases(), 'value')),
            ],
            'notes' => ['nullable', 'string', 'max:2000'],
            'occurred_at' => ['nullable', 'date'],
        ], [
            'components.max' => 'At most three components can be listed.',
            'components.*.component.distinct' => 'Each component can be listed only once.',
        ], [
            'components.*.component' => 'component',
            'components.*.volume_ml' => 'volume',
            'components.*.min_temp_c' => 'minimum temperature',
            'components.*.max_temp_c' => 'maximum temperature',
            'components.*.additive_solution' => 'additive solution',
        ]);

        $validator->after(function ($validator) use ($data): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            // Each component's storage range may narrow, never leave, that component's own, and the minimum
            // may not be above the maximum.
            foreach ($data['components'] ?? [] as $index => $component) {
                [$lowest, $highest] = BloodComponent::from($component['component'])->storageRangeC();

                foreach (['min_temp_c' => 'minimum', 'max_temp_c' => 'maximum'] as $field => $word) {
                    if ((int) $component[$field] < $lowest || (int) $component[$field] > $highest) {
                        $validator->errors()->add("components.{$index}.{$field}", "The {$word} temperature must be between {$lowest} and {$highest} °C.");
                    }
                }

                if ((int) $component['min_temp_c'] > (int) $component['max_temp_c']) {
                    $validator->errors()->add("components.{$index}.min_temp_c", 'The minimum temperature cannot exceed the maximum temperature.');
                }
            }
        });

        return $validator->validate();
    }

    private function assertVersion(BloodUnit $unit, ?int $baseVersion): void
    {
        if ($baseVersion !== null && (int) $baseVersion !== (int) $unit->version) {
            throw ValidationException::withMessages([
                'version' => 'This record was modified by another user. Please refresh and try again.',
            ]);
        }
    }
}
