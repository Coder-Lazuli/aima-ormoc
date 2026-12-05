import type { PublicBloodDrive } from '@/components/landing/BloodDrives';
import FacilityMark from '@/components/landing/FacilityMark';
import PublicLayout from '@/components/landing/PublicLayout';
import { PageHero, PageTitle, Section } from '@/components/landing/Section';
import ShareLinkDialog from '@/components/landing/ShareLinkDialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { followBrowserLink } from '@/lib/browser-links';
import { Link } from '@inertiajs/react';
import { ArrowRight, ArrowUpRight, Navigation } from 'lucide-react';

type PublicBloodDriveDetail = Omit<PublicBloodDrive, 'phase'> & {
    phase: PublicBloodDrive['phase'] | 'Ended' | 'Cancelled';
};

const phaseVariants = {
    Upcoming: 'info',
    Ongoing: 'success',
    Ended: 'secondary',
    Cancelled: 'destructive',
} as const;

const date = new Intl.DateTimeFormat('en-PH', {
    weekday: 'long',
    day: 'numeric',
    month: 'short',
    year: 'numeric',
    timeZone: 'Asia/Manila',
});
const time = new Intl.DateTimeFormat('en-PH', { hour: 'numeric', minute: '2-digit', timeZone: 'Asia/Manila' });
const postedDate = new Intl.DateTimeFormat('en-PH', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'Asia/Manila' });

