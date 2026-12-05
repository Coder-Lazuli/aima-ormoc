import { cn } from '@/lib/utils';
import { type ComponentPropsWithoutRef } from 'react';

/**
 * The page rhythm every public page shares. It lived as `page-hero`, `section-pad`,
 * `section-kicker`, `section-title` and `section-desc` in landing.css; it is defined
 * here once instead of being repeated as utility strings on ten pages.
 */

/** The shared public content width with a six-unit gutter per side. */
export const SHELL_WIDTH = 'mx-auto w-full max-w-7xl px-6';

export function PageHero({ className, children, ...props }: ComponentPropsWithoutRef<'section'>) {
    return (
        <section className={cn('border-b border-slate-100 bg-gradient-to-b from-slate-50 to-white pt-13 pb-9', className)} {...props}>
            <div className={SHELL_WIDTH}>{children}</div>
        </section>
    );
}

export function Section({ className, children, ...props }: ComponentPropsWithoutRef<'section'>) {
    return (
        <section className={cn('py-20 sm:py-24', SHELL_WIDTH, className)} {...props}>
            {children}
        </section>
    );
}

export function Kicker({ className, children, ...props }: ComponentPropsWithoutRef<'div'>) {
    return (
        <div className={cn('text-primary mb-3 inline-flex items-center gap-2 text-xs font-bold tracking-widest uppercase', className)} {...props}>
            {children}
        </div>
    );
}

/** The one title scale every page and section shares. */
const TITLE = 'font-heading text-4xl leading-tight font-medium tracking-tight sm:text-5xl';

export function SectionTitle({ className, children, ...props }: ComponentPropsWithoutRef<'h2'>) {
    return (
        <h2 className={cn(TITLE, 'mb-4', className)} {...props}>
            {children}
        </h2>
    );
}

/** The `<h1>` of a page hero. Same scale as a section title so no page drifts. */
export function PageTitle({ className, children, ...props }: ComponentPropsWithoutRef<'h1'>) {
    return (
        <h1 className={cn(TITLE, 'mb-4', className)} {...props}>
            {children}
        </h1>
    );
}

export function SectionDesc({ className, children, ...props }: ComponentPropsWithoutRef<'p'>) {
    return (
        <p className={cn('text-muted-foreground max-w-2xl text-base leading-relaxed', className)} {...props}>
            {children}
        </p>
    );
}
