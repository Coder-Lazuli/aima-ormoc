<?php

use App\Filament\Tables\LinkedTimelineEntry;
use Illuminate\Support\Carbon;

/*
| B62 — a timeline card carries links as the package's own card does not: a link opens, a name the viewer may not open is
| plain text, and nothing a label holds is ever markup. The links go in front of the card's footer, where the package
| puts it, so a package update that moves the footer fails here.
*/

function linkedCard(array $links): string
{
    $record = ['title' => 'Stored', 'at' => Carbon::parse('2026-10-29 10:00')];

    return LinkedTimelineEntry::make()
        ->record($record)
        ->title(fn (array $record): string => $record['title'])
        ->time(fn (array $record) => $record['at'], 'M j, Y')
        ->links(fn (): array => $links)
        ->toEmbeddedHtml();
}

it('renders a link, plain text for a name with no address, and escapes both (B62)', function (): void {
    $html = linkedCard([
        ['label' => 'Blood request 7f3a9c21...c92', 'url' => '/blood-requests/7f3a'],
        ['label' => '<script>alert(1)</script>', 'url' => null],
    ]);

    expect($html)->toContain('<a href="/blood-requests/7f3a"')->toContain('Blood request 7f3a9c21...c92</a>')
        ->and($html)->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')->not->toContain('<script>');
});

it('puts the links in front of the card\'s footer and adds nothing when there are none (B62)', function (): void {
    $withLink = linkedCard([['label' => 'A request', 'url' => '/r']]);

    expect(strpos($withLink, 'A request'))->toBeLessThan(strpos($withLink, 'ftv-card-meta"'))
        ->and(linkedCard([]))->not->toContain('ftv-card-links');
});
