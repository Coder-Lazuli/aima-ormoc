import DirectoryHero from '@/components/landing/DirectoryHero';
import { RequestCards, type PublicBloodRequest } from '@/components/landing/OpenRequests';
import PublicLayout from '@/components/landing/PublicLayout';
import { SHELL_WIDTH } from '@/components/landing/Section';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Empty, EmptyContent, EmptyDescription, EmptyHeader, EmptyMedia, EmptyTitle } from '@/components/ui/empty';
import { Field, FieldGroup, FieldLabel, FieldLegend, FieldSet } from '@/components/ui/field';
import { InputGroup, InputGroupAddon, InputGroupInput } from '@/components/ui/input-group';
import { Pagination, PaginationContent, PaginationEllipsis, PaginationItem } from '@/components/ui/pagination';
import { Popover, PopoverContent, PopoverHeader, PopoverTitle, PopoverTrigger } from '@/components/ui/popover';
import { Select, SelectContent, SelectGroup, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { useVisitPending } from '@/hooks/use-visit-pending';
import { Link, router } from '@inertiajs/react';
import { ArrowRight, ChevronLeft, ChevronRight, ClipboardList, ListFilter, Search, X } from 'lucide-react';
import { useEffect, useState, type FormEvent } from 'react';

interface Filters {
    search: string;
    type: string;
    facility: string;
    emergency: boolean;
    sort: 'oldest' | 'newest';
}

interface RequestPage {
    data: PublicBloodRequest[];
    total: number;
    from: number | null;
    to: number | null;
    current_page: number;
    last_page: number;
    prev_page_url: string | null;
    next_page_url: string | null;
    links: { url: string | null; label: string; active: boolean }[];
}

export default function OpenRequestsPage({
    requests,
    filters,
    facilities,
}: {
    requests: RequestPage;
    filters: Filters;
    facilities: { slug: string; name: string }[];
}) {
    const [draft, setDraft] = useState(filters);
    const pending = useVisitPending();
    useEffect(() => setDraft(filters), [filters]);
    const filtered = filters.search !== '' || filters.type !== 'all' || filters.facility !== 'all' || filters.emergency;
    const activeFilterCount = Number(filters.type !== 'all') + Number(filters.facility !== 'all') + Number(filters.emergency);

    function visit(next: Filters) {
        router.get(
            route('requests.index'),
            { ...next, search: next.search.trim(), emergency: next.emergency ? 1 : 0 },
            {
                preserveState: true,
                preserveScroll: true,
            },
        );
    }

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        visit(draft);
    }

    return (
        <PublicLayout
            title="Open blood requests"
            description="Explore published blood requests, check their progress, and find a blood bank for donation guidance."
        >
            <DirectoryHero
                title="Your next donation could start here."
                description="Explore open blood requests, check their progress, and find a blood bank for donation guidance."
                image="/images/landing/hospital-ward.png"
            />
            <section className={`${SHELL_WIDTH} py-8 sm:py-10`} aria-label="Open blood requests">
                <form role="search" onSubmit={submit} className="mb-8">
                    <FieldSet disabled={pending} className="ml-auto w-full max-w-2xl">
                        <FieldLegend className="sr-only">Find an open blood request</FieldLegend>
                        <FieldGroup className="flex-row items-center gap-3">
                            <Field data-disabled={pending} className="min-w-0 flex-1">
                                <InputGroup>
                                    <InputGroupInput
                                        id="request-search"
                                        aria-label="Search requests"
                                        name="search"
                                        type="search"
                                        placeholder="Facility or reference"
                                        maxLength={120}
                                        value={draft.search}
                                        onChange={(event) => setDraft({ ...draft, search: event.target.value })}
                                    />
                                    <InputGroupAddon>
                                        <Search aria-hidden="true" />
                                    </InputGroupAddon>
                                </InputGroup>
                            </Field>
                            <Button type="submit" disabled={pending}>
                                Search
                            </Button>
                        </FieldGroup>
                    </FieldSet>
                </form>
                <div aria-busy={pending} className="flex flex-col gap-6">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <p className="text-muted-foreground text-sm" role="status">
                            {pending
                                ? 'Finding requests…'
                                : requests.total > 0
                                  ? `Showing ${requests.from}–${requests.to} of ${requests.total} open ${requests.total === 1 ? 'request' : 'requests'}`
                                  : '0 open requests'}
                        </p>
                        <div className="ml-auto flex flex-wrap items-center justify-end gap-3">
                            <Field orientation="horizontal" data-disabled={pending} className="w-auto">
                                <Select
                                    value={filters.sort}
                                    disabled={pending}
                                    onValueChange={(sort) => visit({ ...draft, sort: sort as Filters['sort'] })}
                                >
                                    <SelectTrigger id="request-sort" aria-label="Sort requests" size="sm">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent position="popper">
                                        <SelectGroup>
                                            <SelectItem value="oldest">Date (oldest first)</SelectItem>
                                            <SelectItem value="newest">Date (newest first)</SelectItem>
                                        </SelectGroup>
                                    </SelectContent>
                                </Select>
                            </Field>
                            <Popover>
                                <PopoverTrigger asChild>
                                    <Button
                                        id="request-filters"
                                        type="button"
                                        variant={activeFilterCount > 0 ? 'secondary' : 'outline'}
                                        size="icon"
                                        aria-label={activeFilterCount > 0 ? `Filters (${activeFilterCount} active)` : 'Filters'}
                                        title="Filters"
                                        disabled={pending}
                                    >
                                        <ListFilter aria-hidden="true" data-icon="inline-start" />
                                    </Button>
                                </PopoverTrigger>
                                <PopoverContent
                                    align="end"
                                    collisionPadding={16}
                                    className="max-w-[calc(100vw-2rem)]"
                                    aria-labelledby="request-filters-title"
                                >
                                    <PopoverHeader>
                                        <PopoverTitle id="request-filters-title">Filters</PopoverTitle>
                                    </PopoverHeader>
                                    <FieldSet disabled={pending}>
                                        <FieldLegend className="sr-only">Filter open blood requests</FieldLegend>
                                        <FieldGroup>
                                            <Field data-disabled={pending}>
                                                <FieldLabel htmlFor="request-blood-type">Blood type</FieldLabel>
                                                <Select
                                                    name="type"
                                                    disabled={pending}
                                                    value={draft.type}
                                                    onValueChange={(type) => {
                                                        const next = { ...draft, type };
                                                        setDraft(next);
                                                        visit(next);
                                                    }}
                                                >
                                                    <SelectTrigger id="request-blood-type">
                                                        <SelectValue placeholder="All blood types" />
                                                    </SelectTrigger>
                                                    <SelectContent position="popper">
                                                        <SelectGroup>
                                                            <SelectItem value="all">All blood types</SelectItem>
                                                            {['O+', 'O-', 'A+', 'A-', 'B+', 'B-', 'AB+', 'AB-'].map((value) => (
                                                                <SelectItem key={value} value={value}>
                                                                    {value.replace('-', '−')}
                                                                </SelectItem>
                                                            ))}
                                                        </SelectGroup>
                                                    </SelectContent>
                                                </Select>
                                            </Field>
                                            <Field data-disabled={pending}>
                                                <FieldLabel htmlFor="request-facility">Requesting facility</FieldLabel>
                                                <Select
                                                    name="facility"
                                                    disabled={pending}
                                                    value={draft.facility}
                                                    onValueChange={(facility) => {
                                                        const next = { ...draft, facility };
                                                        setDraft(next);
                                                        visit(next);
                                                    }}
                                                >
                                                    <SelectTrigger id="request-facility">
                                                        <SelectValue placeholder="All facilities" />
                                                    </SelectTrigger>
                                                    <SelectContent position="popper">
                                                        <SelectGroup>
                                                            <SelectItem value="all">All facilities</SelectItem>
                                                            {facilities.map((facility) => (
                                                                <SelectItem key={facility.slug} value={facility.slug}>
                                                                    {facility.name}
                                                                </SelectItem>
                                                            ))}
                                                        </SelectGroup>
                                                    </SelectContent>
                                                </Select>
                                            </Field>
                                            <Field orientation="horizontal" data-disabled={pending} className="w-auto">
                                                <Checkbox
                                                    id="request-emergency"
                                                    name="emergency"
                                                    checked={draft.emergency}
                                                    disabled={pending}
                                                    onCheckedChange={(checked) => {
                                                        const next = { ...draft, emergency: checked === true };
                                                        setDraft(next);
                                                        visit(next);
                                                    }}
                                                />
                                                <FieldLabel htmlFor="request-emergency">Emergency only</FieldLabel>
                                            </Field>
                                            {filtered && (
                                                <Button
                                                    type="button"
                                                    variant="secondary"
                                                    disabled={pending}
                                                    onClick={() =>
                                                        visit({ search: '', type: 'all', facility: 'all', emergency: false, sort: filters.sort })
                                                    }
                                                >
                                                    <X aria-hidden="true" data-icon="inline-start" />
                                                    Clear filters
                                                </Button>
                                            )}
                                        </FieldGroup>
                                    </FieldSet>
                                </PopoverContent>
                            </Popover>
                        </div>
                    </div>
                    {requests.data.length ? (
                        <RequestCards requests={requests.data} />
                    ) : (
                        <Empty>
                            <EmptyHeader>
                                <EmptyMedia variant="icon">
                                    <ClipboardList aria-hidden="true" />
                                </EmptyMedia>
                                <EmptyTitle>{filtered ? 'No matching open requests' : 'No open blood requests right now'}</EmptyTitle>
                                <EmptyDescription>
                                    {filtered ? 'Try another blood type or facility. ' : ''}You can still support the community by donating at a blood
                                    bank.
                                </EmptyDescription>
                            </EmptyHeader>
                            <EmptyContent>
                                <div className="flex flex-wrap justify-center gap-2">
                                    {filtered && (
                                        <Button
                                            type="button"
                                            variant="secondary"
                                            disabled={pending}
                                            className="cursor-pointer"
                                            onClick={() => visit({ search: '', type: 'all', facility: 'all', emergency: false, sort: filters.sort })}
                                        >
                                            Clear filters
                                        </Button>
                                    )}
                                    <Button variant="outline" asChild>
                                        <Link href={route('facilities.index')} className="cursor-pointer">
                                            Find a blood bank <ArrowRight aria-hidden="true" data-icon="inline-end" />
                                        </Link>
                                    </Button>
                                </div>
                            </EmptyContent>
                        </Empty>
                    )}
                    {requests.last_page > 1 && (
                        <Pagination aria-label="Request pages" className="mt-8">
                            <PaginationContent>
                                <PaginationItem>
                                    {requests.prev_page_url ? (
                                        <Button asChild variant="ghost" size="default" className="pl-2">
                                            <Link
                                                href={requests.prev_page_url}
                                                onBefore={() => !pending}
                                                aria-disabled={pending || undefined}
                                                tabIndex={pending ? -1 : undefined}
                                                preserveState
                                                preserveScroll
                                                aria-label="Go to previous page"
                                                className="cursor-pointer"
                                            >
                                                <ChevronLeft aria-hidden="true" />
                                                <span className="hidden sm:block">Previous</span>
                                            </Link>
                                        </Button>
                                    ) : (
                                        <Button variant="ghost" size="default" className="pl-2" aria-label="Go to previous page" disabled>
                                            <ChevronLeft aria-hidden="true" />
                                            <span className="hidden sm:block">Previous</span>
                                        </Button>
                                    )}
                                </PaginationItem>
                                {requests.links.map((link, index) =>
                                    link.label === '...' ? (
                                        <PaginationItem key={`ellipsis-${index}`}>
                                            <PaginationEllipsis />
                                        </PaginationItem>
                                    ) : /^\d+$/.test(link.label) ? (
                                        <PaginationItem key={link.label}>
                                            {link.active || !link.url ? (
                                                <Button variant="outline" size="icon" aria-current="page" disabled>
                                                    {link.label}
                                                </Button>
                                            ) : (
                                                <Button asChild variant="ghost" size="icon">
                                                    <Link
                                                        href={link.url}
                                                        onBefore={() => !pending}
                                                        aria-disabled={pending || undefined}
                                                        tabIndex={pending ? -1 : undefined}
                                                        preserveState
                                                        preserveScroll
                                                        aria-label={`Go to page ${link.label}`}
                                                        className="cursor-pointer"
                                                    >
                                                        {link.label}
                                                    </Link>
                                                </Button>
                                            )}
                                        </PaginationItem>
                                    ) : null,
                                )}
                                <PaginationItem>
                                    {requests.next_page_url ? (
                                        <Button asChild variant="ghost" size="default" className="pr-2">
                                            <Link
                                                href={requests.next_page_url}
                                                onBefore={() => !pending}
                                                aria-disabled={pending || undefined}
                                                tabIndex={pending ? -1 : undefined}
                                                preserveState
                                                preserveScroll
                                                aria-label="Go to next page"
                                                className="cursor-pointer"
                                            >
                                                <span className="hidden sm:block">Next</span>
                                                <ChevronRight aria-hidden="true" />
                                            </Link>
                                        </Button>
                                    ) : (
                                        <Button variant="ghost" size="default" className="pr-2" aria-label="Go to next page" disabled>
                                            <span className="hidden sm:block">Next</span>
                                            <ChevronRight aria-hidden="true" />
                                        </Button>
                                    )}
                                </PaginationItem>
                            </PaginationContent>
                        </Pagination>
                    )}
                </div>
            </section>
        </PublicLayout>
    );
}
