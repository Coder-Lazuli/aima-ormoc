<?php

namespace App\Filament\Facility\Resources\BloodUnits;

use App\Enums\DerivationType;
use App\Models\BloodUnit;
use App\Models\BloodUnitCustodySnapshot;
use Filament\Infolists\Components\TextEntry;

/**
 * R4.2.3: the one mark a page gives a unit that is an aliquot, a smaller unit split from another. Only an aliquot has it;
 * it says nothing of the unit it was split from, so the pages that may not show lineage (the incoming page, R7.4) can show it.
 */
final class AliquotBadge
{
    public static function make(): TextEntry
    {
        return TextEntry::make('aliquot')
            ->hiddenLabel()
            ->badge()
            ->state(DerivationType::Aliquot->getLabel())
            ->color(DerivationType::Aliquot->getColor())
            ->icon(DerivationType::Aliquot->getIcon())
            ->visible(fn (BloodUnit|BloodUnitCustodySnapshot $record): bool => $record->derivation_type === DerivationType::Aliquot);
    }
}
