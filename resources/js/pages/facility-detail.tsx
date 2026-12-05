import DonationNeeds, { type ScarcityGroup } from '@/components/landing/DonationNeeds';
import FacilityMark from '@/components/landing/FacilityMark';
import PublicLayout from '@/components/landing/PublicLayout';
import { PageTitle, SHELL_WIDTH } from '@/components/landing/Section';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardFooter, CardHeader, CardTitle } from '@/components/ui/card';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { followBrowserLink, preserveBrowserHref } from '@/lib/browser-links';
import { FACILITY_PHOTOS } from '@/lib/facility-photos';
import { cn } from '@/lib/utils';
import { Link } from '@inertiajs/react';
import { ArrowRight, HeartHandshake, Mail, MapPin, Phone } from 'lucide-react';
import { useState } from 'react';

interface OpeningHours {
    day: string;
    is_24h: boolean;
    open: string | null;
    close: string | null;
}

interface FacilityDetail {
    slug: string;
    name: string;
    logo_url: string | null;
    initials: string;
    kind: string;
    address: string | null;
    work_days_and_hrs: OpeningHours[];
    donation_days_and_hrs: OpeningHours[];
    maps_query: string;
    contacts: { kind: 'EMAIL' | 'PHONE_NUMBER'; value: string }[];
    scarcity_groups: ScarcityGroup[];
}

interface Props {
    facility: FacilityDetail;
}

/** "08:00:00" as "8:00 AM". A 24-hour row has no times and is not passed here. */
function clock(hhmm: string): string {
    const [h = '0', m = '00'] = hhmm.split(':');
    const hour = Number(h);
    const suffix = hour >= 12 ? 'PM' : 'AM';
    const twelve = hour % 12 === 0 ? 12 : hour % 12;

    return `${twelve}:${m} ${suffix}`;
}

