<?php

namespace App\Support;

use App\Enums\DeferralSeverity;
use App\Models\Donor;
use Carbon\CarbonImmutable;

/**
 * R4.4: a donor's availability as blood bank staff read it, in one place so the directory and the
 * donor's page cannot say different things about the same person.
 *
 * In this order of precedence: a deferral in force, an attempt in progress, being past the oldest age to
 * donate (R4.1), a donation inside the 90-day interval ("Recently donated", with the day they may give again), and otherwise
 * "Available". A lapsed temporary deferral counts as nothing, and is only mentioned.
 *
 * B75: the reading depends on who asks. The blood bank that recorded a deferral sees its severity
 * and end date, and the bank holding an attempt sees "Currently donating". Any other bank sees only
 * "Deferred" (with "Until <date>" for a temporary one) and "Not available", never the severity, the
 * facility or the time. A deferral whose recording bank is not known reads as another bank's.
 */
final class DonorAvailability
{
    public const DEFERRED = 'Deferred';

    public const CURRENTLY_DONATING = 'Currently donating';

    public const NOT_AVAILABLE = 'Not available';

    public const RECENTLY_DONATED = 'Recently donated';

    public const OVER_AGE = 'Over the age limit';

    public const AVAILABLE = 'Available';

    private function __construct(
        public readonly DeferralSeverity|string $state,
        public readonly ?string $note,
    ) {}

    /**
     * @param  int|null  $viewerBankId  The blood bank whose staff are looking
     * @param  bool  $donating  Whether the donor has an attempt in progress, at any facility
     * @param  bool  $donatingHere  Whether that attempt is at the viewer's own bank
     * @param  mixed  $lastDonatedAt  When the donor's last completed donation ended, at any facility, or null
     */
    public static function of(Donor $donor, ?int $viewerBankId, bool $donating, bool $donatingHere, mixed $lastDonatedAt): self
    {
        $eligibleOn = self::eligibleOn($lastDonatedAt);
        $recordedHere = $viewerBankId !== null && $donor->deferralBankId() === $viewerBankId;

        if ($donor->isDeferred()) {
            $until = $donor->deferred_until !== null ? 'Until '.$donor->deferred_until->toFormattedDateString() : null;

            return new self($recordedHere ? $donor->deferral_status : self::DEFERRED, $until);
        }

        if ($donating) {
            return new self($donatingHere ? self::CURRENTLY_DONATING : self::NOT_AVAILABLE, null);
        }

        if (filled($donor->profile?->birthdate) && DonorAge::tooOldOn($donor->profile->birthdate, now())) {
            return new self(self::OVER_AGE, 'Donors are accepted up to '.DonorAge::MAXIMUM);
        }

        if ($eligibleOn !== null) {
            return new self(self::RECENTLY_DONATED, 'Eligible on '.$eligibleOn->toFormattedDateString());
        }

        return new self(
            self::AVAILABLE,
            $recordedHere && $donor->deferred_until !== null ? 'Deferral lapsed '.$donor->deferred_until->toFormattedDateString() : null,
        );
    }

    public static function colorFor(mixed $state): string
    {
        return match (true) {
            $state instanceof DeferralSeverity => $state->getColor(),
            $state === self::DEFERRED => 'danger',
            $state === self::CURRENTLY_DONATING => 'info',
            $state === self::NOT_AVAILABLE, $state === self::RECENTLY_DONATED, $state === self::OVER_AGE => 'gray',
            default => 'success',
        };
    }

    /** The day a donor who donated recently may give again, or null once the interval has passed. By date, as everywhere (R6.3). */
    private static function eligibleOn(mixed $lastDonatedAt): ?CarbonImmutable
    {
        if (blank($lastDonatedAt)) {
            return null;
        }

        $day = CarbonImmutable::parse($lastDonatedAt)->startOfDay()->addDays(Donor::DONATION_INTERVAL_DAYS);

        return $day->toDateString() > now()->toDateString() ? $day : null;
    }
}
