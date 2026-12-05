<?php

use App\Support\MarkedQrCode;
use Illuminate\Support\Str;

/*
| R8.1, R8.2 — the code of a blood unit, a donor and a request is drawn by one class, with the system's mark in the
| middle. A scanner reads past the mark only while it stays small and clear of the three corner squares.
*/

it('puts the mark in the middle of an identifier\'s code, clear of the corner squares and small enough to read past (R8.1, R8.2, B67, B70)', function (): void {
    $svg = MarkedQrCode::svg((string) Str::uuid());

    preg_match('/viewBox="0 0 ([0-9.]+) /', $svg, $box);
    preg_match('/<rect x="([0-9.]+)" y="[0-9.]+" width="([0-9.]+)"/', $svg, $backing);

    $side = (float) $box[1];

    expect($svg)->toContain('<image href="data:image/png;base64,')
        // A two-square quiet border, then a corner square of seven and its separator.
        ->and((float) $backing[1])->toBeGreaterThanOrEqual(2 + 8)
        // Error correction H can lose about a quarter of the code; the mark takes well under a tenth.
        ->and(((float) $backing[2] / $side) ** 2)->toBeLessThan(0.1);
});

it('draws the same text as the same code and another text as another (R8.1)', function (): void {
    $text = (string) Str::uuid();

    expect(MarkedQrCode::svg($text))->toBe(MarkedQrCode::svg($text))
        ->and(MarkedQrCode::svg($text))->not->toBe(MarkedQrCode::svg((string) Str::uuid()));
});
