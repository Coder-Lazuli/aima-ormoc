import PublicLayout from '@/components/landing/PublicLayout';
import { Kicker, PageHero, PageTitle, Section, SectionDesc } from '@/components/landing/Section';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { followBrowserLink } from '@/lib/browser-links';
import { Link } from '@inertiajs/react';
import { CalendarDays, FileText, ScrollText, ShieldCheck } from 'lucide-react';

/**
 * Source of truth: `docs/terms-and-conditions.md`.
 *
 * The document body is NOT written here. It arrives from the server as
 * `termsHtml`, already rendered by App\Support\TermsDocument — the same class
 * that renders the authenticated first-login gate. This page used to hold a
 * hand-maintained JSX copy of every section, and it silently drifted: when the
 * document was condensed, this page kept serving the removed wording to
 * anonymous visitors, contradicting the text the same visitors were agreeing
 * to at first login.
 *
 * Legal wording now lives in exactly one place. What remains here is the
 * landing-page presentation around it — hero, metadata, and the styling that
 * makes server-rendered markdown match this site's visual language.
 */
const OPERATOR = 'Aima Ormoc';
const EFFECTIVE_DATE = 'October 15, 2026';
const TERMS_VERSION = '1.0';

interface TermsPageProps {
    /**
     * The document's own `## N. Title` headings, in order, as
     * `{ number, title, slug }`. Derived server-side from the same markdown, so
     * the jump cards cannot fall out of step with the body either.
     */
    sections: ReadonlyArray<{ number: number; title: string; slug: string }>;
    /** Pre-rendered HTML of the whole document. */
    termsHtml: string;
}

/**
 * Static framing only — never any part of the document's own wording. The
 * slugs match the GitHub-style heading ids TermsDocument emits for the two
 * `# Part A — Terms of Use` / `# Part B — Data Privacy Notice` headings.
 */
const PART_CARDS = [
    {
        slug: 'part-a--terms-of-use',
        label: 'Part A',
        title: 'Terms of Use',
        desc: 'The rules for using the System.',
    },
    {
        slug: 'part-b--data-privacy-notice',
        label: 'Part B',
        title: 'Data Privacy Notice',
        desc: 'What personal data we process, why, who can see it, how long we keep it, and your rights under the Data Privacy Act of 2012 (RA 10173).',
    },
] as const;

const PART_GROUPS = [
    { slug: 'part-a--terms-of-use', title: 'Part A — Terms of Use', numbers: [1, 2, 3, 4, 5, 6, 7, 8, 9] },
    {
        slug: 'part-b--data-privacy-notice',
        title: 'Part B — Data Privacy Notice',
        numbers: [10, 11, 12, 13, 14, 15, 16, 17, 18],
    },
] as const;

