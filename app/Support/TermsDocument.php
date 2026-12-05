<?php

namespace App\Support;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use League\CommonMark\Extension\HeadingPermalink\HeadingPermalinkExtension;
use RuntimeException;

/**
 * Renders the canonical Terms and Conditions document for panel surfaces.
 *
 * `docs/terms-and-conditions.md` is the single source of truth for the wording.
 * The public React page (resources/js/pages/terms.tsx) renders the same
 * document for anonymous visitors; this class renders it for authenticated
 * first-login acceptance, so the legal text is never maintained in two places.
 *
 * Raw HTML in the source is stripped rather than passed through, so the
 * document's editorial HTML comment (the draft checklist at the top of the
 * file) can never reach a rendered page.
 */
final class TermsDocument
{
    /**
     * The document path, relative to the project root.
     */
    public const SOURCE = 'docs/official/terms-and-conditions.md';

    public static function path(): string
    {
        return base_path(self::SOURCE);
    }

    public static function markdown(): string
    {
        $path = self::path();

        if (! File::exists($path)) {
            throw new RuntimeException("The Terms and Conditions document is missing at [{$path}].");
        }

        // The Data Protection Officer's details are this installation's own (config/terms.php), so the document holds
        // placeholders and not a person's name.
        return strtr(File::get($path), [
            '{{dpo_name}}' => (string) config('terms.dpo.name'),
            '{{dpo_email}}' => (string) config('terms.dpo.email'),
            '{{dpo_address}}' => (string) config('terms.dpo.address'),
        ]);
    }

    /**
     * The document's own `## N. Title` headings, for the page's jump links and
     * table of contents.
     *
     * Derived from the same markdown the body is rendered from, rather than
     * listed by hand in the React page — a hand-maintained list is exactly what
     * let that page go stale when the document was condensed.
     *
     * @return array<int, array{number: int, title: string, slug: string}>
     */
    public static function sections(): array
    {
        preg_match_all('/^## (\d+)\. (.+)$/m', self::markdown(), $matches, PREG_SET_ORDER);

        return array_map(fn (array $match): array => [
            'number' => (int) $match[1],
            'title' => trim($match[2]),
            // The whole `N. Title` line, because the rendered id keeps the
            // number (`2-your-account`, not `your-account`).
            'slug' => self::slug($match[1].'. '.$match[2]),
        ], $matches);
    }

    /**
     * The heading id CommonMark's heading-permalink extension emits for the
     * same heading, so the jump cards and TOC point at ids that actually exist.
     *
     * Deliberately derived by slugifying the full `N. Title` text rather than
     * just the title: CommonMark's default slugger includes the number, so
     * slugifying the title alone produced `your-account` where the rendered id
     * is `2-your-account`. Every such link would have rendered correctly and
     * scrolled nowhere — the same class of bug the in-page shortcuts guard
     * against on the gate page.
     *
     * `TermsDocumentTest` asserts these match the real rendered ids, so a
     * change in either the document's headings or the slug rules breaks a test
     * rather than silently producing dead links.
     */
    public static function slug(string $heading): string
    {
        $slug = Str::lower($heading);

        // GitHub's rule: keep letters, numbers, spaces and hyphens; drop
        // punctuation; turn each space into a hyphen. An em dash is dropped
        // but the spaces around it stay, so they make two hyphens, matching
        // CommonMark's own output (`Part A — Terms of Use` →
        // `part-a--terms-of-use`, as the public Terms page links it).
        $slug = preg_replace('/[^\p{L}\p{N}\s-]/u', '', $slug) ?? '';

        return preg_replace('/\s/u', '-', $slug) ?? '';
    }

    public static function html(): string
    {
        return Str::markdown(self::markdown(), [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
            // The document's own table of contents links to `#2-your-account`
            // style fragments, which are the GitHub slugs of its `## 2. Your
            // account` headings. CommonMark emits no id attributes at all
            // unless the heading-permalink extension is enabled, so without
            // this every shortcut link points at a fragment that does not exist
            // and the browser has nothing to scroll to.
            'heading_permalink' => [
                // Empty prefix: the anchors in the markdown are already the bare
                // GitHub slugs, so the default "content-" prefix would make the
                // rendered ids disagree with them.
                'id_prefix' => '',
                // Put the id on the heading itself rather than on a generated
                // anchor element, so scrolling lands on the heading text.
                'apply_id_to_heading' => true,
                // No visible ¶ marker — the terms are a reading document, not
                // an API reference.
                'insert' => 'none',
            ],
        ], [
            new HeadingPermalinkExtension,
        ]);
    }
}
