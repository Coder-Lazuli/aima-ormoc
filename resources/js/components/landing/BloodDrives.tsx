import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardFooter, CardHeader, CardTitle } from '@/components/ui/card';
import { Empty, EmptyDescription, EmptyHeader, EmptyTitle } from '@/components/ui/empty';
import { followBrowserLink } from '@/lib/browser-links';
import { FACILITY_PHOTOS } from '@/lib/facility-photos';
import { cn } from '@/lib/utils';
import { Link } from '@inertiajs/react';
import { ArrowRight, ArrowUpRight, CalendarDays, Clock3 } from 'lucide-react';
import { useEffect, useState } from 'react';
import FacilityMark from './FacilityMark';
import { Section, SectionDesc, SectionTitle } from './Section';

export interface PublicBloodDrive {
    id: number;
    venue_name: string;
    complete_address: string;
    starts_at: string;
    ends_at: string;
    posted_at: string;
    host_name: string;
    host_slug: string;
    host_initials: string;
    host_logo_url: string | null;
    banner_url: string | null;
    partners: string[];
    organization_partners: string[];
    phase: 'Upcoming' | 'Ongoing';
    maps_query: string;
}

const date = new Intl.DateTimeFormat('en-PH', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'Asia/Manila' });
const calendar = new Intl.DateTimeFormat('en-PH', { year: 'numeric', month: 'numeric', day: 'numeric', timeZone: 'Asia/Manila' });
const weekday = new Intl.DateTimeFormat('en-PH', { weekday: 'long', timeZone: 'Asia/Manila' });
const time = new Intl.DateTimeFormat('en-PH', { hour: 'numeric', minute: '2-digit', timeZone: 'Asia/Manila' });
const hourCount = new Intl.NumberFormat('en-PH', { maximumFractionDigits: 1 });

function philippineDay(value: Date): number {
    const { year, month, day } = Object.fromEntries(calendar.formatToParts(value).map(({ type, value }) => [type, value]));

    return Date.UTC(Number(year), Number(month) - 1, Number(day)) / 86_400_000;
}

export function bloodDriveCountdown(drive: Pick<PublicBloodDrive, 'starts_at' | 'ends_at'>, now: Date): string {
    const startsAt = new Date(drive.starts_at);
    if (new Date(drive.ends_at) <= now) {
        return 'Ended';
    }
    if (startsAt <= now) {
        return 'Happening now';
    }

    const days = philippineDay(startsAt) - philippineDay(now);
    if (days > 0) {
        const weeks = days % 7 === 0;
        const count = weeks ? days / 7 : days;

        return `${count} ${weeks ? 'week' : 'day'}${count === 1 ? '' : 's'} to go`;
    }

    const remaining = startsAt.getTime() - now.getTime();
    if (remaining < 3_600_000) {
        return 'Starting soon';
    }

    const hours = Math.ceil(remaining / 3_600_000);

    return `${hours} hour${hours === 1 ? '' : 's'} to go`;
}