export default function BloodDriveDetailPage({ drive, share }: { drive: PublicBloodDriveDetail; share: { publicUrl: string; facebookUrl: string } }) {
    const startsAt = new Date(drive.starts_at);
    const endsAt = new Date(drive.ends_at);
    const sameDay = date.format(startsAt) === date.format(endsAt);
    const unavailable = drive.phase === 'Ended' || drive.phase === 'Cancelled';
    const locationUrl = `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(drive.maps_query)}`;

    return (
        <PublicLayout title={drive.venue_name} description={`Schedule, venue and participating partners for the blood drive at ${drive.venue_name}.`}>
            <PageHero className={drive.banner_url ? 'relative isolate overflow-hidden border-0 bg-slate-950 text-white' : undefined}>
                {drive.banner_url && (
                    <>
                        <img src={drive.banner_url} alt="" className="pointer-events-none absolute inset-0 z-0 h-full w-full object-cover" />
                        <div aria-hidden="true" className="pointer-events-none absolute inset-0 z-10 bg-slate-950/65" />
                    </>
                )}
                <div className={drive.banner_url ? 'relative z-20' : undefined}>
                    <PageTitle className={drive.banner_url ? 'wrap-anywhere text-white' : 'wrap-anywhere'}>{drive.venue_name}</PageTitle>
                    <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
                        <Badge variant={phaseVariants[drive.phase]}>{drive.phase}</Badge>
                        <p className={drive.banner_url ? 'text-sm text-white/85' : 'text-muted-foreground text-sm'}>
                            <FacilityMark
                                logoUrl={drive.host_logo_url}
                                initials={drive.host_initials}
                                className="mr-2 inline-grid size-7 align-middle text-[0.65rem]"
                            />
                            {drive.host_name} <span aria-hidden="true">·</span>{' '}
                            <time dateTime={drive.posted_at} aria-label={`Posted ${postedDate.format(new Date(drive.posted_at))}`}>
                                {postedDate.format(new Date(drive.posted_at))}
                            </time>
                        </p>
                    </div>
                    <div className="mt-4 flex flex-wrap gap-2">
                        <Button asChild variant="outline">
                            <Link
                                onClick={followBrowserLink}
                                href={locationUrl}
                                target="_blank"
                                rel="noopener noreferrer"
                                aria-label={`View location for ${drive.venue_name} (opens in a new tab)`}
                            >
                                <Navigation aria-hidden="true" data-icon="inline-start" /> View Location
                            </Link>
                        </Button>
                        <ShareLinkDialog kind="drive" reference={String(drive.id)} {...share} />
                    </div>
                </div>
            </PageHero>
            <Section className="grid gap-6 lg:grid-cols-3">
                <div className="space-y-6 lg:col-span-2">
                    {unavailable && (
                        <Card className="shadow-2xs">
                            <CardHeader>
                                <CardTitle>
                                    <h2>{drive.phase === 'Cancelled' ? 'This blood drive has been cancelled.' : 'This blood drive has ended.'}</h2>
                                </CardTitle>
                            </CardHeader>
                            <CardContent>
                                <p className="text-muted-foreground mb-4">
                                    These details are kept for reference. Browse current blood drives to find another opportunity to donate.
                                </p>
                                <Button asChild variant="outline">
                                    <Link href={route('blood-drives.index')}>
                                        Find a blood drive <ArrowRight aria-hidden="true" />
                                    </Link>
                                </Button>
                            </CardContent>
                        </Card>
                    )}
                    <Card className="shadow-2xs">
                        <CardHeader>
                            <CardTitle>
                                <h2>Schedule and venue</h2>
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            <dl className="space-y-6">
                                <div>
                                    <dt className="text-muted-foreground mb-2 text-sm">{sameDay ? 'Date and time' : 'Starts'}</dt>
                                    <dd className="font-medium">
                                        <time dateTime={drive.starts_at}>
                                            {date.format(startsAt)} · {time.format(startsAt)}
                                        </time>
                                        {sameDay && <> – {time.format(endsAt)}</>}
                                    </dd>
                                </div>
                                {!sameDay && (
                                    <div>
                                        <dt className="text-muted-foreground mb-2 text-sm">Ends</dt>
                                        <dd className="font-medium">
                                            <time dateTime={drive.ends_at}>
                                                {date.format(endsAt)} · {time.format(endsAt)}
                                            </time>
                                        </dd>
                                    </div>
                                )}
                                <div>
                                    <dt className="sr-only">Time zone</dt>
                                    <dd className="text-muted-foreground text-sm">Philippine time (PHT)</dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground mb-2 text-sm">Address</dt>
                                    <dd className="leading-relaxed wrap-anywhere">
                                        <Link
                                            onClick={followBrowserLink}
                                            href={locationUrl}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            className="focus-visible:ring-ring/50 rounded-sm underline underline-offset-4 focus-visible:ring-[3px] focus-visible:outline-none"
                                        >
                                            {drive.complete_address} <ArrowUpRight aria-hidden="true" className="inline size-4 align-text-bottom" />
                                            <span className="sr-only"> (opens in a new tab)</span>
                                        </Link>
                                    </dd>
                                </div>
                            </dl>
                        </CardContent>
                    </Card>
                    <Card className="shadow-2xs">
                        <CardHeader>
                            <CardTitle>
                                <h2>Host and partners</h2>
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            <dl className="space-y-5">
                                <div>
                                    <dt className="text-muted-foreground mb-2 text-sm">Host facility</dt>
                                    <dd className="wrap-anywhere">{drive.host_name}</dd>
                                </div>
                                {drive.partners.length > 0 && (
                                    <div>
                                        <dt className="text-muted-foreground mb-2 text-sm">Facility partners</dt>
                                        <dd>
                                            <ul className="space-y-2">
                                                {drive.partners.map((partner, index) => (
                                                    <li key={`${partner}-${index}`} className="wrap-anywhere">
                                                        {partner}
                                                    </li>
                                                ))}
                                            </ul>
                                        </dd>
                                    </div>
                                )}
                                {drive.organization_partners.length > 0 && (
                                    <div>
                                        <dt className="text-muted-foreground mb-2 text-sm">Organization partners</dt>
                                        <dd>
                                            <ul className="space-y-2">
                                                {drive.organization_partners.map((partner, index) => (
                                                    <li key={`${partner}-${index}`} className="wrap-anywhere">
                                                        {partner}
                                                    </li>
                                                ))}
                                            </ul>
                                        </dd>
                                    </div>
                                )}
                            </dl>
                        </CardContent>
                    </Card>
                </div>
                <aside aria-label="Prepare to donate">
                    <Card className="shadow-2xs">
                        <CardHeader>
                            <CardTitle>
                                <h2>Prepare to donate</h2>
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-4">
                            <p className="text-muted-foreground leading-relaxed">
                                Read the donation guide before your visit. Staff will confirm whether you can donate during screening.
                            </p>
                            <Button asChild variant="outline">
                                <Link href={route('donation-guide')}>
                                    Donation guide <ArrowRight aria-hidden="true" />
                                </Link>
                            </Button>
                        </CardContent>
                    </Card>
                </aside>
            </Section>
        </PublicLayout>
    );
}
