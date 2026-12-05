/** THROWAWAY: public React option A. Shared request capabilities; each surface keeps its native design. */
import BloodDrives from '@/components/landing/BloodDrives';
import BloodNeeds from '@/components/landing/BloodNeeds';
import DonationGuide from '@/components/landing/DonationGuide';
import Facilities from '@/components/landing/Facilities';
import Hero from '@/components/landing/Hero';
import PublicLayout from '@/components/landing/PublicLayout';
import { SHELL_WIDTH } from '@/components/landing/Section';
import { Accordion, AccordionContent, AccordionItem, AccordionTrigger } from '@/components/ui/accordion';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardFooter, CardHeader, CardTitle } from '@/components/ui/card';
import { Empty, EmptyDescription, EmptyHeader, EmptyTitle } from '@/components/ui/empty';
import { Input } from '@/components/ui/input';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { router, usePage } from '@inertiajs/react';
import { ArrowLeft, ArrowRight, Check, Copy, Droplet, ExternalLink, Info, MapPin, Moon, QrCode, Search, Sun } from 'lucide-react';
import { useState } from 'react';

const requests = [
    { reference: 'DEMO-001', type: 'O+', facility: 'Sample Ormoc Blood Bank', kind: 'Blood bank', emergency: true, needed: 4, ongoing: 2, ready: 1 },
    {
        reference: 'DEMO-002',
        type: 'A−',
        facility: 'Sample District Blood Station',
        kind: 'Blood station',
        emergency: true,
        needed: 2,
        ongoing: 1,
        ready: 0,
    },
    {
        reference: 'DEMO-003',
        type: 'B+',
        facility: 'Sample Community Blood Bank',
        kind: 'Blood bank',
        emergency: false,
        needed: 3,
        ongoing: 0,
        ready: 2,
    },
    {
        reference: 'DEMO-004',
        type: 'AB+',
        facility: 'Sample Ormoc Blood Bank',
        kind: 'Blood bank',
        emergency: false,
        needed: 0,
        ongoing: 2,
        ready: 1,
    },
    {
        reference: 'DEMO-005',
        type: 'O−',
        facility: 'Sample District Blood Station',
        kind: 'Blood station',
        emergency: false,
        needed: 1,
        ongoing: 1,
        ready: 0,
    },
    {
        reference: 'DEMO-006',
        type: 'A+',
        facility: 'Sample Community Blood Bank',
        kind: 'Blood bank',
        emergency: false,
        needed: 2,
        ongoing: 0,
        ready: 1,
    },
];
type Request = (typeof requests)[number];
const banks = [
    {
        name: 'Sample Ormoc Blood Bank',
        address: 'Example address · Ormoc City',
        contact: 'Phone contact unavailable',
        hours: 'Mon–Fri · 8:00 AM–5:00 PM',
    },
    {
        name: 'Sample Community Blood Bank',
        address: 'Example address · Ormoc City',
        contact: 'Email contact unavailable',
        hours: 'Donation hours unavailable. Check with the blood bank before travelling.',
    },
];
const selectStyle =
    'border-input bg-background h-10 w-full rounded-lg border px-3 text-sm focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary';

function Status({ request }: { request: Request }) {
    return <Badge variant={request.emergency ? 'destructive' : 'secondary'}>{request.emergency ? 'Emergency' : 'Routine'}</Badge>;
}

function BloodType({ request }: { request: Request }) {
    return (
        <div
            className={`${request.emergency ? 'bg-primary/5 text-primary dark:bg-primary/15' : 'bg-muted text-muted-foreground'} flex size-14 shrink-0 items-center justify-center rounded-2xl text-xl font-bold`}
        >
            {request.type}
        </div>
    );
}

