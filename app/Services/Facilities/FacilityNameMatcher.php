<?php

namespace App\Services\Facilities;

use App\Models\BloodServiceFacility;
use App\Support\FacilityNameKey;
use Illuminate\Support\Collection;

/**
 * R3.2 — finds the facilities a typed name might already be, so staff look
 * before they add another.
 *
 * Verified and unverified facilities are searched together: the commonest
 * duplicate is a verified facility entered again as an outside one. The match
 * is advisory. The hard guarantee against the same name typed two ways is the
 * unique name key; this catches the near misses that key cannot ("Ormoc Dist.
 * Hospital", "Gatchalian Medical Ctr", a dropped word, a typo).
 *
 * Pilot scale on purpose: the list is a few dozen to a few hundred names, so
 * every name is loaded and scored in PHP rather than reaching for a database
 * feature MySQL does not have.
 */
class FacilityNameMatcher
{
    /** Shown as a suggestion. */
    public const SUGGEST_AT = 0.6;

    /**
     * Strong enough that creating a new facility asks for confirmation. High on
     * purpose: nearly every facility in Ormoc shares a city name and a kind of
     * place ("Ormoc District Hospital", "Ormoc Doctors Hospital"), so a lower
     * bar would ask on most names. At this level it is an abbreviation, a typo
     * or reordered words of the same name that gets held; a merely similar name
     * is only suggested.
     */
    public const CONFIRM_AT = 0.85;

    /**
     * Words that describe the kind of place and carry little of its identity.
     * Used for ranking only; the unique key never drops them.
     *
     * @var list<string>
     */
    private const FILLER = [
        'the', 'of', 'and', 'inc', 'incorporated', 'corp', 'corporation',
        'hospital', 'hosp', 'medical', 'med', 'center', 'centre', 'ctr',
        'clinic', 'general', 'city', 'provincial', 'district', 'rural',
        'health', 'unit', 'blood', 'bank', 'station', 'foundation',
    ];

    /**
     * @return Collection<int, array{id: int, name: string, verified: bool, score: float}>
     */
    public function matches(string $query, int $limit = 8, float $minimum = self::SUGGEST_AT): Collection
    {
        $query = trim($query);

        if ($query === '') {
            return collect();
        }

        $needle = $this->prepare($query);

        return BloodServiceFacility::query()
            ->select(['id', 'full_name', 'display_name'])
            ->whereNotNull('name_key')
            ->with(['verified:id,bsf_id', 'unverified:id,bsf_id'])
            ->get()
            ->map(function (BloodServiceFacility $facility) use ($needle): array {
                $score = max(
                    $this->score($needle, $this->prepare((string) $facility->display_name)),
                    $this->score($needle, $this->prepare((string) $facility->full_name)),
                );

                return [
                    'id' => (int) $facility->getKey(),
                    'name' => (string) $facility->display_name,
                    'verified' => $facility->verified !== null,
                    'score' => round($score, 3),
                ];
            })
            ->filter(fn (array $match): bool => $match['score'] >= $minimum)
            ->sortByDesc('score')
            ->take($limit)
            ->values();
    }

    /**
     * What a picker shows while the box is still empty: the facilities in name
     * order, so the common ones are reachable without typing.
     *
     * @return Collection<int, array{id: int, name: string, verified: bool, score: float}>
     */
    public function listing(int $limit = 30): Collection
    {
        return BloodServiceFacility::query()
            ->select(['id', 'full_name', 'display_name'])
            ->whereNotNull('name_key')
            ->with(['verified:id,bsf_id', 'unverified:id,bsf_id'])
            ->orderBy('display_name')
            ->limit($limit)
            ->get()
            ->map(fn (BloodServiceFacility $facility): array => [
                'id' => (int) $facility->getKey(),
                'name' => (string) $facility->display_name,
                'verified' => $facility->verified !== null,
                'score' => 0.0,
            ]);
    }

