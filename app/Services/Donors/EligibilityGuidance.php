<?php

namespace App\Services\Donors;

use App\Models\User;
use App\Services\BloodDrives\DonorDriveRead;
use App\Services\BloodRequests\DonorRequestRead;
use App\Support\Help\DonorHelpContent;

/**
 * What the donor's Eligibility page says around their state (R4.3, R6.3): the visit-underway callout, the "You can help"
 * callout, whether to offer the donation locations, and the "About eligibility" help. The one place these sentences and
 * rules live, for the donor panel's page and the donor API. Staff screening, not any of this, decides whether a
 * donation goes ahead.
 *
 * @phpstan-type Visit array{title: string, site_name: string, message: string}
 * @phpstan-type Suggestions array{title: string, requests: int, drives: int, message: string}
 * @phpstan-type Guidance array{visit: Visit|null, suggestions: Suggestions|null, show_donation_locations: bool, help: list<array{title: string, text: string}>}
 */
class EligibilityGuidance
{
    public const VISIT_TITLE = 'You have a donation visit underway';

    public const SUGGESTIONS_TITLE = 'You can help';

    public function __construct(
        private readonly DonorSelfServiceRead $read,
        private readonly DonorRequestRead $requests,
        private readonly DonorDriveRead $drives,
        private readonly DonorHelpContent $help,
    ) {}

    /** @return Guidance */
    public function for(User $user): array
    {
        $status = $this->read->profile($user)['eligibility_status'];
        $visit = $this->read->currentVisit($user);
        $siteName = $visit === null ? null : (string) $visit['site_name'];

        return [
            'visit' => $siteName === null ? null : [
                'title' => self::VISIT_TITLE,
                'site_name' => $siteName,
                'message' => self::visitMessage($siteName),
            ],
            // Only a donor who can give now, with no visit to finish, is pointed at what needs donors.
            'suggestions' => $status === 'eligible' && $visit === null ? $this->suggestions($user) : null,
            // A donor past the oldest age to donate has nowhere to go to donate (R4.1).
            'show_donation_locations' => ! in_array($status, ['eligible', 'age_limit'], true) && $visit === null,
            'help' => $this->help->eligibilityHelp(),
        ];
    }

    public static function visitMessage(string $siteName): string
    {
        return 'Continue your visit at '.$siteName.'. Staff will guide you through the next step.';
    }

    public static function suggestionsMessage(int $requestCount, int $driveCount): string
    {
        return implode(' ', array_filter([
            $requestCount > 0 ? $requestCount.($requestCount === 1 ? ' matching blood request needs donors.' : ' matching blood requests need donors.') : null,
            $driveCount > 0 ? $driveCount.($driveCount === 1 ? ' blood drive is upcoming or ongoing.' : ' blood drives are upcoming or ongoing.') : null,
        ]));
    }

    /** @return Suggestions|null */
    private function suggestions(User $user): ?array
    {
        $requestCount = $this->requests->suggestionCountFor($user);
        $driveCount = $this->drives->forDonor($user, 1, page: 1)->total();

        if ($requestCount === 0 && $driveCount === 0) {
            return null;
        }

        return [
            'title' => self::SUGGESTIONS_TITLE,
            'requests' => $requestCount,
            'drives' => $driveCount,
            'message' => self::suggestionsMessage($requestCount, $driveCount),
        ];
    }
}
