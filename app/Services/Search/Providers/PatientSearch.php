<?php

namespace App\Services\Search\Providers;

use App\Filament\Facility\Resources\Patients\PatientResource;
use App\Models\BsfStaffAccount;
use App\Models\Patient;
use App\Services\Search\SearchGroup;
use App\Services\Search\SearchProvider;
use App\Services\Search\SearchResult;
use App\Services\Search\SearchTerm;

/**
 * R8.3, R5.6, R7.4 (drafted, B168): the facility's patients, by name, for its administrators only, as the Patients list is. A result
 * says the sex and birthdate that tell two patients of one name apart, and whether the patient is blocked. The list is the facility's
 * alone, so no other facility's patient is ever found.
 */
class PatientSearch implements SearchProvider
{
    public function label(): string
    {
        return 'Patients';
    }

    public function search(BsfStaffAccount $staff, SearchTerm $term, int $limit): ?SearchGroup
    {
        if (! PatientResource::canViewAny()) {
            return null;
        }

        $found = $term->whereNamed(PatientResource::getEloquentQuery()->reorder(), ['name'])
            ->orderBy('name')
            ->orderBy('birthdate')
            ->limit($limit + 1)
            ->get();

        if ($found->isEmpty()) {
            return null;
        }

        return new SearchGroup(
            'patients',
            $this->label(),
            $found->take($limit)->map(fn (Patient $patient): SearchResult => new SearchResult(
                $patient->name,
                collect([$patient->sex === 'FEMALE' ? 'Female' : 'Male', $patient->birthdate->format('j M Y'), $patient->isBlocked() ? 'Blocked' : null])->filter()->implode(' · '),
                PatientResource::getUrl('view', ['record' => $patient]),
            ))->values()->all(),
            $found->count() > $limit ? PatientResource::getUrl('index', ['search' => $term->raw]) : null,
        );
    }
}