export default function TermsPage({ sections, termsHtml }: TermsPageProps) {
    return (
        <PublicLayout
            title="Terms and Conditions"
            description="Aima Ormoc's Terms of Use and Data Privacy Notice — covering accounts, blood donation, notifications, blood drives, public requests, and your rights under the Data Privacy Act of 2012 (RA 10173)."
        >
            {/* Page Hero */}
            <PageHero>
                <Kicker>
                    <span>POLICIES &bull; TERMS OF USE &amp; DATA PRIVACY NOTICE</span>
                </Kicker>
                <PageTitle>Terms and Conditions</PageTitle>
                <SectionDesc>
                    Please read this document before using Aima Ormoc. It has two parts: the rules for using the System, and our notice on how we
                    handle your personal data.
                </SectionDesc>

                <div className="text-muted-foreground mt-6 flex flex-wrap items-center gap-x-5 gap-y-2 text-xs">
                    <span className="inline-flex items-center gap-1.5">
                        <ShieldCheck size={14} /> Operated by {OPERATOR}
                    </span>
                    <span className="inline-flex items-center gap-1.5">
                        <CalendarDays size={14} /> Effective date: {EFFECTIVE_DATE}
                    </span>
                    <span className="inline-flex items-center gap-1.5">
                        <FileText size={14} /> Version {TERMS_VERSION}
                    </span>
                </div>
            </PageHero>

            <Section className="flex max-w-[960px] flex-col gap-10">
                {/* The document's two parts, as jump links. Slugs come from the
            document's own `# Part A/B` headings, never hand-written. */}
                <div className="grid gap-4 sm:grid-cols-2">
                    {PART_CARDS.map((card) => (
                        <Link
                            onClick={followBrowserLink}
                            key={card.slug}
                            href={`#${card.slug}`}
                            className="focus-visible:outline-ring rounded-2xl focus-visible:outline-2 focus-visible:outline-offset-4"
                        >
                            <Card className="shadow-2xs">
                                <CardHeader>
                                    <div className="text-primary flex items-center gap-2.5">
                                        <FileText size={18} />
                                        <span className="text-xs font-bold tracking-wider uppercase">{card.label}</span>
                                    </div>
                                    <CardTitle>{card.title}</CardTitle>
                                    <CardDescription>{card.desc}</CardDescription>
                                </CardHeader>
                            </Card>
                        </Link>
                    ))}
                </div>

                {/* Contents, generated from the document's own headings. */}
                <Card className="shadow-2xs">
                    <CardHeader>
                        <div className="text-primary flex items-center gap-2.5">
                            <ScrollText size={18} />
                            <h2 className="font-heading text-base font-bold">Contents</h2>
                        </div>
                    </CardHeader>
                    <CardContent>
                        <div className="grid gap-6 sm:grid-cols-2">
                            {PART_GROUPS.map((group) => (
                                <nav key={group.slug} className="flex min-w-0 flex-col gap-1" aria-label={group.title}>
                                    <Link
                                        onClick={followBrowserLink}
                                        href={`#${group.slug}`}
                                        className="text-primary focus-visible:outline-ring mb-2 text-sm font-bold underline-offset-4 hover:underline focus-visible:outline-2"
                                    >
                                        {group.title}
                                    </Link>
                                    {sections
                                        .filter((section) => (group.numbers as readonly number[]).includes(section.number))
                                        .map((section) => (
                                            <Link
                                                onClick={followBrowserLink}
                                                key={section.slug}
                                                href={`#${section.slug}`}
                                                className="text-muted-foreground hover:bg-muted hover:text-primary focus-visible:outline-ring flex items-baseline gap-2 rounded-md px-2 py-1 text-sm focus-visible:outline-2"
                                            >
                                                <span className="text-primary min-w-5 shrink-0 text-xs font-bold">{section.number}</span>
                                                <span>{section.title}</span>
                                            </Link>
                                        ))}
                                </nav>
                            ))}
                        </div>
                    </CardContent>
                </Card>

                {/*
          The document itself, rendered server-side from the canonical markdown.

          dangerouslySetInnerHTML is safe here specifically because the input
          comes from TermsDocument, which strips raw HTML from the source
          (html_input: 'strip') and refuses unsafe links
          (allow_unsafe_links: false). The document's editorial draft comment
          cannot survive that, so nothing authored in it can inject markup or
          script into this page.
        */}
                <article
                    aria-label="Terms document"
                    className="text-foreground [&_h1]:font-heading [&_h2]:font-heading [&_h3]:font-heading [&_li::marker]:text-primary [&_a]:text-primary [&_a:focus-visible]:outline-ring [&_th]:bg-muted [&_th]:font-heading [&_blockquote]:border-primary [&_blockquote]:bg-primary/5 min-w-0 text-base leading-relaxed [&_:is(h1,h2,h3)[id]]:scroll-mt-24 [&_a]:break-words [&_a]:underline [&_a]:underline-offset-2 [&_a:focus-visible]:outline-2 [&_a[href^='#']]:font-semibold [&_blockquote]:mb-5.5 [&_blockquote]:rounded-r-xl [&_blockquote]:border-l-3 [&_blockquote]:px-4.5 [&_blockquote]:py-4 [&_blockquote_p]:mb-0 [&_h1]:mb-2 [&_h1]:text-[clamp(1.9rem,3.4vw,2.4rem)] [&_h1]:font-bold [&_h1]:tracking-tight [&_h2]:mt-11 [&_h2]:mb-3.5 [&_h2]:border-t [&_h2]:pt-6.5 [&_h2]:text-[clamp(1.5rem,2.6vw,1.9rem)] [&_h2]:font-bold [&_h2]:tracking-tight [&_h3]:mt-6.5 [&_h3]:mb-2.5 [&_h3]:text-lg [&_h3]:font-bold [&_hr]:my-8.5 [&_hr]:border-t [&_li]:mb-1.5 [&_ol]:mb-3.5 [&_ol]:list-decimal [&_ol]:pl-5.5 [&_p]:mb-3.5 [&_strong]:font-bold [&_table]:mb-4.5 [&_table]:block [&_table]:w-max [&_table]:max-w-full [&_table]:border-collapse [&_table]:overflow-x-auto [&_table]:text-sm [&_td]:border [&_td]:px-3 [&_td]:py-2.5 [&_td]:align-top [&_th]:border [&_th]:px-3 [&_th]:py-2.5 [&_th]:text-left [&_th]:align-top [&_th]:font-bold [&_ul]:mb-3.5 [&_ul]:list-disc [&_ul]:pl-5.5 [&>:first-child]:mt-0"
                    dangerouslySetInnerHTML={{ __html: termsHtml }}
                />

                {/* Acknowledgement, also present in the document's own closing line —
            kept here as page framing so it stays visible after scrolling. */}
                <p className="text-muted-foreground border-t pt-6 text-center text-sm leading-relaxed">
                    <em>By using the System you acknowledge that you have read these Terms and this Data Privacy Notice.</em>
                </p>
            </Section>
        </PublicLayout>
    );
}
