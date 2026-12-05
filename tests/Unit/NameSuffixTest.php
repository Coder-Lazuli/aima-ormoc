<?php

use App\Support\NameSuffix;

it('normalizes the generational spellings of a suffix to a Roman numeral (R1.1)', function (?string $input, string $expected): void {
    expect(NameSuffix::parse($input))->toBe($expected)
        ->and(NameSuffix::normalize($input))->toBe($expected)
        ->and(NameSuffix::isValid($input))->toBeTrue();
})->with([
    'Sr. is I' => ['Sr.', 'I'],
    'senior is I' => ['senior', 'I'],
    '1st is I' => ['1st', 'I'],
    'Jr. is II' => ['Jr.', 'II'],
    'Jr is II' => ['Jr', 'II'],
    'jr with spaces and commas' => [' , jr . ', 'II'],
    'Junior is II' => ['JUNIOR', 'II'],
    '2nd is II' => ['2nd', 'II'],
    'second is II' => ['Second', 'II'],
    '3rd is III' => ['3rd', 'III'],
    'third is III' => ['third', 'III'],
    '4 is IV' => ['4', 'IV'],
    'lower-case roman' => ['iii', 'III'],
    'Roman stays' => ['IV', 'IV'],
    '10th is X' => ['10th', 'X'],
    '21st is XXI' => ['21st', 'XXI'],
    '99 is XCIX' => ['99', 'XCIX'],
    '100 is C' => ['100', 'C'],
    'C is C' => ['c', 'C'],
]);

it('refuses anything that is not a generational suffix up to 100 (R1.1)', function (string $input): void {
    expect(NameSuffix::parse($input))->toBeNull()
        ->and(NameSuffix::isValid($input))->toBeFalse()
        ->and(fn () => NameSuffix::normalize($input))->toThrow(InvalidArgumentException::class);
})->with([
    'a professional suffix' => ['MD'],
    'a doctorate' => ['Ph.D'],
    'a title' => ['Esq.'],
    'one past the limit' => ['101'],
    'zero' => ['0'],
    'a Roman numeral past C' => ['CI'],
    'a malformed Roman numeral' => ['IIII'],
    'another malformed one' => ['VX'],
    'and another' => ['IL'],
    'ordinal word past tenth' => ['eleventh'],
    'free text' => ['the third of his name'],
]);

it('treats a blank suffix as no suffix (R1.1)', function (?string $input): void {
    expect(NameSuffix::parse($input))->toBeNull()
        ->and(NameSuffix::normalize($input))->toBeNull()
        ->and(NameSuffix::isValid($input))->toBeTrue();
})->with(['empty' => [''], 'spaces' => ['   '], 'null' => [null]]);
