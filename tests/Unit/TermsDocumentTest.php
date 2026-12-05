<?php

use App\Support\TermsDocument;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;

/*
 * TermsDocument::path() resolves through base_path(), and markdown() reads the
 * file through the File facade, so both need a container and a facade root.
 * The suite wires TestCase (and with it RefreshDatabase) only into
 * tests/Feature, and this test needs no database for what is ultimately a
 * string transformation. A real TestCase here would demand a live database for
 * no benefit, so the minimum path-only container is set up here and torn down
 * afterwards.
 */
beforeEach(function (): void {
    $app = new Application(dirname(__DIR__, 2));

    Container::setInstance($app);
    Facade::setFacadeApplication($app);
    $app->instance('files', new Filesystem);
    $app->instance('config', new Repository(['terms' => ['dpo' => [
        'name' => 'Test Officer',
        'email' => 'dpo@terms.test',
        'address' => 'Test City',
    ]]]));
});

afterEach(function (): void {
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication(null);
    Container::setInstance(null);
});

/**
 * The terms document links to itself: its "Contents" list and several inline
 * cross-references use [Section N](#n-slug) fragments that must resolve to the
 * `## N. ...` headings. CommonMark emits no ids without the heading-permalink
 * extension, so a regression here silently breaks every shortcut on
 * /admin/accept-terms/ — the links still render, they just do nothing.
 *
 * @return array<string, mixed>
 */
function termsHeadingIds(): array
{
    preg_match_all('/<h[1-6][^>]*\sid="([^"]+)"/i', TermsDocument::html(), $matches);

    return $matches[1];
}

/**
 * @return array<string, mixed>
 */
function termsAnchorFragments(): array
{
    preg_match_all('/href="#([^"]+)"/i', TermsDocument::html(), $matches);

    return $matches[1];
}

it('resolves every in-page terms shortcut to a real heading id', function (): void {
    $ids = termsHeadingIds();

    $unresolved = array_values(array_filter(
        termsAnchorFragments(),
        fn (string $fragment): bool => ! in_array($fragment, $ids, true),
    ));

    expect($unresolved)->toBe([]);
});

it('keeps the terms shortcut fragments unprefixed so they match GitHub slugs', function (): void {
    // A default "content-" prefix would render ids the markdown anchors never
    // reference, which looks correct in markup and still scrolls nowhere.
    $prefixed = array_filter(termsHeadingIds(), fn (string $id): bool => str_starts_with($id, 'content-'));

    expect($prefixed)->toBe([]);
});

it('still strips the editorial draft checklist comment from the rendered terms', function (): void {
    expect(TermsDocument::html())
        ->not->toContain('DRAFT')
        ->and(TermsDocument::html())->toContain('Aima Ormoc');
});

it('names the Data Protection Officer from the installation\'s settings, not from the document (R1.15)', function (): void {
    expect(TermsDocument::markdown())
        ->toContain('Test Officer · dpo@terms.test · Test City')
        ->not->toContain('{{');
});

/*
 * The public /terms page used to hold a hand-maintained JSX copy of the whole
 * document. It drifted: when the markdown was condensed, the page kept serving
 * sections that no longer existed, so anonymous visitors read one set of terms
 * while the same people agreed to a different set at first login. It now
 * renders the canonical document via the `termsHtml` prop instead.
 *
 * These guard the part that can silently break again: the page's jump cards and
 * table of contents are built from section slugs, and a slug that does not match
 * a rendered heading id produces a link that looks right and scrolls nowhere.
 */

/**
 * @return array<string, mixed>
 */
function termsDocumentIds(): array
{
    preg_match_all('/<h[1-6][^>]*\sid="([^"]+)"/i', TermsDocument::html(), $matches);

    return $matches[1];
}

it('derives every public terms jump-link target from a real rendered heading id', function (): void {
    $ids = termsDocumentIds();

    $unresolved = array_values(array_filter(
        TermsDocument::sections(),
        fn (array $section): bool => ! in_array($section['slug'], $ids, true),
    ));

    expect($unresolved)->toBe([]);
});

it('keeps the section number in the derived slug, as the rendered heading id does', function (): void {
    // CommonMark's slugger keeps the number (`2-your-account`). Slugifying the
    // title alone yields `your-account`, which matches no rendered id.
    expect(TermsDocument::sections())
        ->toContain(['number' => 2, 'title' => 'Your account', 'slug' => '2-your-account']);
});
