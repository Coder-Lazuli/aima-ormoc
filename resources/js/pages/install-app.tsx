import PublicLayout from '@/components/landing/PublicLayout';
import { PageHero, PageTitle, Section, SectionDesc } from '@/components/landing/Section';
import { Button } from '@/components/ui/button';
import { Empty, EmptyContent, EmptyDescription, EmptyHeader, EmptyTitle } from '@/components/ui/empty';
import { followBrowserLink } from '@/lib/browser-links';
import { Link } from '@inertiajs/react';

export default function InstallAppPage() {
    return (
        <PublicLayout title="Mobile app availability" description="Current availability of the Aima Ormoc donor mobile app.">
            <PageHero>
                <PageTitle>Aima Ormoc Donor App</PageTitle>
                <SectionDesc>Find donation locations and prepare for your visit through this website.</SectionDesc>
            </PageHero>
            <Section>
                <Empty>
                    <EmptyHeader>
                        <EmptyTitle>App download unavailable</EmptyTitle>
                        <EmptyDescription>
                            No verified app download is available. Installation instructions will be provided when a release is available.
                        </EmptyDescription>
                    </EmptyHeader>
                    <EmptyContent>
                        <Button asChild>
                            <Link href={route('facilities.index')}>Find a donation location</Link>
                        </Button>
                        <Button variant="outline" asChild>
                            <Link href={route('donation-guide')}>Prepare for a visit</Link>
                        </Button>
                    </EmptyContent>
                </Empty>
                <p>Donor accounts are created by facility staff. Staff screening determines eligibility to donate.</p>
                <p>Already have a donor account?</p>
                <Button variant="outline" asChild>
                    <Link onClick={followBrowserLink} href={route('filament.donor.auth.login')}>
                        Donor sign in
                    </Link>
                </Button>
                <Button variant="link" asChild>
                    <Link onClick={followBrowserLink} href={route('account-link.request')}>
                        Forgot your password?
                    </Link>
                </Button>
            </Section>
        </PublicLayout>
    );
}
