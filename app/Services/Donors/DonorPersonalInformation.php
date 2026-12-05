<?php

namespace App\Services\Donors;

use App\Models\User;

/**
 * The details recorded about a donor, as the Account page shows them (R4.3): read-only, because a correction is made
 * by blood-bank staff or the DPO (R1.18), not by the donor. The one place the donor panel and the donor API read them,
 * so what a donor sees of themselves cannot differ between the two.
 *
 * The address is the barangay, city and province on the profile, never a street address or the live-tracking location.
 */
class DonorPersonalInformation
{
    /**
     * @return array{full_name: string, birthdate: ?string, sex: ?string, address: ?string}
     */
    public function for(User $user): array
    {
        $profile = $user->profile;

        return [
            'full_name' => $user->name,
            'birthdate' => $profile?->birthdate === null ? null : (string) $profile->birthdate,
            'sex' => $profile?->sex,
            'address' => $this->address($user),
        ];
    }

    private function address(User $user): ?string
    {
        $barangay = $user->profile?->barangay;

        if ($barangay === null) {
            return null;
        }

        $parts = array_filter([
            $barangay->name,
            $barangay->cityMunicipality?->name,
            $barangay->cityMunicipality?->province?->name,
        ]);

        return $parts === [] ? null : implode(', ', $parts);
    }
}
