<?php

namespace App\Services\Search\Providers;

use App\Enums\BloodComponent;
use App\Enums\BloodUnitStatus;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\TransferredUnits\TransferredUnitResource;
use App\Models\BloodUnit;
use App\Models\BloodUnitCustodySnapshot;
use App\Models\BsfStaffAccount;
use App\Services\Search\SearchGroup;
use App\Services\Search\SearchProvider;
use App\Services\Search\SearchResult;
use App\Services\Search\SearchTerm;
use App\Support\ShortCode;
use Illuminate\Database\Eloquent\Builder;

/**
 * R8.3, R7.4 (drafted, B168): blood units, by serial number (from the start of it), by the serial number or DIN a unit arrived with. Only
 * what the facility may see is searched, as the scan does: the units it holds now, and the copy it kept of a unit it handed on. A unit
 * held elsewhere, or only incoming, is never found, and no hint is given that it exists. A blood type (A+, O-) finds the units of it, the
 * stored ones first.
 */
class UnitSearch implements SearchProvider
{
    public function label(): string
    {
        return 'Blood units';
    }

    public function search(BsfStaffAccount $staff, SearchTerm $term, int $limit): ?SearchGroup
    {
        if (! BloodUnitResource::canViewAny()) {
            return null;
        }

        $facility = (int) $staff->bsf_verified_id;

        $bloodType = $term->bloodType();

        $heldQuery = BloodUnit::query()->visibleTo($facility);

        if ($bloodType !== null) {
            // The units in the freezer first, the ones that expire soonest first among them.
            $heldQuery->where('type', $bloodType['type'])->where('rh_factor', $bloodType['rh'])
                ->orderByRaw('status = ? desc', [BloodUnitStatus::Stored->value])->orderBy('expiration');
        } else {
            $heldQuery->where(fn (Builder $match): Builder => $match
                ->where('serial_number', 'like', $term->startsWith())
                ->orWhere('external_serial_number', 'like', $term->contains($term->raw))
                ->orWhere('external_din', 'like', $term->startsWith()));
        }

        $held = $heldQuery
            ->orderBy('serial_number')
            ->limit($limit + 1)
            ->get()
            // The unit's own page opens only for staff who may open it, as it does from the scan.
            ->filter(fn (BloodUnit $unit): bool => $staff->user?->can('view', $unit) ?? false)
            ->map(fn (BloodUnit $unit): SearchResult => new SearchResult(
                'Unit '.ShortCode::of((string) $unit->getKey()),
                $this->line($unit->type, $unit->rh_factor, (string) $unit->component, (string) $unit->status->getLabel()),
                BloodUnitResource::getUrl('view', ['record' => $unit]),
            ));

        $handedQuery = BloodUnitCustodySnapshot::query()
            ->latestPerUnit()
            ->where('bsf_verified_id', $facility);

        if ($bloodType !== null) {
            $handedQuery->where('type', $bloodType['type'])->where('rh_factor', $bloodType['rh']);
        } else {
            $handedQuery->where(fn (Builder $match): Builder => $match
                ->where('blood_id', 'like', $term->startsWith())
                ->orWhere('external_serial_number', 'like', $term->contains($term->raw))
                ->orWhere('external_din', 'like', $term->startsWith()));
        }

        $handed = $handedQuery
            ->orderBy('blood_id')
            ->limit($limit + 1)
            ->get()
            ->map(fn (BloodUnitCustodySnapshot $snapshot): SearchResult => new SearchResult(
                'Unit '.ShortCode::of((string) $snapshot->blood_id),
                $this->line($snapshot->type, $snapshot->rh_factor, (string) $snapshot->component, 'Handed on'),
                TransferredUnitResource::getUrl('view', ['record' => $snapshot]),
            ));

        $all = $held->concat($handed)->values();

        if ($all->isEmpty()) {
            return null;
        }

        return new SearchGroup(
            'units',
            $this->label(),
            $all->take($limit)->all(),
            $all->count() > $limit && $bloodType === null ? BloodUnitResource::getUrl('index', ['search' => $term->raw]) : null,
        );
    }

    /** Blood type, component and what became of it: "O+ · Whole blood · Stored". */
    private function line(string $type, string $rh, string $component, string $standing): string
    {
        return implode(' · ', [$type.($rh === 'POSITIVE' ? '+' : '-'), BloodComponent::tryFrom($component)?->getLabel() ?? $component, $standing]);
    }
}
