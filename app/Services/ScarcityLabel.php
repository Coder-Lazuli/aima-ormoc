<?php

namespace App\Services;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * R5.4 — the computed scarcity label for one (type, rh, component)
 * combination, decided on read.
 *
 * A pure value object: no query, no clock, no request. Everything it needs
 * (the live count, the facility's threshold, its public-view choice) is passed
 * in, so the decision is testable without a database and cannot quietly depend
 * on ambient state.
 *
 * The rules, in the order they apply:
 *
 *  1. At or below the threshold -> the count is always revealed. This reveal is
 *     unconditional; `is_quantity_public_view` cannot suppress a stockout, which
 *     is the whole point of the threshold being non-negative.
 *  2. Strictly above the threshold -> the exact count is shown only when the
 *     facility opted into `is_quantity_public_view`; otherwise the label
 *     carries no figure at all.
 *  3. Nothing to show -> the label is null. R5.4 specifies a label above the
 *     threshold only when the count is public, so there is no "quietly normal"
 *     state in which a label appears with no scarcity behind it.
 */
final readonly class ScarcityLabel implements HasColor, HasLabel
{
    private function __construct(
        public ?int $quantity,
        public bool $revealQuantity,
        public bool $critical,
        public string $headline,
        public bool $alert = true,
    ) {}

    /**
     * @param  int  $available  live count of genuinely available units
     * @param  int  $threshold  the facility's configured threshold for this combination
     * @param  bool  $isQuantityPublicView  whether the facility keeps the exact count visible above its threshold
     * @param  bool  $facilityFacing  true for BSF/peer wording ("Unit needed"); false for the public/donor tier, whose only alert is the critical one: stock above the threshold is the plain count (B188)
     * @param  bool  $alertsEnabled  false when the facility has public alerts off for this component
     */
    public static function decide(
        int $available,
        int $threshold,
        bool $isQuantityPublicView,
        bool $facilityFacing = false,
        bool $alertsEnabled = true,
    ): ?self {
        if (! $alertsEnabled) {
            // B188: a count of none is not shown. Alerts are off so a facility is not announced as short of what it does not
            // carry, and "0 units available" would announce exactly that.
            return $isQuantityPublicView && $available > 0
                ? new self(quantity: $available, revealQuantity: true, critical: false, headline: 'In stock', alert: false)
                : null;
        }

        $critical = $available <= $threshold;

        // R5.4-EX2: above the threshold a label exists only while the facility
        // has chosen to show the figure above it; R5.4-EX1 is the half that
        // cannot be opted out of. Both cases carry a count; the difference is
        // whether the count is a scarcity signal or just a number.
        if (! $critical && ! $isQuantityPublicView) {
            return null;
        }

        // B188: for the public and donors, stock above the threshold is not a need, so it is the plain count in the same
        // grey as stock with alerts off; the critical line is the only alert.
        if (! $critical && ! $facilityFacing) {
            return new self(quantity: $available, revealQuantity: true, critical: false, headline: 'In stock', alert: false);
        }

        $revealQuantity = $critical || $isQuantityPublicView;

        return new self(
            quantity: $revealQuantity ? $available : null,
            revealQuantity: $revealQuantity,
            critical: $critical,
            headline: $critical
                ? self::criticalHeadline($available)
                : ($facilityFacing ? 'Unit needed' : 'Donation needed'),
        );
    }

    /**
     * R5.4-EX1's exact wording, for the case where the threshold is crossed.
     * The reveal here is unconditional, so the figure is always present.
     */
    private static function criticalHeadline(int $available): string
    {
        return sprintf('Critical low supply — %s left', self::units($available));
    }

    /** "1 unit", "0 units", "7 units". */
    private static function units(int $count): string
    {
        return $count === 1 ? '1 unit' : $count.' units';
    }

    /**
     * The label as a viewer sees it, or null when there is nothing to show.
     */
    public function text(): ?string
    {
        if ($this->critical) {
            return $this->headline;
        }

        if (! $this->alert) {
            return self::units((int) $this->quantity).' available';
        }

        return $this->revealQuantity
            ? sprintf('%s — %s available', $this->headline, self::units((int) $this->quantity))
            : $this->headline;
    }

    public function getLabel(): ?string
    {
        return $this->text();
    }

    public function getColor(): string
    {
        if (! $this->alert) {
            return 'gray';
        }

        if (! $this->critical) {
            return 'info';
        }

        // Zero available is a stockout, which is a harder signal than merely
        // being under the threshold.
        return $this->quantity === 0 ? 'danger' : 'warning';
    }
}