function Progress({ request }: { request: Request }) {
    return (
        <dl className="grid grid-cols-3 gap-3">
            {[
                [request.needed, 'Donations still needed'],
                [request.ongoing, 'Donations ongoing'],
                [request.ready, 'Units ready'],
            ].map(([value, label]) => (
                <div key={label} className="flex flex-col gap-1">
                    <dt className="text-muted-foreground order-last text-xs leading-relaxed">{label}</dt>
                    <dd className="text-2xl font-semibold tabular-nums">{value}</dd>
                </div>
            ))}
        </dl>
    );
}

function Covered({ request }: { request: Request }) {
    return request.needed === 0 ? (
        <p className="flex items-start gap-2 text-sm text-emerald-800 dark:text-emerald-300">
            <Check aria-hidden="true" className="mt-0.5 size-4 shrink-0" />
            Currently covered by ongoing donations.
        </p>
    ) : null;
}

function RequestCard({ request, onOpen }: { request: Request; onOpen: (request: Request) => void }) {
    return (
        <Card>
            <CardHeader>
                <div className="mb-4 flex items-center justify-between gap-3">
                    <BloodType request={request} />
                    <Status request={request} />
                </div>
                <CardTitle>{request.facility}</CardTitle>
                <CardDescription>{request.kind}</CardDescription>
            </CardHeader>
            <CardContent>
                <div className="space-y-5">
                    <Progress request={request} />
                    <Covered request={request} />
                    <p className="text-muted-foreground font-mono text-xs">{request.reference}</p>
                </div>
            </CardContent>
            <CardFooter>
                <Button variant="outline" onClick={() => onOpen(request)}>
                    View request
                    <ArrowRight aria-hidden="true" />
                </Button>
            </CardFooter>
        </Card>
    );
}

function RequestCards({ items, onOpen }: { items: Request[]; onOpen: (request: Request) => void }) {
    return (
        <div className="grid gap-5 md:grid-cols-2 xl:grid-cols-3">
            {items.map((request) => (
                <RequestCard key={request.reference} request={request} onOpen={onOpen} />
            ))}
        </div>
    );
}

function RequestReference({ request }: { request: Request }) {
    const [copied, setCopied] = useState(false);
    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <span className="flex items-center gap-2">
                        <QrCode aria-hidden="true" className="size-5" />
                        Show staff this reference
                    </span>
                </CardTitle>
                <CardDescription>Use the reference or QR at intake.</CardDescription>
            </CardHeader>
            <CardContent>
                <div className="space-y-5 text-center">
                    <img
                        src={`/resources/js/pages/open-requests-prototype-qr/${request.reference}.svg`}
                        alt={`QR code containing only the request reference ${request.reference}`}
                        className="mx-auto aspect-square w-48 rounded-lg bg-white p-3"
                    />
                    <p className="font-mono text-base break-all">{request.reference}</p>
                    <Button
                        variant="outline"
                        onClick={async () => {
                            await navigator.clipboard.writeText(request.reference);
                            setCopied(true);
                        }}
                    >
                        {copied ? <Check aria-hidden="true" /> : <Copy aria-hidden="true" />}
                        {copied ? 'Reference copied' : 'Copy reference'}
                    </Button>
                    <p className="text-muted-foreground text-sm">It does not book a donation or reserve a slot. Staff check the request at intake.</p>
                </div>
            </CardContent>
        </Card>
    );
}

