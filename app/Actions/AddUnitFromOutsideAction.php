<?php

namespace App\Actions;

use App\Enums\AdditiveSolution;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Models\BloodServiceFacility;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Services\BloodUnits\BloodUnitCustody;
use App\Services\BloodUnits\ExternalUnitMatcher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.9 - adding a unit that was never collected or processed inside this
 * system.
 *
 * An outside-sourced unit (an unverified facility, a partner facility
 * predating our own tracking of it, any other source) enters inventory
 * directly, with no donation_attempts row behind it. It is therefore already
 * screened the moment it exists - the non-reactive attestation is a
 * precondition of the add succeeding at all, not a later screening step - and
 * it is already in its final state, so there is no COLLECTED/QUARANTINED stage
 * and no decision to defer.
 *
 * Because no donation was ever recorded, the unit is definitionally its own
 * root (R4.2.4): root_id points at its own serial_number and parent_id and
 * derivation_type stay NULL. That holds whatever component it turns out to be
 * - the field's usual "the original whole blood unit" framing assumes an
 * in-system lineage that simply does not exist here.
 */
class AddUnitFromOutsideAction
{
    /**
     * R4.2.9: the fixed, non-editable statement staff must confirm. There is no
     * path to adding a unit with reactive, partial, or unconfirmed results, so
     * the marker fields are always false on creation - never left NULL.
     */
    public const ATTESTATION = 'I attest that this unit\'s donation tested non-reactive to: HIV 1&2 Ag/Ab, HBsAg, HCV Ag/Ab, MALARIA Ag and Ab, and SYPHILIS Ab.';

