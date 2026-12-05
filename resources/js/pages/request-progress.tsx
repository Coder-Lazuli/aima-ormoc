import FacilityMark from '@/components/landing/FacilityMark';
import { type PublicBloodRequest, type RequestProgress, RequestStatus } from '@/components/landing/OpenRequests';
import PublicLayout from '@/components/landing/PublicLayout';
import { Section } from '@/components/landing/Section';
import ShareLinkDialog from '@/components/landing/ShareLinkDialog';
import { Accordion, AccordionContent, AccordionItem, AccordionTrigger } from '@/components/ui/accordion';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardAction, CardContent, CardDescription, CardFooter, CardHeader, CardTitle } from '@/components/ui/card';
import { Empty, EmptyDescription, EmptyHeader, EmptyTitle } from '@/components/ui/empty';
import { Popover, PopoverContent, PopoverHeader, PopoverTitle, PopoverTrigger } from '@/components/ui/popover';
import { Separator } from '@/components/ui/separator';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { requestBloodType } from '@/lib/blood-requests';
import { followBrowserLink, preserveBrowserHref } from '@/lib/browser-links';
import { Link } from '@inertiajs/react';
import { ArrowRight, ArrowUpRight, Copy, Info, Mail, Phone } from 'lucide-react';
import { toast } from 'sonner';

const statusVariants: Record<string, 'warning' | 'info' | 'success' | 'destructive'> = {
    Pending: 'warning',
    'Units assigned': 'info',
    'Units on site': 'success',
    Done: 'success',
    Cancelled: 'destructive',
};

interface Props {
    request: RequestProgress;
    qr: string;
    /** R5.5: the link that shares this card, or null once the request is done or cancelled. */
    shareUrl: string | null;
    details: PublicBloodRequest | null;
    donationSites: {
        slug: string;
        name: string;
        address: string | null;
        maps_query: string;
        contacts: { kind: string; value: string }[];
        donation_days_and_hrs: { day: string; is_24h: boolean; open: string | null; close: string | null }[];
    }[];
}

function formatDonationTime(time: string): string {
    const [hour, minute] = time.split(':');
    const hours = Number(hour);

    return `${hours % 12 || 12}:${minute} ${hours >= 12 ? 'PM' : 'AM'}`;
}

