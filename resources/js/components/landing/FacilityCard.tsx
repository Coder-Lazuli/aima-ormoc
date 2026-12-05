import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardAction, CardContent, CardDescription, CardFooter, CardHeader, CardTitle } from '@/components/ui/card';
import { followBrowserLink, preserveBrowserHref } from '@/lib/browser-links';
import { FACILITY_PHOTOS } from '@/lib/facility-photos';
import { cn } from '@/lib/utils';
import { Link } from '@inertiajs/react';
import { Clock4, MapPin, Phone } from 'lucide-react';
import { useState } from 'react';
import FacilityMark from './FacilityMark';

export interface PublicFacility {
    slug: string;
    name: string;
    logo_url: string | null;
    initials: string;
    kind: string;
    address: string | null;
    maps_query: string;
    hours_today: string;
    phone_number: string | null;
}

export default function FacilityCard({ facility }: { facility: PublicFacility }) {
    const [failedPhoto, setFailedPhoto] = useState<string | null>(null);
    const source = FACILITY_PHOTOS[facility.slug];
    const photo = source !== failedPhoto ? source : undefined;
    const acceptsDonations = facility.kind === 'Blood Bank';
    const directionsUrl = facility.maps_query ? `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(facility.maps_query)}` : null;
    const phoneHref = `tel:${facility.phone_number?.replace(/[^\d+]/g, '') ?? ''}`;

    return (
        <Card className="relative h-full shadow-2xs">
            {/* B99: the facility's mark sits half over the picture's lower edge; the wrapper's margin keeps it clear of the title. */}
            <div className="relative mb-7">
                <img
                    src={photo ?? '/images/landing/blood-bank-placeholder.svg'}
                    alt={photo ? `${facility.name} exterior` : ''}
                    width={640}
                    height={256}
                    loading="lazy"
                    onError={photo ? () => setFailedPhoto(photo) : undefined}
                    className={cn('aspect-5/2 w-full', photo ? 'bg-muted object-cover' : 'bg-linear-to-b from-[#89cfa5] to-[#f7fcf9] object-contain')}
                />
                {photo && (
                    <div
                        aria-hidden="true"
                        className="pointer-events-none absolute inset-0 bg-linear-to-b from-slate-900/20 via-slate-900/5 to-transparent"
                    />
                )}
                <FacilityMark
                    logoUrl={facility.logo_url}
                    initials={facility.initials}
                    className="ring-card absolute bottom-0 left-(--card-spacing) size-14 translate-y-1/2 text-base shadow-sm ring-4"
                />
            </div>
            <CardHeader>
                <CardTitle role="heading" aria-level={3}>
                    {facility.name}
                </CardTitle>
                <CardAction>
                    <Badge variant="secondary">{facility.kind}</Badge>
                </CardAction>
                <CardDescription>{acceptsDonations ? 'Accepts blood donations' : 'Does not collect donations'}</CardDescription>
            </CardHeader>
            <CardContent className="flex grow flex-col gap-4">
                <div className="flex items-start gap-3">
                    <Clock4 className="text-muted-foreground mt-0.5 size-4 shrink-0" aria-hidden="true" />
                    <div className="min-w-0">
                        <p className="text-muted-foreground">{acceptsDonations ? 'Donation hours today' : 'Operating hours today'}</p>
                        <p>{facility.hours_today ?? 'Hours not listed'}</p>
                    </div>
                </div>
                <div className="flex items-start gap-3">
                    <MapPin className="text-muted-foreground mt-0.5 size-4 shrink-0" aria-hidden="true" />
                    <div className="min-w-0">
                        {directionsUrl && facility.address ? (
                            <Link
                                onClick={followBrowserLink}
                                href={directionsUrl}
                                target="_blank"
                                rel="noopener noreferrer"
                                aria-label={`Get directions to ${facility.name}: ${facility.address}`}
                            >
                                <span className="wrap-anywhere underline-offset-4 hover:underline">{facility.address}</span>
                            </Link>
                        ) : (
                            <>
                                <p>{facility.address ?? 'Address not listed'}</p>
                                {directionsUrl && (
                                    <Link
                                        onClick={followBrowserLink}
                                        href={directionsUrl}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        aria-label={`Get directions to ${facility.name}`}
                                    >
                                        Get directions
                                    </Link>
                                )}
                            </>
                        )}
                    </div>
                </div>
                <div className="flex items-start gap-3">
                    <Phone className="text-muted-foreground mt-0.5 size-4 shrink-0" aria-hidden="true" />
                    {facility.phone_number ? (
                        <Link
                            onClick={followBrowserLink}
                            href={phoneHref}
                            ref={preserveBrowserHref(phoneHref)}
                            aria-label={`Call ${facility.name} at ${facility.phone_number}`}
                            className="wrap-anywhere underline-offset-4 hover:underline"
                        >
                            {facility.phone_number}
                        </Link>
                    ) : (
                        <p>Phone not listed</p>
                    )}
                </div>
            </CardContent>
            <CardFooter className="mt-auto">
                <Button asChild variant="secondary" className="w-full">
                    <Link href={route('facilities.show', { slug: facility.slug })} aria-label={`View facility: ${facility.name}`}>
                        View facility
                    </Link>
                </Button>
            </CardFooter>
        </Card>
    );
}
