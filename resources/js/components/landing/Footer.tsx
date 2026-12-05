import { Separator } from '@/components/ui/separator';
import { cn } from '@/lib/utils';
import { Link } from '@inertiajs/react';
import { SHELL_WIDTH } from './Section';

const FOOTER_LINKS = [
    { label: 'Facilities', routeName: 'facilities.index' },
    { label: 'Donation guide', routeName: 'donation-guide' },
    { label: 'FAQ', routeName: 'faq' },
    { label: 'Terms & Privacy', routeName: 'terms' },
    { label: 'About us', routeName: 'about-us' },
    { label: 'Blood drives', routeName: 'blood-drives.index' },
];

export default function Footer() {
    return (
        <footer id="contact" className="dark bg-background text-foreground text-sm">
            <Separator />
            <div className={cn(SHELL_WIDTH, 'flex flex-col gap-6 py-10')}>
                <div className="grid gap-6 sm:grid-cols-2 sm:gap-16">
                    <div className="flex flex-col gap-3">
                        <div className="flex items-center gap-3">
                            <img src="/images/brand/aima-logo.png" alt="" className="size-9 object-contain" />
                            <span className="font-heading text-xl font-semibold tracking-tight">Aima Ormoc</span>
                        </div>
                        <p className="text-muted-foreground max-w-sm text-sm leading-relaxed">
                            A blood bank and donation management system for Ormoc City.
                        </p>
                        <p className="text-muted-foreground leading-relaxed">&copy; 2026 Aima Ormoc</p>
                    </div>
                    <nav aria-label="Footer" className="grid grid-cols-2 gap-x-6">
                        {FOOTER_LINKS.map(({ label, routeName }) => (
                            <Link
                                key={routeName}
                                href={route(routeName)}
                                className="focus-visible:outline-ring inline-flex min-h-11 items-center underline-offset-4 transition-colors hover:underline focus-visible:rounded-sm focus-visible:outline-2 focus-visible:outline-offset-4"
                            >
                                {label}
                            </Link>
                        ))}
                    </nav>
                </div>
                <Separator />
                <p className="text-muted-foreground leading-relaxed">
                    <strong className="font-semibold">Not for emergencies.</strong> For urgent medical needs, contact your facility or emergency
                    services directly.
                </p>
            </div>
        </footer>
    );
}