/** Public aggregate progress only; individual donation outcomes remain private. */
export default function RequestProgressPage({ request, qr, shareUrl, details, donationSites }: Props) {
    const covered = request.donations_needed === 0;
    const needsDonations = request.status === 'Pending' && !covered;
    const orderedSites = [...donationSites].sort(
        (a, b) => Number(b.slug === details?.requesting_facility_slug) - Number(a.slug === details?.requesting_facility_slug),
    );
    const requestingSite = orderedSites.find((site) => site.slug === details?.requesting_facility_slug);
    const publicUrl = shareUrl ? new URL(shareUrl).searchParams.get('u') : null;
    const share = shareUrl && publicUrl ? { publicUrl, facebookUrl: shareUrl } : null;
    const figures = [
        { label: 'Donations still needed', value: request.donations_needed },
        { label: 'Total donations needed', value: request.donations_total },
        { label: 'Donations in progress', value: request.donations_ongoing },
        { label: 'Units ready on site', value: request.units_ready },
    ];
    const summary =
        request.status !== 'Pending'
            ? 'This request is no longer open for donations.'
            : covered
              ? request.donations_ongoing > 0
                  ? 'Ongoing donations currently cover the remaining need. This number can change.'
                  : 'No further donations are currently needed for this request.'
              : `This request still needs ${request.donations_needed} more donation${request.donations_needed === 1 ? '' : 's'}.`;

    return (
        <PublicLayout
            title="Request progress"
            description="Check the current donation progress for a specific blood request, by its reference number."
        >
            <Section className="py-8 sm:py-12">
                <div className="flex flex-col gap-8">
                    <header className="flex flex-col items-start gap-4">
                        <div className="flex flex-wrap items-center gap-3">
                            <h1 className="font-heading text-3xl font-medium tracking-tight text-balance sm:text-4xl">
                                {details ? `${requestBloodType(details)} blood request` : 'Donation progress'}
                            </h1>
                            <Badge variant={statusVariants[request.status] ?? 'secondary'}>{request.status}</Badge>
                            {details && <RequestStatus request={details} />}
                        </div>
                        {details && (
                            <p className="text-muted-foreground flex items-center gap-2 text-sm">
                                {details.requesting_facility_initials && (
                                    <FacilityMark
                                        logoUrl={details.requesting_facility_logo_url}
                                        initials={details.requesting_facility_initials}
                                        className="size-8 text-[0.7rem]"
                                    />
                                )}
                                <span>
                                    Requested by{' '}
                                    <Link
                                        href={route('facilities.show', { slug: details.requesting_facility_slug })}
                                        className="text-foreground underline-offset-4 hover:underline"
                                    >
                                        {details.requesting_facility}
                                    </Link>
                                </span>
                            </p>
                        )}
                        {(requestingSite || share) && (
                            <div className="flex flex-wrap gap-2">
                                {requestingSite && <DonationSiteActions site={requestingSite} />}
                                {share && <ShareLinkDialog kind="request" reference={request.reference} {...share} />}
                            </div>
                        )}
                    </header>

                    <div className="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_22rem] lg:gap-8">
                        <div className="flex min-w-0 flex-col gap-6">
                            <Card aria-labelledby="request-progress-title" className="shadow-2xs">
                                <CardHeader>
                                    <CardTitle id="request-progress-title" role="heading" aria-level={2}>
                                        Current need
                                    </CardTitle>
                                    <CardAction>
                                        <Popover>
                                            <PopoverTrigger asChild>
                                                <Button variant="ghost" size="icon" aria-label="About these numbers">
                                                    <Info aria-hidden="true" />
                                                </Button>
                                            </PopoverTrigger>
                                            <PopoverContent align="end" aria-labelledby="request-counts-title">
                                                <PopoverHeader>
                                                    <PopoverTitle id="request-counts-title">About these numbers</PopoverTitle>
                                                </PopoverHeader>
                                                <dl className="flex flex-col gap-4 text-sm">
                                                    <div>
                                                        <dt className="font-medium">Still needed</dt>
                                                        <dd className="text-muted-foreground">
                                                            More donations needed after counting visits already underway. This number can change.
                                                        </dd>
                                                    </div>
                                                    <div>
                                                        <dt className="font-medium">Total donations needed</dt>
                                                        <dd className="text-muted-foreground">
                                                            Every donation the request asks for, whether or not it has been given. It changes only if
                                                            the facility changes the request.
                                                        </dd>
                                                    </div>
                                                    <div>
                                                        <dt className="font-medium">Donations ongoing</dt>
                                                        <dd className="text-muted-foreground">
                                                            Donor visits underway. A visit may end without a donation.
                                                        </dd>
                                                    </div>
                                                    <div>
                                                        <dt className="font-medium">Units ready</dt>
                                                        <dd className="text-muted-foreground">Blood units on site for this request.</dd>
                                                    </div>
                                                </dl>
                                                <p className="text-muted-foreground text-sm">These totals cover the whole request.</p>
                                            </PopoverContent>
                                        </Popover>
                                    </CardAction>
                                    <p className="col-span-full text-lg leading-relaxed">{summary}</p>
                                </CardHeader>
                                <CardContent>
                                    <dl className="grid gap-5 sm:grid-cols-2" aria-label="Request totals">
                                        {figures.map((figure) => (
                                            <div key={figure.label} className="flex items-center justify-between gap-3 sm:flex-col sm:items-start">
                                                <dt className="text-muted-foreground text-sm">{figure.label}</dt>
                                                <dd className="text-3xl font-semibold tabular-nums">{figure.value}</dd>
                                            </div>
                                        ))}
                                    </dl>
                                </CardContent>
                            </Card>

                            <DonationLocations donationSites={orderedSites} details={details} needsDonations={needsDonations} />
                        </div>

                        <aside aria-label="Request reference and donation guide" className="flex min-w-0 flex-col gap-6">
                            <RequestReference reference={request.reference} qr={qr} />
                            <Card aria-labelledby="donation-guide-title" className="shadow-2xs">
                                <CardHeader>
                                    <CardTitle id="donation-guide-title" role="heading" aria-level={2}>
                                        How donating works
                                    </CardTitle>
                                </CardHeader>
                                <CardContent>
                                    <ol className="marker:text-muted-foreground flex list-decimal flex-col gap-4 pl-5">
                                        <li className="pl-1">
                                            <p className="font-medium">Prepare for your visit</p>
                                            <p className="text-muted-foreground">
                                                Check donation hours, bring a photo ID, and arrive rested, fed and hydrated.
                                            </p>
                                        </li>
                                        <li className="pl-1">
                                            <p className="font-medium">Show the request reference</p>
                                            <p className="text-muted-foreground">Show staff the QR code or reference above when you arrive.</p>
                                        </li>
                                        <li className="pl-1">
                                            <p className="font-medium">Complete staff screening</p>
                                            <p className="text-muted-foreground">
                                                Staff assess whether you can donate and guide you through the next steps.
                                            </p>
                                        </li>
                                    </ol>
                                </CardContent>
                                <CardFooter>
                                    <Button asChild variant="secondary">
                                        <Link href={route('donation-guide')}>
                                            Read the donation guide <ArrowRight aria-hidden="true" data-icon="inline-end" />
                                        </Link>
                                    </Button>
                                </CardFooter>
                            </Card>
                        </aside>
                    </div>
                </div>
            </Section>
        </PublicLayout>
    );
}

