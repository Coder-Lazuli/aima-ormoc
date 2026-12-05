<?php

namespace App\Services\Search;

use Illuminate\Database\Eloquent\Builder;

/**
 * R8.3 (drafted, B168): what staff typed in the header search, read once for every provider: the words (each of which has to be
 * somewhere in a name), a prefix for a code, and the pattern a contact would match. Wildcards typed by a person are escaped, so a
 * "%" or "_" is only ever a character.
 *
 * A search shorter than three characters finds nothing at all, so a single letter cannot read a list out; the one exception is a
 * blood type written as its letter and Rh (A+, O-), which is a code and not a name.
 */
final class SearchTerm
{
    public const MINIMUM = 3;

    /** @var list<string> */
    public readonly array $words;

    public readonly string $raw;

    public function __construct(string $typed)
    {
        $this->raw = trim((string) preg_replace('/\s+/u', ' ', $typed));
        $this->words = array_values(array_filter(explode(' ', $this->raw), fn (string $word): bool => $word !== ''));
    }

    public function isUsable(): bool
    {
        return mb_strlen($this->raw) >= self::MINIMUM || $this->bloodType() !== null;
    }

    /**
     * A blood type written as the letter and the Rh, nothing else ("A+", "ab-", "O +"): the type and Rh as units and requests store them.
     *
     * @return array{type: string, rh: string}|null
     */
    public function bloodType(): ?array
    {
        if (preg_match('/^(AB|A|B|O)\s*([+-])$/i', $this->raw, $found) !== 1) {
            return null;
        }

        return ['type' => strtoupper($found[1]), 'rh' => $found[2] === '+' ? 'POSITIVE' : 'NEGATIVE'];
    }

    /** A pattern that matches the typed text anywhere in a column. */
    public function contains(string $word): string
    {
        return '%'.self::escape($word).'%';
    }

    /** A pattern that matches a code beginning with the typed text (the whole term, spaces and all). */
    public function startsWith(): string
    {
        return self::escape($this->raw).'%';
    }

    /**
     * Narrows a query to names that have every typed word at the start of a word in one of the columns ("cru" finds DELA CRUZ, "ruz"
     * does not). A person is looked for by what they are called, so the match is on whole words' beginnings, not on any letters.
     *
     * @param  list<string>  $columns
     */
    public function whereNamed(Builder $query, array $columns): Builder
    {
        foreach ($this->words as $word) {
            $escaped = self::escape($word);

            $query->where(function (Builder $any) use ($columns, $escaped): void {
                foreach ($columns as $column) {
                    $any->orWhere($column, 'like', $escaped.'%')->orWhere($column, 'like', '% '.$escaped.'%');
                }
            });
        }

        return $query;
    }

    /**
     * What a contact would be stored as and matched by (R1.16): a phone number written however (+63 917…, 0917…) is matched on its
     * digits after the country or trunk prefix, from four digits; an email, or anything with an "@", on the text typed, from four
     * characters. Null when the search cannot be a contact: a word with letters is a name or a code.
     *
     * @return array{kind: string, like: string, needle: string}|null `needle` is the text itself, for saying which contact matched
     */
    public function contact(): ?array
    {
        if (str_contains($this->raw, '@')) {
            return mb_strlen($this->raw) >= 4 ? ['kind' => 'EMAIL', 'like' => '%'.self::escape(mb_strtolower($this->raw)).'%', 'needle' => mb_strtolower($this->raw)] : null;
        }

        if (preg_match('/[^\d\s+\-().]/', $this->raw) === 1) {
            return null;
        }

        $digits = preg_replace('/\D/', '', $this->raw) ?? '';

        // A Philippine mobile number is 9 and nine more digits; 63 and 0 in front are the country and trunk prefixes.
        $national = match (true) {
            str_starts_with($digits, '63') => substr($digits, 2),
            str_starts_with($digits, '0') => substr($digits, 1),
            default => $digits,
        };

        return strlen($national) >= 4 ? ['kind' => 'PHONE_NUMBER', 'like' => '%'.self::escape($national).'%', 'needle' => $national] : null;
    }

    public static function escape(string $text): string
    {
        return addcslashes($text, '\\%_');
    }
}
