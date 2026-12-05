import { Button } from '@/components/ui/button';
import { Link } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
import { PageTitle, Section, SectionDesc } from './Section';

export default function Hero() {
    return (
        <Section
            data-welcome-hero
            aria-label="Aima Ormoc hero"
            className="relative isolate flex min-h-144 max-w-none flex-col items-center justify-center gap-8 py-16 text-center sm:min-h-160 sm:py-20"
        >
            <div data-welcome-hero-backdrop aria-hidden="true" className="absolute inset-0 -z-10">
                <img src="/images/landing/ormoc-hero.jpg" alt="" className="h-full w-full object-cover opacity-25 dark:opacity-15" />
                <div className="from-primary/20 via-background/85 to-background absolute inset-0 bg-linear-to-b" />
            </div>
            <div className="flex flex-col items-center gap-4">
                <PageTitle className="mb-0 max-w-3xl text-5xl text-balance sm:text-7xl">
                    <span data-welcome-hero-line className="inline-block">
                        Give blood
                    </span>
                    <span data-welcome-hero-line className="inline-block">
                        Build a healthier Ormoc
                    </span>
                </PageTitle>

                <SectionDesc data-welcome-hero-copy className="dark:text-slate-300">
                    Find blood drives, visit blood banks, and learn how your donation helps the community.
                </SectionDesc>
            </div>

            <div data-welcome-hero-actions className="flex flex-col items-center gap-3 sm:flex-row">
                <Button asChild size="lg">
                    <Link href={route('blood-drives.index')}>
                        Find a blood drive
                        <ArrowRight aria-hidden="true" />
                    </Link>
                </Button>
                <Button asChild variant="secondary" size="lg">
                    <Link href={route('facilities.index')}>View blood banks</Link>
                </Button>
            </div>
        </Section>
    );
}
