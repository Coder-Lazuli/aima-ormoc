<?php

namespace App\Services\BloodUnits;

use App\Enums\AdditiveSolution;
use App\Enums\BloodComponent;
use App\Enums\BloodUnitStatus;
use App\Models\BloodUnit;
use App\Support\MarkedQrCode;

/**
 * R8.2: what goes on a blood unit's label, and when the full label may be printed.
 *
 * Stateless: the label is drawn from the unit's values at the moment it is asked for. Nothing is recorded that
 * it was printed, which version, or when.
 */
class UnitLabel
{
    /** The five screening markers, each of which must be explicitly recorded non-reactive for a full label. */
    private const MARKERS = ['malaria', 'syphilis_tpha', 'hbsag', 'hiv_ag_ab', 'anti_hcv'];

    /**
     * Why the full label cannot be printed for this unit, or null when it can. Read from the marker fields
     * themselves, not inferred from the status, since a failed screening does not always leave the result unset.
     */
    public function fullLabelBlocker(BloodUnit $unit): ?string
    {
        if (in_array($unit->status, [BloodUnitStatus::ToDiscard, BloodUnitStatus::Discarded, BloodUnitStatus::ProcessedToComponent], true)) {
            return 'A full label is not printed for a unit held for discard, discarded, or made into components.';
        }

        if ($unit->final_screened_at === null) {
            return 'The donation screening result has not been recorded for this unit.';
        }

        foreach (self::MARKERS as $marker) {
            if ($unit->{$marker} !== false) {
                return 'Every screening marker must be recorded as non-reactive.';
            }
        }

        return null;
    }

    /**
     * The facility that collected the unit, which is also the one that holds it for a unit it collected itself;
     * for a unit that arrived from outside or from another facility it stays the facility it came from.
     */
    public function facilityName(BloodUnit $unit): string
    {
        return (string) ($unit->sourceBsf?->full_name ?? '');
    }

    /**
     * The values the label prints.
     *
     * @return array<string, string|null>
     */
    public function fields(BloodUnit $unit): array
    {
        $isPackedRbc = (string) $unit->component === BloodComponent::PackedRbc->value;

        return [
            'facility' => $this->facilityName($unit),
            'serial' => (string) $unit->serial_number,
            'blood_type' => $unit->type.($unit->rh_factor === 'POSITIVE' ? '+' : '-'),
            'component' => BloodComponent::tryFrom((string) $unit->component)?->getLabel() ?? (string) $unit->component,
            'anticoagulant' => str_replace('_', '-', (string) $unit->anticoagulant),
            'additive' => $isPackedRbc && $unit->additive_solution !== null
                ? AdditiveSolution::from($unit->additive_solution)->getLabel()
                : null,
            'collected' => $unit->collection->format('M j, Y g:i A'),
            'expires' => $unit->expiration->format('M j, Y g:i A'),
            'volume' => (string) $unit->max_approx_volume_ml,
            'min_temp' => (string) $unit->min_temp_c,
            'max_temp' => (string) $unit->max_temp_c,
        ];
    }

    /**
     * The serial number as a QR code with the system's mark in the middle (MarkedQrCode), the number the Scan unit
     * code window looks a unit up by. The bare <svg> element with its quiet border included, filling a square box:
     * the label sizes the box.
     */
    public function qrCode(BloodUnit $unit): string
    {
        return str_replace('<svg ', '<svg style="display:block;width:100%;height:100%" ', MarkedQrCode::svg((string) $unit->serial_number));
    }
}