export function BloodDriveGrid({
    drives,
    directoryQuery,
}: {
    drives: PublicBloodDrive[];
    directoryQuery?: { search: string; date: string; sort: string; page: number };
}) {
    const [now, setNow] = useState(() => new Date());

    useEffect(() => {
        const refresh = () => setNow(new Date());
        const timer = window.setInterval(refresh, 60_000);
        document.addEventListener('visibilitychange', refresh);

        return () => {
            window.clearInterval(timer);
            document.removeEventListener('visibilitychange', refresh);
        };
    }, []);

    if (drives.length === 0) {
        return (
            <Empty>
                <EmptyHeader>
                    <EmptyTitle>No upcoming blood drives</EmptyTitle>
                    <EmptyDescription>You can check a blood bank's donation hours in the facility directory.</EmptyDescription>
                </EmptyHeader>
                <Button asChild variant="outline" size="lg">
                    <Link href={route('facilities.index')}>
                        Find a blood bank <ArrowRight aria-hidden="true" />
                    </Link>
                </Button>
            </Empty>
        );
    }

    return (
        <ul aria-label="Blood drives" className="grid grid-cols-1 gap-6 md:grid-cols-2 lg:grid-cols-3">
            {drives.map((drive) => {
                const startsAt = new Date(drive.starts_at);
                const endsAt = new Date(drive.ends_at);
                const durationHours = (endsAt.getTime() - startsAt.getTime()) / 3_600_000;
                const sameDay = date.format(startsAt) === date.format(endsAt);
                const photo = drive.banner_url ?? FACILITY_PHOTOS[drive.host_slug];

                return (
                    <li key={drive.id} className="min-w-0 rounded-xl">
                        <Card className="h-full gap-0 py-0 font-normal shadow-2xs [--card-spacing:--spacing(6)]">
                            <CardHeader className="relative isolate min-h-32 overflow-hidden py-(--card-spacing)">
                                {photo && (
                                    <img
                                        src={photo}
                                        alt=""
                                        width={640}
                                        height={256}
                                        loading="lazy"
                                        className={cn(
                                            'pointer-events-none absolute inset-0 -z-20 h-full w-full object-cover',
                                            !drive.banner_url && 'grayscale',
                                        )}
                                    />
                                )}
                                <div
                                    aria-hidden="true"
                                    className={cn(
                                        'pointer-events-none absolute inset-0 -z-10 bg-linear-to-b',
                                        drive.phase === 'Ongoing'
                                            ? 'to-card/95 from-green-100/85 via-green-100/90 dark:from-green-950/85 dark:via-green-950/90'
                                            : 'to-card/90 from-blue-100/85 via-blue-100/90 dark:from-blue-950/85 dark:via-blue-950/90',
                                    )}
                                />
                                <div className="mb-8 flex items-start justify-between gap-4">
                                    <p className="text-muted-foreground flex items-center gap-2 text-sm">{bloodDriveCountdown(drive, now)}</p>
                                    <Badge variant={drive.phase === 'Ongoing' ? 'success' : 'info'}>{drive.phase}</Badge>
                                </div>
                                <div className="flex min-w-0 items-center gap-3">
                                    <FacilityMark logoUrl={drive.host_logo_url} initials={drive.host_initials} className="size-14 text-base" />
                                    <div className="min-w-0">
                                        <CardTitle title={drive.venue_name} className="truncate">
                                            {drive.venue_name}
                                        </CardTitle>
                                        <p className="text-muted-foreground mt-1 truncate text-sm">{drive.host_name}</p>
                                    </div>
                                </div>
                            </CardHeader>
                            <CardContent className="grow py-(--card-spacing) text-sm">
                                <dl className="flex flex-col gap-4">
                                    <div className="flex gap-3">
                                        <CalendarDays aria-hidden="true" className="text-muted-foreground mt-0.5 size-4 shrink-0" />
                                        <div>
                                            <dt className="sr-only">Date</dt>
                                            <dd className="font-semibold">
                                                <time dateTime={drive.starts_at}>{date.format(startsAt)}</time>
                                                {!sameDay && (
                                                    <>
                                                        {' '}
                                                        – <time dateTime={drive.ends_at}>{date.format(endsAt)}</time>
                                                    </>
                                                )}
                                            </dd>
                                            <dd className="text-muted-foreground mt-1">{weekday.format(startsAt)}</dd>
                                        </div>
                                    </div>
                                    <div className="flex gap-3">
                                        <Clock3 aria-hidden="true" className="text-muted-foreground mt-0.5 size-4 shrink-0" />
                                        <div>
                                            <dt className="sr-only">Time</dt>
                                            <dd>
                                                {time.format(startsAt)} – {time.format(endsAt)}
                                            </dd>
                                            <dd className="text-muted-foreground mt-1">
                                                {hourCount.format(durationHours)} hour{durationHours === 1 ? '' : 's'}
                                            </dd>
                                        </div>
                                    </div>
                                    <div className="flex gap-3">
                                        <ArrowUpRight aria-hidden="true" className="text-muted-foreground mt-0.5 size-4 shrink-0" />
                                        <div className="min-w-0 flex-1">
                                            <dt className="sr-only">Address</dt>
                                            <dd>
                                                <Link
                                                    onClick={followBrowserLink}
                                                    href={`https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(drive.maps_query)}`}
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    className="wrap-anywhere underline-offset-4 hover:underline"
                                                >
                                                    {drive.complete_address}
                                                    <span className="sr-only"> (opens in a new tab)</span>
                                                </Link>
                                            </dd>
                                        </div>
                                    </div>
                                </dl>
                            </CardContent>
                            <CardFooter className="pb-(--card-spacing)">
                                <Button asChild variant="secondary" className="w-full">
                                    <Link
                                        href={route('blood-drives.show', { drive: drive.id, ...directoryQuery })}
                                        aria-label={`View details for ${drive.venue_name}`}
                                    >
                                        View details
                                    </Link>
                                </Button>
                            </CardFooter>
                        </Card>
                    </li>
                );
            })}
        </ul>
    );
}

export default function BloodDrives({ drives }: { drives: PublicBloodDrive[] }) {
    return (
        <Section id="blood-drives" aria-labelledby="blood-drives-title" className="py-16">
            <div className="mb-10 flex flex-col items-start gap-6 sm:mb-12 lg:flex-row lg:items-end lg:justify-between">
                <div className="max-w-2xl">
                    <SectionTitle id="blood-drives-title">You can also give at a local blood drive.</SectionTitle>
                    <SectionDesc>Check upcoming dates and venues for another opportunity to donate.</SectionDesc>
                </div>
                <Button asChild variant="ghost">
                    <Link href={route('blood-drives.index')} className="cursor-pointer">
                        View all blood drives <ArrowRight aria-hidden="true" />
                    </Link>
                </Button>
            </div>
            <BloodDriveGrid drives={drives.slice(0, 3)} />
        </Section>
    );
}