    public function __construct(
        private readonly BloodUnitCustody $custody,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, BsfStaffAccount $actor): BloodUnit
    {
        // R4.2.9: any STAFF-role account at any verified facility may add a
        // unit - no ADMINISTRATOR gate, since this is regular inventory intake
        // rather than a consequential policy decision.
        $this->custody->assertMayAdd($actor);

        $validated = $this->validate($data);
        $actor->loadMissing('bsfVerified');

        $source = BloodServiceFacility::query()->findOrFail($validated['source_bsf_id']);
        $serialNumber = (string) Str::uuid();

        // R4.2.9: `final_screened_by` is the confirming staff member's own name
        // - the same convention used everywhere else this field is written
        // (R4.2.4). The distinction between an attestation and an in-house test
        // lives in the `ADDED` action itself, not in a separate field, so the
        // value is derived from the actor rather than typed in by hand.
        $actor->loadMissing('user');
        $screenedBy = $actor->user?->getFilamentName();

        // R4.2.9: an already-expired unit lands at TO_DISCARD instead of
        // STORED - the same pure date comparison R4.2.7 applies when a
        // TRANSFERRED_OUT_OF_SYS unit re-enters tracking.
        $expired = now()->greaterThan($validated['expiration']);
        $status = $expired ? BloodUnitStatus::ToDiscard : BloodUnitStatus::Stored;

        try {
            return DB::transaction(fn (): BloodUnit => $this->createUnit(
                $validated,
                $actor,
                $serialNumber,
                $source,
                $status,
                $expired,
                $screenedBy,
            ));
        } catch (QueryException $exception) {
            // R4.2.9: a collision between two different outside numbering
            // schemes is an accepted risk rather than something engineered
            // around, but it must still reach staff as a form error rather than
            // a 500.
            if ($this->isUniqueViolation($exception)) {
                throw ValidationException::withMessages(
                    str_contains($exception->getMessage(), 'external_serial_number')
                        ? ['external_serial_number' => 'Another blood unit already carries this serial number.']
                        : ['external_product_code' => 'Another blood unit already carries this DIN and product code.'],
                );
            }

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function createUnit(
        array $validated,
        BsfStaffAccount $actor,
        string $serialNumber,
        BloodServiceFacility $source,
        BloodUnitStatus $status,
        bool $expired,
        ?string $screenedBy,
    ): BloodUnit {
        $unit = BloodUnit::create([
            'serial_number' => $serialNumber,
            'external_serial_number' => $validated['external_serial_number'] ?? null,
            'external_din' => $validated['external_din'] ?? null,
            'external_product_code' => $validated['external_product_code'] ?? null,
            'type' => $validated['type'],
            'rh_factor' => $validated['rh_factor'],
            'component' => $validated['component'],
            'anticoagulant' => $validated['anticoagulant'],
            'additive_solution' => $validated['additive_solution'] ?? null,
            'malaria' => false,
            'syphilis_tpha' => false,
            'hbsag' => false,
            'hiv_ag_ab' => false,
            'anti_hcv' => false,
            'final_screened_by' => $screenedBy,
            'final_screened_at' => now(),
            'collection' => $validated['collection'],
            'expiration' => $validated['expiration'],
            'max_approx_volume_ml' => $validated['max_approx_volume_ml'],
            'current_approx_volume_ml' => $validated['current_approx_volume_ml'],
            'min_temp_c' => $validated['min_temp_c'],
            'max_temp_c' => $validated['max_temp_c'],
            'donor_id' => null,
            'status' => $status,
            'root_id' => $serialNumber,
            'parent_id' => null,
            'derivation_type' => null,
            'source_bsf_id' => $source->getKey(),
            'kept_by_verified_bsf' => $actor->bsf_verified_id,
            'request_id' => null,
            'request_unit_id' => null,
            'added_by' => $actor->getKey(),
            'added_at' => now(),
            'updated_by' => $actor->getKey(),
            'updated_at' => now(),
            'version' => 1,
        ]);

        $this->recordAddedTimeline($unit, $validated, $actor, $source, $expired);

        return $unit;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function recordAddedTimeline(
        BloodUnit $unit,
        array $validated,
        BsfStaffAccount $actor,
        BloodServiceFacility $source,
        bool $expired,
    ): void {
        $description = sprintf(
            'Added as an external unit by %s. Source facility: %s. Non-reactive screening attested.',
            $actor->bsfVerified?->display_name ?? 'the adding facility',
            $source->full_name,
        );

        if ($expired) {
            $description .= ' Already past expiration; held for discard.';
        }

        $unit->timeline()->create([
            'action' => BloodUnitAction::Added,
            'recorded_by' => $actor->getKey(),
            'bsf_verified_id_at_time' => $unit->kept_by_verified_bsf,
            'description' => $description,
            'notes' => filled($validated['notes'] ?? null) ? trim($validated['notes']) : null,
            'occured_at' => $validated['collection'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function validate(array $data): array
    {
        $validator = Validator::make($data, [
            'type' => ['required', 'in:A,B,AB,O'],
            'rh_factor' => ['required', 'in:POSITIVE,NEGATIVE'],
            'component' => ['required', 'in:WHOLE_BLOOD,PACKED_RBC,PLATELETS,FRESH_FROZEN_PLASMA'],
            'anticoagulant' => ['required', 'in:CPDA_1,CPD,ACD'],
            // Packed RBC is always kept in an additive solution or in none; no other component has one.
            'additive_solution' => [
                'required_if:component,PACKED_RBC',
                'nullable',
                'prohibited_unless:component,PACKED_RBC',
                'in:'.implode(',', array_column(AdditiveSolution::cases(), 'value')),
            ],
            'source_bsf_id' => ['required', 'integer', 'exists:blood_service_facilities,id'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'collection' => ['required', 'date', 'before_or_equal:now'],
            'expiration' => ['required', 'date', 'after:collection'],
            'max_approx_volume_ml' => ['required', 'integer', 'between:1,1000'],
            'current_approx_volume_ml' => ['required', 'integer', 'between:0,1000'],
            // Only a sanity bound against a typing slip; the component's storage range is a guide (below).
            'min_temp_c' => ['required', 'integer', 'between:-80,40'],
            'max_temp_c' => ['required', 'integer', 'between:-80,40'],
            // Never required: a unit added without a pre-existing external
            // number simply has nothing extra to scan until its own label is
            // printed (R8.2). But the two travel together: a DIN alone cannot
            // tell sibling components apart, so one without the other is refused.
            // One kind of number or the other, never both.
            'external_serial_number' => ['nullable', 'string', 'max:64', 'prohibits:external_din'],
            'external_din' => ['nullable', 'string', 'max:64', 'required_with:external_product_code'],
            'external_product_code' => ['nullable', 'string', 'max:32', 'required_with:external_din'],
            // R4.2.9: the add is refused outright without this.
            'non_reactive_confirmed' => ['required', 'accepted'],
        ], [
            'non_reactive_confirmed.required' => 'The non-reactive screening attestation must be confirmed before a unit can be added.',
            'non_reactive_confirmed.accepted' => 'The non-reactive screening attestation must be confirmed before a unit can be added.',
        ]);

        $validator->after(function ($validator) use ($data): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            if ((int) $data['current_approx_volume_ml'] > (int) $data['max_approx_volume_ml']) {
                $validator->errors()->add(
                    'current_approx_volume_ml',
                    'The current volume cannot exceed the maximum volume.',
                );
            }

            // R8.1: the scan reads a number as a serial number or as a DIN, so one number may not be both on two units. The
            // same value on two units of one kind is the unique indexes' to refuse.
            $matcher = app(ExternalUnitMatcher::class);

            if (filled($data['external_serial_number'] ?? null) && $matcher->isKnownDin((string) $data['external_serial_number'])) {
                $validator->errors()->add('external_serial_number', 'This number is already a DIN on another unit, so a scan could not tell them apart.');
            }

            if (filled($data['external_din'] ?? null) && $matcher->isKnownSerial((string) $data['external_din'])) {
                $validator->errors()->add('external_din', 'This number is already a serial number on another unit, so a scan could not tell them apart.');
            }

            // The component's storage range is a guide here, not a rule: an outside unit may have been
            // kept differently, so a temperature beyond it is allowed (the form warns about it).
            if ((int) $data['min_temp_c'] > (int) $data['max_temp_c']) {
                $validator->errors()->add('min_temp_c', 'The minimum temperature cannot exceed the maximum temperature.');
            }
        });

        return $validator->validate();
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        // 23000/1062 is MySQL's integrity-constraint violation; SQLSTATE 23000
        // is the portable equivalent.
        return in_array((string) $exception->getCode(), ['23000', '1062'], true);
    }
}
