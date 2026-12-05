<?php

namespace App\Support;

use App\Models\BarangayRegistered;

/**
 * A barangay as an address written out: barangay, city or municipality, province.
 * Used wherever an address is shown or recorded by name and not by id.
 */
final class AddressLabel
{
    public static function forBarangay(?int $barangayId): string
    {
        $barangay = $barangayId === null ? null : BarangayRegistered::query()->with('cityMunicipality.province')->find($barangayId);

        return $barangay === null
            ? ''
            : collect([$barangay->name, $barangay->cityMunicipality?->name, $barangay->cityMunicipality?->province?->name])->filter()->implode(', ');
    }
}