/** Public scarcity wording and critical status remain entirely server-owned. */
export default function FacilityDetailPage({ facility }: Props) {
    const [failedPhoto, setFailedPhoto] = useState<string | null>(null);
    const photo = FACILITY_PHOTOS[facility.slug];
    const showPhoto = !!photo && failedPhoto !== photo;
    const directionsUrl = facility.maps_query ? `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(facility.maps_query)}` : null;
    const isBloodStation = facility.kind === 'Blood Station';
    const schedules = [
        ...(!isBloodStation || facility.donation_days_and_hrs.length > 0
            ? [{ title: 'Donation hours', empty: 'Donation hours not listed', rows: facility.donation_days_and_hrs }]
            : []),
        { title: 'Operating hours', empty: 'Operating hours not listed', rows: facility.work_days_and_hrs },
    ];

    return (
        <PublicLayout title={facility.name} description={`Donation needs, address and hours for ${facility.name} in Ormoc City.`}>
            <section aria-labelledby="facility-name" className="bg-background relative isolate overflow-hidden border-b">
                <img
                    key={photo ?? facility.slug}
                    src={showPhoto ? photo : '/images/landing/blood-bank-placeholder.svg'}
                    alt={showPhoto ? `${facility.name} exterior` : ''}
                    width={1600}
                    height={640}
                    fetchPriority="high"
                    onError={() => {
                        if (showPhoto) {
                            setFailedPhoto(photo);
                        }
                    }}
                    className={cn('absolute inset-0 -z-20 size-full object-right', showPhoto ? 'object-cover' : 'object-contain')}
                />
                <div
                    aria-hidden="true"
                    className="from-background via-background/95 to-background/60 md:via-background/90 md:to-background/10 pointer-events-none absolute inset-0 -z-10 bg-linear-to-r via-70% md:via-45%"
                />
                <div aria-hidden="true" className="bg-primary/5 pointer-events-none absolute inset-0 -z-10" />
                <header className={cn(SHELL_WIDTH, 'flex min-h-80 items-center py-14 sm:min-h-88 sm:py-16')}>
                    <div className="flex max-w-2xl min-w-0 flex-col items-start gap-6">
                        <div className="flex flex-col items-start gap-3">
                            <div className="flex items-center gap-3">
                                <FacilityMark logoUrl={facility.logo_url} initials={facility.initials} className="size-16 text-xl shadow-sm" />
                                <Badge variant="info">{facility.kind}</Badge>
                            </div>
                            <PageTitle id="facility-name" className="mb-0 text-balance wrap-anywhere">
                                {facility.name}
                            </PageTitle>
                        </div>
                        <div className="flex flex-col gap-2.5">
                            <p className="flex items-start gap-2.5">
                                <MapPin className="text-muted-foreground mt-0.5 size-4 shrink-0" aria-hidden="true" />
                                {directionsUrl && facility.address ? (
                                    <Link
                                        onClick={followBrowserLink}
                                        href={directionsUrl}
                                        target="_blank"
                                        rel="noreferrer noopener"
                                        className="focus-visible:ring-ring/50 rounded-sm wrap-anywhere underline-offset-4 hover:underline focus-visible:ring-[3px] focus-visible:outline-none"
                                    >
                                        {facility.address}
                                        <span className="sr-only"> — get directions to {facility.name} (opens in a new tab)</span>
                                    </Link>
                                ) : (
                                    <span className="wrap-anywhere">{facility.address ?? 'Address not listed'}</span>
                                )}
                            </p>
                            {facility.contacts.length > 0 ? (
                                <div className="flex flex-wrap gap-x-6 gap-y-2 text-sm">
                                    {facility.contacts.map((contact) => {
                                        const isPhone = contact.kind === 'PHONE_NUMBER';
                                        const contactHref = `${isPhone ? 'tel:' : 'mailto:'}${contact.value}`;
                                        const ContactIcon = isPhone ? Phone : Mail;

                                        return (
                                            <Link
                                                key={`${contact.kind}:${contact.value}`}
                                                onClick={followBrowserLink}
                                                href={contactHref}
                                                ref={preserveBrowserHref(contactHref)}
                                                aria-label={`${isPhone ? 'Call' : 'Email'} ${contact.value}`}
                                                className="text-foreground/80 hover:text-foreground focus-visible:ring-ring/50 inline-flex min-w-0 items-start gap-2 rounded-sm underline-offset-4 hover:underline focus-visible:ring-[3px] focus-visible:outline-none"
                                            >
                                                <ContactIcon className="text-muted-foreground mt-0.5 size-4 shrink-0" aria-hidden="true" />
                                                <span className="wrap-anywhere">{contact.value}</span>
                                            </Link>
                                        );
                                    })}
                                </div>
                            ) : (
                                <p className="text-muted-foreground text-sm">
                                    Public contact details unavailable.{' '}
                                    <Link href={route('facilities.index')} className="underline underline-offset-4">
                                        Check another facility
                                    </Link>{' '}
                                    before planning a visit.
                                </p>
                            )}
                        </div>
                    </div>
                </header>
            </section>

            <div className={cn(SHELL_WIDTH, 'flex flex-col gap-8 pt-6 pb-16 sm:gap-10 sm:pt-8 sm:pb-20')}>
                <DonationNeeds groups={facility.scarcity_groups} />

                <section aria-labelledby="facility-visit-title" className="min-w-0">
                    <Card className="shadow-2xs">
                        <CardHeader>
                            <CardTitle id="facility-visit-title" role="heading" aria-level={2}>
                                Plan your visit
                            </CardTitle>
                            <CardDescription>Check the published hours before travelling.</CardDescription>
                        </CardHeader>
                        <CardContent className="flex flex-col gap-6">
                            {isBloodStation && facility.donation_days_and_hrs.length === 0 && (
                                <Alert role="note" className="border-info-border bg-info text-info-foreground">
                                    <HeartHandshake />
                                    <AlertTitle>Blood station</AlertTitle>
                                    <AlertDescription className="text-info-foreground">
                                        This facility does not collect blood donations.
                                    </AlertDescription>
                                </Alert>
                            )}
                            {schedules.map(({ title, empty, rows }) => (
                                <div key={title} className="flex flex-col gap-3">
                                    <h3 className="text-sm font-semibold">{title}</h3>
                                    {rows.length === 0 ? (
                                        <p className="text-muted-foreground text-sm">{empty}</p>
                                    ) : (
                                        <Table aria-label={title} className="text-foreground">
                                            <TableHeader>
                                                <TableRow>
                                                    <TableHead scope="col" className="text-muted-foreground h-9 px-0 font-normal">
                                                        Day
                                                    </TableHead>
                                                    <TableHead scope="col" className="text-muted-foreground h-9 px-0 text-right font-normal">
                                                        Hours
                                                    </TableHead>
                                                </TableRow>
                                            </TableHeader>
                                            <TableBody>
                                                {rows.map((row) => (
                                                    <TableRow key={row.day}>
                                                        <TableHead scope="row" className="h-auto px-0 py-2.5 font-normal">
                                                            {row.day}
                                                        </TableHead>
                                                        <TableCell className="px-0 py-2.5 text-right tabular-nums">
                                                            {row.is_24h
                                                                ? 'Open 24 hours'
                                                                : row.open && row.close
                                                                  ? `${clock(row.open)}–${clock(row.close)}`
                                                                  : 'Hours not listed'}
                                                        </TableCell>
                                                    </TableRow>
                                                ))}
                                            </TableBody>
                                        </Table>
                                    )}
                                </div>
                            ))}
                        </CardContent>
                    </Card>
                </section>

                <section aria-labelledby="facility-guide-title">
                    <Card className="relative isolate min-h-64 justify-center gap-6 overflow-hidden border-0 py-10 text-white shadow-2xs sm:min-h-72 sm:py-14">
                        <div
                            aria-hidden="true"
                            className="from-primary via-primary/90 to-primary/20 pointer-events-none absolute inset-0 -z-10 bg-linear-to-r"
                        />
                        <CardHeader className="max-w-2xl gap-3">
                            <CardTitle id="facility-guide-title" role="heading" aria-level={2} className="text-2xl text-white sm:text-3xl">
                                Getting ready to donate?
                            </CardTitle>
                            <CardDescription className="text-base text-white/90">
                                Learn how to prepare and what to expect during your visit.
                            </CardDescription>
                        </CardHeader>
                        <CardFooter>
                            <Button asChild variant="secondary">
                                <Link href={route('donation-guide')}>
                                    View donation guide
                                    <ArrowRight data-icon="inline-end" />
                                </Link>
                            </Button>
                        </CardFooter>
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
            </div>
        </PublicLayout>
    );
}
