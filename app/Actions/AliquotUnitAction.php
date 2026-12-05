<?php

namespace App\Actions;

use App\Enums\BloodUnitAction;
use App\Enums\DerivationType;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Services\BloodUnits\BloodUnitCustody;
use App\Services\BloodUnits\BloodUnitExpiry;
use App\Services\BloodUnits\BloodUnitLifecycleService;
use App\Support\BloodUnitEventTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.3 - aliquoting.
 *
 * The counterpart to R4.2.2, and deliberately different from it in the one
 * field that matters clinically: an aliquot inherits the parent's expiration
 * unchanged, because closed-system aliquoting does not compromise sterility or
 * shelf life, whereas a processed component has a shelf life of its own.
 */
class AliquotUnitAction
{
    public function __construct(
        private readonly BloodUnitLifecycleService $lifecycle,
        private readonly BloodUnitCustody $custody,
        private readonly BloodUnitExpiry $expiry,
    ) {}

    /**
     * @param  array{volume_ml?: int, notes?: ?string, occurred_at?: ?string}  $data
     * @return BloodUnit the aliquot
     */
    public function handle(
        BloodUnit $unit,
        array $data,
        BsfStaffAccount $actor,
        ?int $baseVersion = null,
    ): BloodUnit {
        $this->expiry->assertUsable($unit);

        return DB::transaction(function () use ($unit, $data, $actor, $baseVersion): BloodUnit {
            $unit = BloodUnit::query()
                ->whereKey($unit->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertVersion($unit, $baseVersion);
            $this->custody->assertHeldBy($unit, $actor);

            // R4.2.3/R4.2.4: no derivation from a unit awaiting discard, and an
            // aliquot is never split again - only whole-blood-to-component and
            // component-to-aliquot.
            $this->lifecycle->assertDerivable($unit);

            // R4.2.3: a reservation is a promise of the unit at its volume, so a reserved unit is cleared or released
            // from its request before it is split.
            if (($blocked = $unit->reservationBlockReason('splitting')) !== null) {
                throw ValidationException::withMessages(['status' => $blocked]);
            }

            $validated = $this->validate($data, $unit);
            $occuredAt = BloodUnitEventTime::resolve($unit, isset($validated['occurred_at']) ? Carbon::parse($validated['occurred_at']) : null, now());

            // The child first: its status is derived from the parent's current
            // one, and only then is the parent's own ALIQUOTED event recorded.
            $aliquot = $this->lifecycle->createDerived(
                parent: $unit,
                startingAction: BloodUnitAction::AliquotedFromParent,
                derivationType: DerivationType::Aliquot,
                attributes: [
                    // One volume: the aliquot is filled to what it was split to, so it is both its maximum and its
                    // current volume.
                    'max_approx_volume_ml' => $validated['volume_ml'],
                    'current_approx_volume_ml' => $validated['volume_ml'],
                    // R4.2.3: expiration is inherited unchanged. createDerived
                    // deliberately leaves it to the caller because R4.2.2's
                    // components must not inherit it - this is where the two
                    // requirements part ways.
                    'expiration' => $unit->expiration,
                    // R4.2.3: the child inherits the parent's fields. The parent is stored, so
                    // it has passed its donation's one screening result, which the aliquot carries.
                    'final_screened_by' => $unit->final_screened_by,
                    'final_screened_at' => $unit->final_screened_at,
                    'malaria' => $unit->malaria,
                    'syphilis_tpha' => $unit->syphilis_tpha,
                    'hbsag' => $unit->hbsag,
                    'hiv_ag_ab' => $unit->hiv_ag_ab,
                    'anti_hcv' => $unit->anti_hcv,
                ],
                actor: $actor,
                description: sprintf(
                    'Aliquot of blood unit %s.',
                    $unit->getKey(),
                ),
                occuredAt: $occuredAt,
            );

            // R4.2.3: the parent is non-terminal and its status is unaffected -
            // only the event is recorded.
            $this->lifecycle->record(
                $unit,
                BloodUnitAction::Aliquoted,
                $actor,
                // The volume drawn off leaves the parent.
                attributes: ['current_approx_volume_ml' => $unit->current_approx_volume_ml - $validated['volume_ml']],
                description: sprintf('Aliquoted into blood unit %s.', $aliquot->getKey()),
                notes: $validated['notes'] ?? null,
                occuredAt: $occuredAt,
            );

            return $aliquot;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{volume_ml: int, notes: ?string, occurred_at?: ?string}
     */
    private function validate(array $data, BloodUnit $unit): array
    {
        $validator = Validator::make($data, [
            'volume_ml' => ['required', 'integer', 'between:1,1000'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'occurred_at' => ['nullable', 'date'],
        ]);

        $validator->after(function ($validator) use ($data, $unit): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            // R4.2.3: an aliquot splits a unit into a SMALLER-volume child. Without this a "split" could
            // report more volume than it started with, which is a subdivision, not a split. The volume is
            // also the aliquot's maximum, which can then never exceed the unit's own.
            if ((int) $data['volume_ml'] >= $unit->current_approx_volume_ml) {
                $validator->errors()->add(
                    'volume_ml',
                    'An aliquot must hold less volume than the unit it is split from ('.$unit->current_approx_volume_ml.' mL now).',
                );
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
