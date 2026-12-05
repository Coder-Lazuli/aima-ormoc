import FacilityCard, { type PublicFacility } from '@/components/landing/FacilityCard';
import { Button } from '@/components/ui/button';
import { Empty, EmptyDescription, EmptyHeader, EmptyTitle } from '@/components/ui/empty';
import { Link } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
import { Section, SectionDesc, SectionTitle } from './Section';

export type { PublicFacility } from '@/components/landing/FacilityCard';

export default function Facilities({ facilities }: { facilities: PublicFacility[] }) {
    const orderedFacilities = [
        ...facilities.filter((facility) => facility.kind === 'Blood Bank').slice(0, 2),
        ...facilities.filter((facility) => facility.kind.toLowerCase() === 'blood station').slice(0, 1),
    ];

    return (
        <Section id="facilities" className="py-16">
            <div className="mb-10 flex flex-col items-start gap-6 sm:mb-12 lg:flex-row lg:items-end lg:justify-between">
                <div className="max-w-2xl">
                    <SectionTitle>Explore blood service facilities</SectionTitle>
                    <SectionDesc>
                        Blood banks are blood service facilities (BSFs) that collect, test, and store donated blood for patient care. Find a local
                        blood bank and plan your donation visit.
                    </SectionDesc>
                </div>
                <Button asChild variant="ghost">
                    <Link href={route('facilities.index')}>
                        View all facilities <ArrowRight aria-hidden="true" />
                    </Link>
                </Button>
            </div>
            {orderedFacilities.length === 0 ? (
                <Empty>
                    <EmptyHeader>
                        <EmptyTitle>No facilities listed</EmptyTitle>
                        <EmptyDescription>There are no active facilities in the directory. Check back for donation locations.</EmptyDescription>
                    </EmptyHeader>
                </Empty>
            ) : (
                <div className="grid gap-6 sm:grid-cols-2 lg:grid-cols-3">
                    {orderedFacilities.map((facility) => (
                        <FacilityCard key={facility.slug} facility={facility} />
                    ))}
                </div>
            )}
        </Section>
    );
}
