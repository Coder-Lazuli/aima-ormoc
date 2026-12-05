import { Head } from '@inertiajs/react';
import { gsap } from 'gsap';
import { ScrollSmoother } from 'gsap/ScrollSmoother';
import { ScrollTrigger } from 'gsap/ScrollTrigger';
import { type ReactNode, useLayoutEffect } from 'react';
import Footer from './Footer';
import Header from './Header';
import NavigationFeedback from './NavigationFeedback';

gsap.registerPlugin(ScrollTrigger, ScrollSmoother);

interface SiteShellProps {
    children: ReactNode;
}

/** Everything around a public page's content. The home page renders its own head, so the shell is exported. */
export function SiteShell({ children }: SiteShellProps) {
    useLayoutEffect(() => {
        const media = gsap.matchMedia();

        media.add('(prefers-reduced-motion: no-preference)', () => {
            const smoother = ScrollSmoother.create({
                smooth: 0.25,
                effects: true,
                normalizeScroll: true,
            });

            return () => smoother.kill();
        });

        return () => media.revert();
    }, []);

    return (
        <div className="bg-background relative overflow-hidden leading-relaxed">
            <Header />
            <NavigationFeedback />

            <div id="smooth-wrapper" data-public-scroll-wrapper>
                <div id="smooth-content" data-public-scroll-content className="pt-18.75">
                    <main>{children}</main>

                    <Footer />
                </div>
            </div>
        </div>
    );
}

interface PublicLayoutProps {
    title: string;
    description?: string;
    children: ReactNode;
}

export default function PublicLayout({
    title,
    description = 'Aima Ormoc is a civic blood bank and donation management system for Ormoc City, Leyte. Find a facility, attend a blood drive, and learn how to donate.',
    children,
}: PublicLayoutProps) {
    return (
        <>
            <Head title={`${title} — AIMA ORMOC`}>
                <meta name="description" content={description} />
                <meta property="og:title" content={`${title} · AIMA ORMOC`} />
                <meta property="og:description" content={description} />
            </Head>

            <SiteShell>{children}</SiteShell>
        </>
    );
}
