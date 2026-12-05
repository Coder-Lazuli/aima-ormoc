import PublicLayout from '@/components/landing/PublicLayout';
import { PageTitle, Section, SectionDesc, SectionTitle, SHELL_WIDTH } from '@/components/landing/Section';
import { researcherProfiles } from '@/lib/landingData';
import { cn } from '@/lib/utils';

const AUDIENCES = [
    {
        title: 'Donors',
        description: 'Find drives and facilities, and keep a verified donor record after donating on-site.',
    },
    {
        title: 'Healthcare facilities',
        description: 'Schedule drives and manage blood inventory and donor relationships in one place.',
    },
    {
        title: 'The public',
        description: 'Follow anonymized blood requests and know when a shortage needs volunteers.',
    },
];

export default function AboutUsPage() {
    return (
        <PublicLayout
            title="About us"
            description="Aima Ormoc is a civic blood management and donor tracking platform for Ormoc City, built by student researchers to connect donors, facilities, and blood drives."
        >
            <header className={cn(SHELL_WIDTH, 'border-b pt-10 pb-8 sm:pt-12')}>
                <div className="max-w-3xl">
                    <PageTitle>About Aima Ormoc</PageTitle>
                    <p className="text-muted-foreground max-w-2xl text-base leading-relaxed">
                        Aima Ormoc is a civic blood management and donor tracking platform for Ormoc City, Leyte. It connects donors, blood drives,
                        and facilities so blood needs are easier to see, plan for, and meet.
                    </p>
                </div>
            </header>

            <Section className="flex flex-col gap-16 py-12 sm:py-16">
                <section aria-labelledby="purpose-title">
                    <h2 id="purpose-title" className="sr-only">
                        Our purpose
                    </h2>
                    <p className="text-foreground max-w-3xl text-xl leading-relaxed font-medium sm:text-2xl">
                        Aima Ormoc exists to close the gap between people willing to donate blood and the facilities that need it — through
                        transparent tracking, scheduled blood drives, and direct communication when supply runs short.
                    </p>

                    <ul className="mt-10 grid gap-6 md:grid-cols-3">
                        {AUDIENCES.map((audience) => (
                            <li key={audience.title} className="border-t pt-4">
                                <h3 className="font-heading text-base font-semibold">{audience.title}</h3>
                                <p className="text-muted-foreground mt-1.5 text-sm leading-relaxed">{audience.description}</p>
                            </li>
                        ))}
                    </ul>
                </section>

                <section aria-labelledby="background-title" className="grid gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,2fr)] lg:gap-16">
                    <SectionTitle id="background-title" className="mb-0 text-2xl sm:text-3xl">
                        How it started
                    </SectionTitle>

                    <div className="flex max-w-2xl flex-col gap-4">
                        <p className="text-muted-foreground leading-relaxed">
                            Blood services in Ormoc worked in separate silos, relying on paper logs, informal social media appeals, and unconnected
                            channels when supply ran low.
                        </p>
                        <p className="text-muted-foreground leading-relaxed">
                            Aima Ormoc began as an academic capstone project to design one secure, synchronized system for blood inventory and donor
                            relationships. Donor accounts are created on-site during a facility visit, and public request information is anonymized.
                        </p>
                    </div>
                </section>

                <section aria-labelledby="team-title">
                    <div className="max-w-2xl">
                        <SectionTitle id="team-title" className="mb-0 text-2xl sm:text-3xl">
                            The research team
                        </SectionTitle>
                        <SectionDesc className="mt-2 mb-0">
                            The student researchers who designed and built Aima Ormoc as their capstone project.
                        </SectionDesc>
                    </div>

                    <ul className="mt-8 grid gap-6 md:grid-cols-3">
                        {researcherProfiles.map((researcher) => (
                            <li key={researcher.name} className="border-t pt-4">
                                <h3 className="font-heading text-base font-semibold">{researcher.name}</h3>
                                <p className="text-muted-foreground mt-1 text-sm">{researcher.role}</p>
                            </li>
                        ))}
                    </ul>
                </section>
            </Section>
        </PublicLayout>
    );
}
