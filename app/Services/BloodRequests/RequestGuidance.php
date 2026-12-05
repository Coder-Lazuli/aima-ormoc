<?php

namespace App\Services\BloodRequests;

use App\Models\User;
use App\Services\Donors\DonorSelfServiceRead;

/**
 * R7.4: what a donor's own situation means for a request they are looking at. Request-specific guidance respects the
 * donor's current visit and eligibility: a visit underway comes first, then a donor who cannot donate yet, otherwise
 * none. The one place these sentences live, for the donor panel's request page and the donor API.
 */
class RequestGuidance
{
    public function __construct(private readonly DonorSelfServiceRead $read) {}

    /**
     * @return array{state: 'visit'|'profile'|'none', message: ?string, site_name: ?string}
     */
    public function for(User $user): array
    {
        $currentVisit = $this->read->currentVisit($user);

        if ($currentVisit !== null) {
            $siteName = $currentVisit['site_name'] ?? null;

            return [
                'state' => 'visit',
                'message' => $this->visitMessage($siteName),
                'site_name' => $siteName,
            ];
        }

        $profile = $this->read->profile($user);

        if (in_array($profile['eligibility_status'], ['deferred', 'age_limit', 'waiting'], true)) {
            return ['state' => 'profile', 'message' => $this->profileMessage($profile), 'site_name' => null];
        }

        return ['state' => 'none', 'message' => null, 'site_name' => null];
    }

    public function visitMessage(?string $siteName): string
    {
        return 'You have a donation visit underway'.(! empty($siteName) ? ' at '.$siteName : '').'. Check your visit updates first.';
    }

    /**
     * @param  array{eligibility_status: string, eligibility: string, eligible_on: ?string}  $profile
     */
    public function profileMessage(array $profile): string
    {
        return match ($profile['eligibility_status']) {
            'deferred' => "{$profile['eligibility']}. Your donor record shows a deferral. Ask blood bank staff about it.",
            'age_limit' => $profile['eligibility'].'. You can no longer donate, but you can share this request.',
            default => "{$profile['eligibility']}. Return for screening from {$profile['eligible_on']}. Staff must assess your eligibility.",
        };
    }
}
