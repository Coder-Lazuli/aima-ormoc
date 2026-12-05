import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardFooter, CardHeader, CardTitle } from '@/components/ui/card';
import { Empty, EmptyDescription, EmptyHeader, EmptyTitle } from '@/components/ui/empty';
import { requestBloodType } from '@/lib/blood-requests';
import { Link } from '@inertiajs/react';
import { ArrowRight, BadgeCheck, Check, ChevronRight } from 'lucide-react';
import FacilityMark from './FacilityMark';
import { Section, SectionDesc, SectionTitle } from './Section';

export interface RequestProgress {
    reference: string;
    status: string;
    donations_needed: number;
    donations_ongoing: number;
    units_ready: number;
    /** B136: every donation the request asks for, not what is left. */
    donations_total: number;
}

export interface PublicBloodRequest extends RequestProgress {
    blood_type: string;
    rh_factor: string;
    is_emergency: boolean;
    requesting_facility: string;
    requesting_facility_slug: string;
    requesting_facility_accepts_donations: boolean;
    requesting_facility_logo_url: string | null;
    requesting_facility_initials: string | null;
}

export function RequestStatus({ request }: { request: PublicBloodRequest }) {
    return (
        <Badge variant={request.is_emergency ? 'destructive' : 'info'}>
            {request.is_emergency ? 'Emergency' : 'Routine'}
        </Badge>
    );
}

export function RequestCovered({ request }: { request: RequestProgress }) {
    return request.status === 'Pending' && request.donations_needed === 0 && request.donations_ongoing > 0 ? (
        <p className="text-foreground flex items-start gap-2 text-sm font-normal">
            <Check aria-hidden="true" className="mt-0.5 size-4 shrink-0" />
            Currently covered by ongoing donations.
        </p>
    ) : null;
}

export function RequestCards({ requests }: { requests: PublicBloodRequest[] }) {
    return (
        <div className="grid gap-5 md:grid-cols-2 xl:grid-cols-3">
            {requests.map((request) => (
                <Card key={request.reference} className="gap-0 py-0 font-normal shadow-2xs [--card-spacing:--spacing(6)]">
                    <CardHeader
                        className={`bg-linear-to-br py-(--card-spacing) ${
                            request.is_emergency
                                ? 'from-red-100 via-red-50/70 to-transparent dark:from-red-950 dark:via-red-950/30'
                                : 'from-blue-100 via-blue-50/70 to-transparent dark:from-blue-950 dark:via-blue-950/30'
                        }`}
                    >
                        <div className="flex items-center justify-between gap-3">
                            <span className="text-foreground text-xl font-semibold">{requestBloodType(request)}</span>
                            <RequestStatus request={request} />
                        </div>
                    </CardHeader>
                    <CardContent className="flex grow flex-col gap-6 py-(--card-spacing)">
                        <div className="space-y-1">
                            <div className="flex flex-wrap items-center gap-2">
                                {request.requesting_facility_initials && (
                                    <FacilityMark
                                        logoUrl={request.requesting_facility_logo_url}
                                        initials={request.requesting_facility_initials}
                                        className="size-9 text-xs"
                                    />
                                )}
                                <CardTitle role="heading" aria-level={3}>
                                    {request.requesting_facility}
                                </CardTitle>
                                {request.requesting_facility_accepts_donations && (
                                    <Badge variant="secondary">
                                        <BadgeCheck aria-hidden="true" data-icon="inline-start" />
                                        Accepts blood donations
                                    </Badge>
                                )}
                            </div>
                            <p className="text-muted-foreground font-mono text-sm break-all">
                                <span className="sr-only">Request reference: </span>
                                {request.reference}
                            </p>
                        </div>
                        <div>
                            <dl className="flex flex-col gap-3">
                                {[
                                    [request.donations_needed, 'Donations still needed'],
                                    [request.donations_ongoing, 'Donations ongoing'],
                                    [request.units_ready, 'Units ready'],
                                ].map(([value, label]) => (
                                    <div key={label} className="flex items-center gap-4">
                                        <dt className="text-muted-foreground order-last leading-relaxed">{label}</dt>
                                        <dd className="min-w-6 shrink-0 text-base font-semibold tabular-nums">{value}</dd>
                                    </div>
                                ))}
                            </dl>
                            <RequestCovered request={request} />
                        </div>
                    </CardContent>
                    <CardFooter className="pb-(--card-spacing)">
                        <Button className="w-full" asChild>
                            <Link href={route('requests.progress', { reference: request.reference })}>
                                View request <ChevronRight aria-hidden="true" />
                                <span className="sr-only">
                                    {requestBloodType(request)} at {request.requesting_facility}
                                </span>
                            </Link>
                        </Button>
                    </CardFooter>
                </Card>
            ))}
        </div>
    );
}

export default function OpenRequests({ requests }: { requests: PublicBloodRequest[] }) {
    return (
        <Section aria-labelledby="open-requests-title" className="py-16">
            <div className="mb-10 flex flex-wrap items-end justify-between gap-5 sm:mb-12">
                <div>
                    <SectionTitle id="open-requests-title">Find a blood request to support.</SectionTitle>
                    <SectionDesc>See which blood types are needed and check each request’s progress.</SectionDesc>
                </div>
                <Button variant="link" className="text-black dark:text-white" asChild>
                    <Link href={route('requests.index')}>
                        View all requests <ArrowRight aria-hidden="true" />
                    </Link>
                </Button>
            </div>
            {requests.length ? (
                <RequestCards requests={requests} />
            ) : (
                <Empty>
                    <EmptyHeader>
                        <EmptyTitle>No open blood requests right now</EmptyTitle>
                        <EmptyDescription>You can still support the community by donating at a blood bank.</EmptyDescription>
                    </EmptyHeader>
                    <Button variant="outline" asChild>
                        <Link href={route('facilities.index')}>Find a blood bank</Link>
                    </Button>
                </Empty>
            )}
        </Section>
    );
}