    /**
     * What a picker shows for typed text: names that contain it first (the
     * obvious answer to a prefix or a word), then the near spellings.
     *
     * @return Collection<int, array{id: int, name: string, verified: bool, score: float}>
     */
    public function search(string $term, int $limit = 15): Collection
    {
        $term = trim($term);

        if ($term === '') {
            return $this->listing($limit);
        }

        $contains = BloodServiceFacility::query()
            ->select(['id', 'full_name', 'display_name'])
            ->whereNotNull('name_key')
            ->with(['verified:id,bsf_id', 'unverified:id,bsf_id'])
            ->where(fn ($query) => $query
                ->where('display_name', 'like', '%'.$term.'%')
                ->orWhere('full_name', 'like', '%'.$term.'%'))
            ->orderBy('display_name')
            ->limit($limit)
            ->get()
            ->map(fn (BloodServiceFacility $facility): array => [
                'id' => (int) $facility->getKey(),
                'name' => (string) $facility->display_name,
                'verified' => $facility->verified !== null,
                'score' => 1.0,
            ]);

        return $contains
            ->concat($this->matches($term, $limit))
            ->unique('id')
            ->take($limit)
            ->values();
    }

    /**
     * Matches strong enough that a new facility should be confirmed as a
     * different one before it is created.
     *
     * @return Collection<int, array{id: int, name: string, verified: bool, score: float}>
     */
    public function likelyDuplicates(string $name): Collection
    {
        return $this->matches($name, limit: 5, minimum: self::CONFIRM_AT);
    }

    /**
     * @return array{key: string, tokens: list<string>, informative: list<string>}
     */
    private function prepare(string $name): array
    {
        $key = FacilityNameKey::for($name);
        $tokens = $key === '' ? [] : explode(' ', $key);
        $informative = array_values(array_filter($tokens, fn (string $t): bool => ! in_array($t, self::FILLER, true)));

        return [
            'key' => $key,
            'tokens' => $tokens,
            // A name made only of filler words ("City Hospital") still compares.
            'informative' => $informative === [] ? $tokens : $informative,
        ];
    }

    /**
     * @param  array{key: string, tokens: list<string>, informative: list<string>}  $a
     * @param  array{key: string, tokens: list<string>, informative: list<string>}  $b
     */
    private function score(array $a, array $b): float
    {
        if ($a['key'] === '' || $b['key'] === '') {
            return 0.0;
        }

        if ($a['key'] === $b['key']) {
            return 1.0;
        }

        similar_text($a['key'], $b['key'], $percent);

        // Sharing only the identifying words is weaker evidence than sharing
        // the whole name, and weaker still when there is a single such word
        // (in Ormoc nearly every facility begins with it).
        $fewWords = min(count($a['informative']), count($b['informative'])) < 2;
        $informative = $this->tokenOverlap($a['informative'], $b['informative']) * ($fewWords ? 0.6 : 0.8);

        return max(
            $this->tokenOverlap($a['tokens'], $b['tokens']),
            $informative,
            ($percent / 100) * 0.95,
        );
    }

    /**
     * Share of informative words the two names have in common, counting a word
     * that is an abbreviation or a near spelling of the other as shared.
     *
     * @param  list<string>  $left
     * @param  list<string>  $right
     */
    private function tokenOverlap(array $left, array $right): float
    {
        if ($left === [] || $right === []) {
            return 0.0;
        }

        $remaining = $right;
        $shared = 0;

        foreach ($left as $token) {
            foreach ($remaining as $index => $candidate) {
                if ($this->sameWord($token, $candidate)) {
                    $shared++;
                    unset($remaining[$index]);

                    break;
                }
            }
        }

        return $shared / (count($left) + count($right) - $shared);
    }

    private function sameWord(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }

        $shortest = min(strlen($a), strlen($b));

        // "dist" for "district", "hosp" for "hospital".
        if ($shortest >= 3 && (str_starts_with($a, $b) || str_starts_with($b, $a))) {
            return true;
        }

        $longest = max(strlen($a), strlen($b));
        $allowed = $longest >= 8 ? 2 : ($longest >= 5 ? 1 : 0);

        return $allowed > 0 && levenshtein($a, $b) <= $allowed;
    }
}
