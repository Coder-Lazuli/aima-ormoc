<?php

namespace App\Exceptions;

use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * R3.2 — a new facility name looks like one that already exists. Unlike a
 * refused duplicate this can be overridden: the caller confirms it is a
 * different facility and submits again.
 */
class SimilarFacilityExists extends ValidationException
{
    /**
     * @param  Collection<int, array{id: int, name: string, verified: bool, score: float}>  $matches
     */
    public static function forMatches(Collection $matches): self
    {
        $names = $matches
            ->map(fn (array $m): string => $m['name'].($m['verified'] ? ' (verified)' : ''))
            ->implode(', ');

        $exception = static::withMessages([
            'full_name' => "This looks like an existing facility: {$names}. Confirm it is a different facility to add it.",
        ]);

        $exception->matches = $matches;

        return $exception;
    }

    /** @var Collection<int, array{id: int, name: string, verified: bool, score: float}> */
    public Collection $matches;
}