export default function OpenRequestsPrototype() {
    const { url } = usePage();
    const params = new URLSearchParams(url.split('?')[1]);
    const home = params.get('view') === 'home';
    const [search, setSearch] = useState('');
    const [type, setType] = useState('all');
    const [facility, setFacility] = useState('all');
    const [emergencyOnly, setEmergencyOnly] = useState(false);
    const [empty, setEmpty] = useState(false);
    const [facilityPreview, setFacilityPreview] = useState<string | null>(null);
    const [dark, setDark] = useState(document.documentElement.classList.contains('dark'));
    const active = requests.find((request) => request.reference === params.get('request'));
    const items = empty
        ? []
        : requests.filter(
              (request) =>
                  (type === 'all' || request.type === type) &&
                  (facility === 'all' || request.facility === facility) &&
                  (!emergencyOnly || request.emergency) &&
                  `${request.facility} ${request.reference}`.toLowerCase().includes(search.toLowerCase()),
          );

    function navigate(values: Record<string, string | null>, replace = false) {
        const next = new URL(window.location.href);
        next.searchParams.set('variant', 'A');
        Object.entries(values).forEach(([key, value]) => {
            if (value === null) {
                next.searchParams.delete(key);
            } else {
                next.searchParams.set(key, value);
            }
        });
        const options = { url: next.pathname + next.search, preserveState: true, preserveScroll: replace };
        if (replace) {
            router.replace(options);
        } else {
            router.push(options);
        }
    }
    function reset() {
        setSearch('');
        setType('all');
        setFacility('all');
        setEmergencyOnly(false);
        setEmpty(false);
    }
    function open(request: Request) {
        navigate({ request: request.reference });
    }
    const orderedBanks = active ? [...banks].sort((a, b) => Number(b.name === active.facility) - Number(a.name === active.facility)) : banks;

    const details = active && (
        <section className={`${SHELL_WIDTH} py-8 sm:py-12`}>
            <Button variant="ghost" onClick={() => navigate({ request: null })}>
                <ArrowLeft aria-hidden="true" />
                Back to open requests
            </Button>
            <div className="mt-6">
                <div className="grid items-start gap-6 xl:grid-cols-[2fr_1fr]">
                    <div className="space-y-6">
                        <Card>
                            <CardHeader>
                                <div className="space-y-1">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <h1 className="font-heading text-2xl font-semibold tracking-tight">{active.type} blood request</h1>
                                        <Status request={active} />
                                    </div>
                                    <div>
                                        <Button variant="link" size="sm" className="px-0" onClick={() => setFacilityPreview(active.facility)}>
                                            {active.facility}
                                            <ExternalLink aria-hidden="true" />
                                        </Button>
                                    </div>
                                </div>
                            </CardHeader>
                            <CardContent>
                                <div className="space-y-4">
                                    <section aria-label="Request progress" className="space-y-3 border-t pt-4">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <h2 className="text-xl font-semibold">
                                                {active.needed} {active.needed === 1 ? 'donation' : 'donations'} still needed
                                            </h2>
                                            <Badge variant="outline" aria-label="Request status: Pending">
                                                Pending
                                            </Badge>
                                        </div>
                                        <dl className="flex flex-wrap gap-x-8 gap-y-3">
                                            <div className="flex items-baseline gap-2">
                                                <dd className="text-lg font-medium tabular-nums">{active.ongoing}</dd>
                                                <dt className="text-muted-foreground text-sm">
                                                    {active.ongoing === 1 ? 'donation ongoing' : 'donations ongoing'}
                                                </dt>
                                            </div>
                                            <div className="flex items-baseline gap-2">
                                                <dd className="text-lg font-medium tabular-nums">{active.ready}</dd>
                                                <dt className="text-muted-foreground text-sm">{active.ready === 1 ? 'unit ready' : 'units ready'}</dt>
                                            </div>
                                        </dl>
                                        <Covered request={active} />
                                    </section>
                                    <Accordion type="single" collapsible>
                                        <AccordionItem value="counts">
                                            <AccordionTrigger>
                                                <span className="flex items-center gap-2">
                                                    <Info aria-hidden="true" className="size-4" />
                                                    About these numbers
                                                </span>
                                            </AccordionTrigger>
                                            <AccordionContent>
                                                <Alert className="bg-muted">
                                                    <AlertDescription className="text-slate-600 dark:text-slate-300">
                                                        <dl className="space-y-4 text-sm">
                                                            <div>
                                                                <dt className="text-foreground font-medium">Still needed</dt>
                                                                <dd className="mt-1">
                                                                    More donations needed after counting visits already underway. This number can
                                                                    change.
                                                                </dd>
                                                            </div>
                                                            <div>
                                                                <dt className="text-foreground font-medium">Donations ongoing</dt>
                                                                <dd className="mt-1">Donor visits underway. A visit may end without a donation.</dd>
                                                            </div>
                                                            <div>
                                                                <dt className="text-foreground font-medium">Units ready</dt>
                                                                <dd className="mt-1">Blood units on site for this request.</dd>
                                                            </div>
                                                        </dl>
                                                        <p className="mt-4">These totals cover the whole request.</p>
                                                    </AlertDescription>
                                                </Alert>
                                            </AccordionContent>
                                        </AccordionItem>
                                    </Accordion>
                                </div>
                            </CardContent>
                        </Card>
                        <div className="xl:hidden">
                            <RequestReference key={active.reference} request={active} />
                        </div>
                        <Card>
                            <CardHeader>
                                <CardTitle>{active.needed === 0 ? 'General donation opportunities' : 'Suggested donation locations'}</CardTitle>
                                <CardDescription>
                                    {active.needed === 0
                                        ? 'Ongoing donations currently cover the remaining need. You can still support the community’s blood supply.'
                                        : 'Contact a blood bank before travelling. Staff confirm the current need and your suitability at intake.'}
                                </CardDescription>
                            </CardHeader>
                            <CardContent>
                                <div className="space-y-4">
                                    {active.kind === 'Blood station' && (
                                        <p className="bg-muted rounded-lg p-4 text-sm">
                                            The requesting facility is a blood station. It administers this request; donations are collected at active
                                            blood banks.
                                        </p>
                                    )}
                                    <Accordion type="single" collapsible defaultValue={orderedBanks[0].name}>
                                        {orderedBanks.map((bank) => (
                                            <AccordionItem key={bank.name} value={bank.name}>
                                                <AccordionTrigger>
                                                    <span className="min-w-0 space-y-1 pr-4">
                                                        <span className="block">{bank.name}</span>
                                                        {bank.name === active.facility && <Badge variant="secondary">Raised this request</Badge>}
                                                        <span className="text-muted-foreground block font-normal">{bank.address}</span>
                                                    </span>
                                                </AccordionTrigger>
                                                <AccordionContent>
                                                    <div className="space-y-4">
                                                        <dl className="grid gap-3 sm:grid-cols-2 sm:gap-6">
                                                            <div>
                                                                <dt className="font-medium">Contact</dt>
                                                                <dd className="text-muted-foreground">{bank.contact}</dd>
                                                            </div>
                                                            <div>
                                                                <dt className="font-medium">Donation hours</dt>
                                                                <dd className="text-muted-foreground">{bank.hours}</dd>
                                                            </div>
                                                        </dl>
                                                        <div className="flex flex-wrap gap-2">
                                                            <Button variant="outline" onClick={() => setFacilityPreview(bank.name)}>
                                                                <MapPin aria-hidden="true" />
                                                                View location
                                                            </Button>
                                                            <Button variant="outline" onClick={() => setFacilityPreview(bank.name)}>
                                                                Blood bank details
                                                                <ExternalLink aria-hidden="true" />
                                                            </Button>
                                                        </div>
                                                    </div>
                                                </AccordionContent>
                                            </AccordionItem>
                                        ))}
                                    </Accordion>
                                    <div className="text-muted-foreground space-y-2 border-t pt-4 text-sm">
                                        <p>Staff may redirect donations. Collection does not guarantee use toward this request.</p>
                                        <p>
                                            Check the latest progress before travelling. You will not be told what happened to any individual
                                            donation.
                                        </p>
                                    </div>
                                </div>
                            </CardContent>
                        </Card>
                    </div>
                    <aside className="hidden xl:sticky xl:top-24 xl:block">
                        <RequestReference key={active.reference} request={active} />
                    </aside>
                </div>
            </div>
        </section>
    );

    const directory = (
        <>
            <section className="bg-muted/40 border-b py-12 sm:py-16">
                <div className={SHELL_WIDTH}>
                    <p className="text-primary mb-4 flex items-center gap-2 text-xs font-semibold tracking-widest uppercase">
                        <Droplet aria-hidden="true" className="size-4" />
                        Our community’s blood needs
                    </p>
                    <h1 className="font-heading max-w-3xl text-4xl font-medium tracking-tight sm:text-5xl">
                        Your next donation
                        <br />
                        could start here.
                    </h1>
                    <p className="text-muted-foreground mt-5 max-w-2xl text-base leading-relaxed">
                        Explore open blood requests, check their progress, and find a blood bank for donation guidance.
                    </p>
                    <div className="mt-6 flex flex-wrap items-center gap-3 text-sm">
                        <Badge variant="outline">No account needed</Badge>
                        <span className="text-muted-foreground">Patient information stays private.</span>
                    </div>
                </div>
            </section>
            <section className={`${SHELL_WIDTH} py-10 sm:py-12`} aria-label="Open blood requests">
                <div className="mb-8 grid items-end gap-4 md:grid-cols-2 xl:grid-cols-[1.3fr_1fr_1.3fr_auto]">
                    <label className="space-y-2 text-sm font-medium">
                        <span className="flex items-center gap-2">
                            <Search aria-hidden="true" className="size-4" />
                            Search requests
                        </span>
                        <Input
                            aria-label="Search requests"
                            placeholder="Facility or reference"
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                        />
                    </label>
                    <label className="space-y-2 text-sm font-medium">
                        <span>Blood type</span>
                        <select className={selectStyle} value={type} onChange={(event) => setType(event.target.value)}>
                            <option value="all">All blood types</option>
                            {['O+', 'O−', 'A+', 'A−', 'B+', 'B−', 'AB+', 'AB−'].map((value) => (
                                <option key={value}>{value}</option>
                            ))}
                        </select>
                    </label>
                    <label className="space-y-2 text-sm font-medium">
                        <span>Requesting facility</span>
                        <select className={selectStyle} value={facility} onChange={(event) => setFacility(event.target.value)}>
                            <option value="all">All facilities</option>
                            {[...new Set(requests.map((request) => request.facility))].map((value) => (
                                <option key={value}>{value}</option>
                            ))}
                        </select>
                    </label>
                    <div className="flex flex-wrap gap-2">
                        <Button
                            variant={emergencyOnly ? 'default' : 'outline'}
                            aria-pressed={emergencyOnly}
                            onClick={() => setEmergencyOnly(!emergencyOnly)}
                        >
                            Emergency only
                        </Button>
                        {(search || type !== 'all' || facility !== 'all' || emergencyOnly || empty) && (
                            <Button variant="ghost" onClick={reset}>
                                Clear filters
                            </Button>
                        )}
                    </div>
                </div>
                <div className="space-y-6">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <h2 className="font-heading text-xl font-medium" aria-live="polite">
                            {items.length} open {items.length === 1 ? 'request' : 'requests'}
                        </h2>
                        <p className="text-muted-foreground text-xs">Emergency first, then oldest request</p>
                    </div>
                    {items.length ? (
                        <RequestCards items={items} onOpen={open} />
                    ) : (
                        <Empty>
                            <EmptyHeader>
                                <EmptyTitle>No matching open requests</EmptyTitle>
                                <EmptyDescription>
                                    Try another blood type or facility. You can still support the community by donating at a blood bank.
                                </EmptyDescription>
                            </EmptyHeader>
                            <Button variant="outline" onClick={reset}>
                                Clear filters
                            </Button>
                        </Empty>
                    )}
                </div>
            </section>
        </>
    );

    return (
        <PublicLayout title="Open blood requests · Card prototype">
            <div className="border-b bg-amber-50 px-6 py-3 text-center text-xs text-amber-950 dark:bg-amber-950 dark:text-amber-100">
                Design prototype · Public website · Fictional requests and facilities
            </div>
            <nav aria-label="Prototype page navigation" className={`${SHELL_WIDTH} flex flex-wrap items-center justify-between gap-3 py-4`}>
                <span className="text-muted-foreground text-sm">Home / Open blood requests{active ? ` / ${active.reference}` : ''}</span>
                <div className="flex flex-wrap gap-2">
                    <Button variant={!home ? 'secondary' : 'outline'} onClick={() => navigate({ view: 'directory', request: null })}>
                        Open blood requests
                    </Button>
                    <Button variant={home ? 'secondary' : 'outline'} onClick={() => navigate({ view: 'home', request: null })}>
                        Homepage preview
                    </Button>
                </div>
            </nav>
            {active ? (
                details
            ) : home ? (
                <>
                    <Hero />
                    <BloodNeeds />
                    <section className={`${SHELL_WIDTH} py-16`}>
                        <div className="mb-8 flex flex-wrap items-end justify-between gap-5">
                            <div>
                                <p className="text-primary mb-3 text-xs font-semibold tracking-widest uppercase">Open blood requests</p>
                                <h2 className="font-heading text-3xl font-medium tracking-tight sm:text-4xl">
                                    A little of your time.
                                    <br />A lot of hope for someone.
                                </h2>
                                <p className="text-muted-foreground mt-4">See where help is needed and find your next step toward donating.</p>
                            </div>
                            <Button variant="outline" onClick={() => navigate({ view: 'directory' })}>
                                View all requests
                                <ArrowRight aria-hidden="true" />
                            </Button>
                        </div>
                        <RequestCards items={requests.slice(0, 3)} onOpen={open} />
                    </section>
                    <Facilities facilities={[]} />
                    <BloodDrives drives={[]} />
                    <DonationGuide />
                </>
            ) : (
                directory
            )}
            <Sheet
                open={facilityPreview !== null}
                onOpenChange={(value) => {
                    if (!value) {
                        setFacilityPreview(null);
                    }
                }}
            >
                <SheetContent>
                    <SheetHeader>
                        <SheetTitle>{facilityPreview}</SheetTitle>
                        <SheetDescription>Prototype facility information.</SheetDescription>
                    </SheetHeader>
                    <div className="space-y-4 px-4 text-sm">
                        <p>
                            {facilityPreview === 'Sample District Blood Station'
                                ? 'Blood station · Administers requests; does not collect donations.'
                                : 'Active blood bank · Collects donations subject to staff screening.'}
                        </p>
                        <p>This fictional facility lists no verified contacts or coordinates.</p>
                        <p className="text-muted-foreground">Location unavailable. Check with the blood bank before travelling.</p>
                    </div>
                </SheetContent>
            </Sheet>
            {import.meta.env.DEV && (
                <aside
                    aria-label="Prototype controls"
                    className="bg-foreground text-background fixed right-3 bottom-3 left-3 z-40 mx-auto flex max-w-xl flex-wrap items-center justify-center gap-3 rounded-2xl border p-3 shadow-xl sm:bottom-5"
                >
                    <span className="px-2 text-sm font-medium">A · Public request cards</span>
                    <button
                        onClick={() => setEmpty(!empty)}
                        className="cursor-pointer rounded-lg px-3 py-2 text-xs hover:bg-white/10 focus-visible:outline-2"
                    >
                        {empty ? 'Show samples' : 'Empty state'}
                    </button>
                    <button
                        aria-label={dark ? 'Use light mode' : 'Use dark mode'}
                        onClick={() => {
                            document.documentElement.classList.toggle('dark');
                            setDark(!dark);
                        }}
                        className="cursor-pointer rounded-lg p-2 hover:bg-white/10 focus-visible:outline-2"
                    >
                        {dark ? <Sun className="size-4" /> : <Moon className="size-4" />}
                    </button>
                    <span className="w-full text-center text-xs opacity-70">
                        {active ? active.reference : home ? 'Homepage' : 'Directory'} · {empty ? 'Empty state' : 'Sample data'}
                    </span>
                </aside>
            )}
            <div className="h-36" />
        </PublicLayout>
    );
}
