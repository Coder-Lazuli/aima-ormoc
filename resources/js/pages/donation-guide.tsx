import PublicLayout from '@/components/landing/PublicLayout';
import { PageTitle, Section, SectionDesc, SectionTitle, SHELL_WIDTH } from '@/components/landing/Section';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { cn } from '@/lib/utils';
import { Link } from '@inertiajs/react';
import { ArrowRight, CalendarClock, CalendarDays, Clock, HeartHandshake, HeartPulse, Scale, ShieldCheck, UserCheck, Utensils } from 'lucide-react';
import { requirements, steps } from '../../content/donor-help.json';

/** The icon each requirement or step names in the shared content. */
const ICONS = {
    'calendar-days': CalendarDays,
    'calendar-clock': CalendarClock,
    scale: Scale,
    'heart-pulse': HeartPulse,
    utensils: Utensils,
    'user-check': UserCheck,
    'heart-handshake': HeartHandshake,
    clock: Clock,
    'shield-check': ShieldCheck,
} as const;

// The requirements and the steps are the donor help content shared with the donor panel and the donor app
// (resources/content/donor-help.json); this page only draws them.
const REQUIREMENTS = requirements.map((item) => ({ title: item.title, desc: item.description, icon: ICONS[item.icon as keyof typeof ICONS] }));

const STEPS = steps.map((item) => ({
    step: item.step,
    phase: item.phase,
    title: item.title,
    desc: item.description,
    icon: ICONS[item.icon as keyof typeof ICONS],
}));

const PHASES = Array.from(new Set(STEPS.map((step) => step.phase)));

export default function DonationGuidePage() {
    return (
        <PublicLayout
            title="Complete Blood Donation Guide"
            description="Step-by-step instructions on preparing for blood donation, physical health screening, on-site donor account registration, and post-donation recovery in Ormoc City."
        >
            <header className={cn(SHELL_WIDTH, 'border-b pt-10 pb-8 sm:pt-12')}>
                <div className="max-w-3xl">
                    <PageTitle>Complete Donation Guide</PageTitle>
                    <p className="text-muted-foreground max-w-2xl text-base leading-relaxed">
                        Learn how to prepare, what happens at the facility, and how to recover afterward.
                    </p>
                </div>
            </header>

            <Section className="flex flex-col gap-14 py-12 sm:gap-16 sm:py-14">
                <section aria-labelledby="eligibility-title">
                    <div className="max-w-2xl">
                        <SectionTitle id="eligibility-title" className="text-2xl sm:text-3xl">
                            Can I donate today?
                        </SectionTitle>
                        <SectionDesc className="mb-0">Basic requirements for a standard whole blood donation.</SectionDesc>
                    </div>

                    <ul className="mt-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        {REQUIREMENTS.map((item) => {
                            const Icon = item.icon;

                            return (
                                <li key={item.title}>
                                    <Card size="sm" className="h-full shadow-2xs">
                                        <CardContent className="flex h-full flex-col gap-3">
                                            <span className="bg-primary/10 text-primary grid size-9 shrink-0 place-items-center rounded-xl">
                                                <Icon className="size-4.5" aria-hidden="true" />
                                            </span>
                                            <div className="flex flex-col gap-1">
                                                <h3 className="font-heading text-foreground text-sm font-semibold">{item.title}</h3>
                                                <p className="text-muted-foreground text-sm leading-relaxed">{item.desc}</p>
                                            </div>
                                        </CardContent>
                                    </Card>
                                </li>
                            );
                        })}
                    </ul>
                </section>

                <section aria-labelledby="journey-title">
                    <div className="max-w-2xl">
                        <SectionTitle id="journey-title" className="text-2xl sm:text-3xl">
                            What to expect on donation day
                        </SectionTitle>
                        <SectionDesc className="mb-0">
                            The complete on-site process takes approximately 30–45 minutes, with the blood draw taking less than 10 minutes.
                        </SectionDesc>
                    </div>

                    <div className="mt-8 flex max-w-3xl flex-col gap-8">
                        {PHASES.map((phase) => (
                            <div key={phase} className="flex flex-col gap-4">
                                <h3 className="text-foreground text-sm font-semibold">{phase}</h3>
                                <ol className="before:bg-border relative flex flex-col gap-6 before:absolute before:top-5 before:bottom-5 before:left-5 before:w-px">
                                    {STEPS.filter((step) => step.phase === phase).map((step) => {
                                        const Icon = step.icon;

                                        return (
                                            <li key={step.step} className="flex gap-4">
                                                <span
                                                    aria-hidden="true"
                                                    className="bg-background text-primary ring-border z-10 grid size-10 shrink-0 place-items-center rounded-full text-sm font-semibold tabular-nums ring-1"
                                                >
                                                    {step.step}
                                                </span>
                                                <div className="min-w-0 pt-0.5">
                                                    <span className="sr-only">STEP {step.step} </span>
                                                    <h4 className="font-heading text-foreground flex items-center gap-2 text-base font-semibold">
                                                        <Icon className="text-muted-foreground size-4 shrink-0" aria-hidden="true" />
                                                        {step.title}
                                                    </h4>
                                                    <p className="text-muted-foreground mt-1.5 text-sm leading-relaxed">{step.desc}</p>
                                                </div>
                                            </li>
                                        );
                                    })}
                                </ol>
                            </div>
                        ))}
                    </div>
                </section>

                <section aria-labelledby="cta-title">
                    <Card className="relative isolate min-h-56 justify-center gap-6 overflow-hidden border-0 py-10 text-white shadow-2xs sm:min-h-64 sm:py-12">
                        <div
                            aria-hidden="true"
                            className="from-primary via-primary/90 to-primary/30 pointer-events-none absolute inset-0 -z-10 bg-linear-to-r"
                        />
                        <CardContent className="flex flex-col gap-5 sm:flex-row sm:items-center sm:justify-between">
                            <div className="max-w-xl">
                                <h2 id="cta-title" className="font-heading text-2xl font-semibold">
                                    Ready to save a life?
                                </h2>
                                <p className="mt-2 text-sm leading-relaxed text-white/90">
                                    Find a listed blood bank in Ormoc City and confirm its donation schedule before visiting. Blood stations do not
                                    collect donations.
                                </p>
                            </div>

                            <Button asChild size="lg" variant="secondary" className="self-start sm:self-auto">
                                <Link href={route('facilities.index')}>
                                    Locate a Facility
                                    <ArrowRight data-icon="inline-end" />
                                </Link>
                            </Button>
                        </CardContent>
                        <img
                            src="/images/landing/community-story-banner.jpg"
                            alt=""
                            width={1920}
                            height={720}
                            loading="lazy"
                            className="absolute inset-0 -z-20 size-full object-cover"
                        />
                    </Card>
                </section>
            </Section>
        </PublicLayout>
    );
}
