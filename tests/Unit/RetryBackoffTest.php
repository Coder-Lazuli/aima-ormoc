<?php

use App\Support\RetryBackoff;

/*
| AGENTS.md 6.2: retries after a third-party failure (here, mail) wait with jitter, so they do not land together.
*/

it('keeps each wait within a fifth of its base and does not give every job the same waits', function (): void {
    $waits = array_map(fn (): array => RetryBackoff::jittered([10, 60]), range(1, 50));

    foreach ($waits as [$first, $second]) {
        expect($first)->toBeBetween(8, 12)
            ->and($second)->toBeBetween(48, 72);
    }

    expect(count(array_unique(array_map(fn (array $pair): string => implode('/', $pair), $waits))))->toBeGreaterThan(1);
});
