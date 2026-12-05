import { Button } from '@/components/ui/button';
import { Card, CardDescription, CardFooter, CardHeader, CardTitle } from '@/components/ui/card';
import { Link } from '@inertiajs/react';
import { ArrowRight, BookOpen, CalendarDays, Hospital } from 'lucide-react';
import { Section, SectionDesc, SectionTitle } from './Section';

export default function DonationGuide() {
    const options = [
        {
            title: 'Join a blood drive',
            description: 'Find an upcoming drive in Ormoc and check the date, venue, and schedule.',
            action: 'Explore blood drives',
            href: route('blood-drives.index'),
            icon: CalendarDays,
        },
        {
            title: 'Visit a blood bank',
            description: 'Check donation hours, contact details, and directions before you visit.',
            action: 'Find a blood bank',
            href: route('facilities.index'),
            icon: Hospital,
        },
        {
            title: 'Prepare to donate',
            description: 'Learn how donation works, what to bring, and how to prepare for your visit.',
            action: 'Read the donation guide',
            href: route('donation-guide'),
            icon: BookOpen,
        },
    ];

    return (
        <Section id="donation-guide" aria-labelledby="donation-guide-title" className="py-16">
            <SectionTitle id="donation-guide-title">How you can help</SectionTitle>
            <SectionDesc>Ready to give blood, or still deciding? Choose your next step.</SectionDesc>
            <div className="mt-10 grid gap-6 sm:mt-12 lg:grid-cols-3">
                {options.map(({ title, description, action, href, icon: Icon }) => (
                    <Card key={title} className="shadow-2xs">
                        <CardHeader className="gap-4">
                            <div className="flex items-center gap-3">
                                <Icon aria-hidden="true" className="text-primary size-6 shrink-0" />
                                <CardTitle role="heading" aria-level={3}>
                                    {title}
                                </CardTitle>
                            </div>
                            <CardDescription>{description}</CardDescription>
                        </CardHeader>
                        <CardFooter className="mt-auto">
                            <Button asChild variant="outline" className="w-full">
                                <Link href={href}>
                                    {action} <ArrowRight aria-hidden="true" data-icon="inline-end" />
                                </Link>
                            </Button>
                        </CardFooter>
                    </Card>
                ))}
            </div>
        </Section>
    );
}
