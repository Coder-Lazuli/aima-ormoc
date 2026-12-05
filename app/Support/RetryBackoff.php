<?php

namespace App\Support;

/**
 * The waits between a queued job's retries (AGENTS.md 6.2): each is moved by a random share either way, so the retries
 * of many jobs that failed together (a mail server turning them away) do not all land on the same second.
 */
final class RetryBackoff
{
    /**
     * @param  list<int>  $seconds  the base waits, in order
     * @param  float  $spread  how far a wait may move, as a share of itself (0.2 is a fifth either way)
     * @return list<int>
     */
    public static function jittered(array $seconds, float $spread = 0.2): array
    {
        return array_map(
            fn (int $wait): int => random_int((int) round($wait * (1 - $spread)), (int) round($wait * (1 + $spread))),
            $seconds,
        );
    }
}
