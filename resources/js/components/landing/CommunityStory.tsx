import { Button } from '@/components/ui/button';
import { Link } from '@inertiajs/react';
import { Search } from 'lucide-react';
import { Section, SectionTitle } from './Section';

export default function CommunityStory() {
    return (
        <Section aria-labelledby="community-story-title" className="max-w-none px-0 py-16">
            <div className="bg-primary relative isolate overflow-hidden text-white">
                <img
                    data-welcome-story-image
                    src="/images/landing/community-story-banner.jpg"
                    alt="A healthcare worker attending to a seated patient's arm in a clinic."
                    width={1920}
                    height={720}
                    loading="lazy"
                    decoding="async"
                    className="absolute inset-0 -z-20 h-full w-full object-cover object-left"
                />
                <div className="from-primary via-primary/95 to-primary/50 md:via-primary/85 absolute inset-0 -z-10 bg-linear-to-l md:to-transparent" />
                <div className="mx-auto flex min-h-88 max-w-7xl items-center justify-end p-6 sm:p-12">
                    <div className="flex max-w-lg flex-col items-start gap-5 md:w-1/2">
                        <SectionTitle id="community-story-title">Your blood helps Ormoc patients</SectionTitle>
                        <p className="text-base leading-relaxed">
                            From emergencies to scheduled procedures, local hospitals rely on community donations.
                        </p>
                        <div className="flex flex-wrap gap-3">
                            <Button asChild variant="secondary">
                                <Link href={route('blood-drives.index')}>
                                    Explore blood drives <Search aria-hidden="true" data-icon="inline-end" />
                                </Link>
                            </Button>
                            <Button asChild variant="ghost">
                                <Link href={route('facilities.index')}>Visit a blood bank</Link>
                            </Button>
                        </div>
                    </div>
                </div>
            </div>
        </Section>
    );
}