function DonationSiteActions({ site }: { site: Props['donationSites'][number] }) {
    return (
        <>
            {site.maps_query && (
                <Button variant="secondary" asChild>
                    <Link
                        onClick={followBrowserLink}
                        href={`https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(site.maps_query)}`}
                        target="_blank"
                        rel="noopener noreferrer"
                    >
                        View location <ArrowUpRight aria-hidden="true" data-icon="inline-end" />
                        <span className="sr-only">(opens in a new tab)</span>
                    </Link>
                </Button>
            )}
            <Button variant="outline" asChild>
                <Link href={route('facilities.show', { slug: site.slug })}>Blood bank details</Link>
            </Button>
        </>
    );
}

function DonationLocations({ donationSites, details, needsDonations }: Pick<Props, 'donationSites' | 'details'> & { needsDonations: boolean }) {
    return (
        <Card aria-labelledby="donation-locations-title" className="shadow-2xs">
            <CardHeader>
                <CardTitle id="donation-locations-title" role="heading" aria-level={2}>
                    {needsDonations ? 'Suggested donation locations' : 'General donation opportunities'}
                </CardTitle>
                <CardDescription>
                    Contact a blood bank before travelling. Staff confirm the current need and your suitability at intake.
                </CardDescription>
            </CardHeader>
            <CardContent className="flex flex-col gap-5">
                {details && !details.requesting_facility_accepts_donations && (
                    <Alert role="note" className="border-info-border bg-info text-info-foreground">
                        <Info aria-hidden="true" />
                        <AlertTitle>Donate at a blood bank</AlertTitle>
                        <AlertDescription className="text-info-foreground">
                            The requesting facility is a blood station. It administers this request; donations are collected at active blood banks.
                        </AlertDescription>
                    </Alert>
                )}
                {donationSites.length ? (
                    <Accordion type="single" collapsible defaultValue={donationSites[0].slug}>
                        {donationSites.map((site) => (
                            <AccordionItem key={site.slug} value={site.slug}>
                                <AccordionTrigger>
                                    <span className="flex min-w-0 flex-col gap-1 text-left">
                                        <span className="wrap-anywhere">{site.name}</span>
                                        <span className="text-muted-foreground font-normal wrap-anywhere">
                                            {site.address ?? 'Address unavailable'}
                                        </span>
                                    </span>
                                </AccordionTrigger>
                                <AccordionContent className="h-auto [&_a]:no-underline">
                                    <div className="flex flex-col gap-4">
                                        <div className="flex min-w-0 flex-col gap-2">
                                            <h3 className="font-semibold">Donation hours</h3>
                                            {site.donation_days_and_hrs.length ? (
                                                <Table aria-label={`Donation hours for ${site.name}`}>
                                                    <TableHeader>
                                                        <TableRow>
                                                            <TableHead scope="col" className="text-muted-foreground h-8 px-0">
                                                                Day
                                                            </TableHead>
                                                            <TableHead scope="col" className="text-muted-foreground h-8 px-0 text-right">
                                                                Hours
                                                            </TableHead>
                                                        </TableRow>
                                                    </TableHeader>
                                                    <TableBody>
                                                        {site.donation_days_and_hrs.map((hours, index) => (
                                                            <TableRow key={`${hours.day}-${index}`}>
                                                                <TableHead scope="row" className="h-9 px-0 font-normal">
                                                                    {hours.day}
                                                                </TableHead>
                                                                <TableCell className="py-2 pr-0 pl-3 text-right whitespace-normal tabular-nums">
                                                                    {hours.is_24h
                                                                        ? 'Open 24 hours'
                                                                        : hours.open && hours.close
                                                                          ? `${formatDonationTime(hours.open)}–${formatDonationTime(hours.close)}`
                                                                          : 'Check with the blood bank'}
                                                                </TableCell>
                                                            </TableRow>
                                                        ))}
                                                    </TableBody>
                                                </Table>
                                            ) : (
                                                <p className="text-muted-foreground">
                                                    Donation hours unavailable. Check with the blood bank before travelling.
                                                </p>
                                            )}
                                        </div>
                                        <Separator />
                                        <div className="flex min-w-0 flex-col items-start gap-4">
                                            <div className="flex w-full min-w-0 flex-col gap-2">
                                                <h3 className="font-semibold">Contact</h3>
                                                <div className="text-muted-foreground flex flex-col gap-1 wrap-anywhere">
                                                    {site.contacts.length
                                                        ? site.contacts.map((contact) => {
                                                              const href =
                                                                  contact.kind === 'PHONE_NUMBER'
                                                                      ? `tel:${contact.value}`
                                                                      : contact.kind === 'EMAIL'
                                                                        ? `mailto:${contact.value}`
                                                                        : null;
                                                              const ContactIcon = contact.kind === 'PHONE_NUMBER' ? Phone : Mail;
                                                              return href ? (
                                                                  <Link
                                                                      key={contact.value}
                                                                      href={href}
                                                                      ref={preserveBrowserHref(href)}
                                                                      onClick={followBrowserLink}
                                                                      className="text-foreground hover:text-primary flex items-center gap-2 rounded-sm py-1 transition-colors"
                                                                  >
                                                                      <ContactIcon
                                                                          aria-hidden="true"
                                                                          className="text-muted-foreground size-4 shrink-0"
                                                                      />
                                                                      <span className="min-w-0 wrap-anywhere">{contact.value}</span>
                                                                  </Link>
                                                              ) : (
                                                                  <span key={contact.value}>{contact.value}</span>
                                                              );
                                                          })
                                                        : 'Public contact details unavailable'}
                                                </div>
                                            </div>
                                            {site.slug !== details?.requesting_facility_slug && (
                                                <div className="flex flex-wrap gap-2">
                                                    <DonationSiteActions site={site} />
                                                </div>
                                            )}
                                        </div>
                                    </div>
                                </AccordionContent>
                            </AccordionItem>
                        ))}
                    </Accordion>
                ) : (
                    <Empty>
                        <EmptyHeader>
                            <EmptyTitle>No donation locations listed</EmptyTitle>
                            <EmptyDescription>No donation locations are listed right now. Check again before travelling.</EmptyDescription>
                        </EmptyHeader>
                    </Empty>
                )}
                <p className="text-muted-foreground text-sm leading-relaxed">
                    Staff may redirect donations. Check the latest progress before travelling.
                </p>
            </CardContent>
        </Card>
    );
}

function RequestReference({ reference, qr }: { reference: string; qr: string }) {
    return (
        <Card aria-labelledby="request-reference-title" className="shadow-2xs">
            <CardHeader>
                <CardTitle id="request-reference-title" role="heading" aria-level={2}>
                    At the blood bank
                </CardTitle>
                <CardDescription>Show staff this code when you arrive. It contains only the request reference.</CardDescription>
            </CardHeader>
            <CardContent className="flex flex-col items-center gap-4">
                <div role="img" aria-label="Request reference QR code" className="w-full max-w-56 rounded-xl bg-white p-3">
                    <div dangerouslySetInnerHTML={{ __html: qr }} />
                </div>
                <p className="w-full text-center font-mono text-sm break-all select-all">{reference}</p>
            </CardContent>
            <CardFooter className="flex-col items-stretch gap-2">
                <Button
                    variant="outline"
                    onClick={async () => {
                        try {
                            await navigator.clipboard.writeText(reference);
                            toast.success('Reference copied.');
                        } catch {
                            toast.error("Couldn't copy. Select the reference to copy it.");
                        }
                    }}
                >
                    <Copy aria-hidden="true" data-icon="inline-start" /> Copy reference
                </Button>
            </CardFooter>
        </Card>
    );
}
