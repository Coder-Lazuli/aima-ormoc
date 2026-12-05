import { BloodDriveGrid, type PublicBloodDrive } from '@/components/landing/BloodDrives';
import DirectoryHero from '@/components/landing/DirectoryHero';
import PublicLayout from '@/components/landing/PublicLayout';
import { Section } from '@/components/landing/Section';
import { Button } from '@/components/ui/button';
import { Empty, EmptyContent, EmptyDescription, EmptyHeader, EmptyMedia, EmptyTitle } from '@/components/ui/empty';
import { Field, FieldGroup, FieldLegend, FieldSet, FieldTitle } from '@/components/ui/field';
import { InputGroup, InputGroupAddon, InputGroupInput } from '@/components/ui/input-group';
import { Pagination, PaginationContent, PaginationEllipsis, PaginationItem } from '@/components/ui/pagination';
import { Select, SelectContent, SelectGroup, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { useVisitPending } from '@/hooks/use-visit-pending';
import { Link, router } from '@inertiajs/react';
import { ArrowRight, CalendarDays, ChevronLeft, ChevronRight, Search, X } from 'lucide-react';
import { type FormEvent, useEffect, useState } from 'react';

interface DrivePage {
    data: PublicBloodDrive[];
    total: number;
    from: number | null;
    to: number | null;
    current_page: number;
    last_page: number;
    prev_page_url: string | null;
    next_page_url: string | null;
    links: { url: string | null; label: string; active: boolean }[];
}

interface DriveFilters {
    search: string;
    date: 'all' | 'today' | 'weekend' | 'next7';
    sort: 'soonest' | 'latest';
}

const dateFilters: { value: DriveFilters['date']; label: string }[] = [
    { value: 'all', label: 'All dates' },
    { value: 'today', label: 'Today' },
    { value: 'weekend', label: 'This weekend' },
    { value: 'next7', label: 'Next 7 days' },
];

export default function BloodDrivesPage({ drives, filters }: { drives: DrivePage; filters: DriveFilters }) {
    const [search, setSearch] = useState(filters.search);
    const pending = useVisitPending();
    const filtered = filters.search !== '' || filters.date !== 'all';

    useEffect(() => setSearch(filters.search), [filters.search]);

    function visit(date: DriveFilters['date'], term = search, sort = filters.sort) {
        setSearch(term.trim());
        router.get(
            route('blood-drives.index'),
            { search: term.trim(), date, sort },
            {
                preserveState: true,
                preserveScroll: true,
            },
        );
    }

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        visit(filters.date);
    }

    return (
        <PublicLayout
            title="Blood drives"
            description="Find ongoing and upcoming blood drives in Ormoc. Check dates, venues, and directions for your next donation."
        >
            <DirectoryHero
                title="Find your next blood drive."
                description="Browse ongoing and upcoming drives hosted by active local facilities. All schedules are in Philippine time."
                image="/images/landing/community-story-stock.jpg"
            />
            <Section aria-label="All blood drives" className="py-8 sm:py-10">
                <form role="search" onSubmit={submit} className="mb-8">
                    <FieldSet disabled={pending}>
                        <FieldLegend className="sr-only">Find a blood drive</FieldLegend>
                        <FieldGroup className="ml-auto w-full max-w-2xl flex-row items-center gap-3">
                            <Field data-disabled={pending} className="min-w-0 flex-1">
                                <InputGroup>
                                    <InputGroupAddon>
                                        <Search aria-hidden="true" />
                                    </InputGroupAddon>
                                    <InputGroupInput
                                        id="drive-search"
                                        type="search"
                                        name="search"
                                        aria-label="Search blood drives"
                                        placeholder="Venue or host"
                                        maxLength={120}
                                        value={search}
                                        onChange={(event) => setSearch(event.target.value)}
                                    />
                                </InputGroup>
                            </Field>
                            <Button type="submit" disabled={pending}>
                                Search
                            </Button>
                        </FieldGroup>
                        <FieldGroup className="flex-row flex-wrap items-end justify-between gap-4">
                            <Field data-disabled={pending} className="w-auto min-w-0">
                                <FieldTitle id="drive-date-label">Filter by date</FieldTitle>
                                <ToggleGroup
                                    type="single"
                                    variant="outline"
                                    size="sm"
                                    value={filters.date}
                                    disabled={pending}
                                    onValueChange={(date) => {
                                        if (date) {
                                            visit(date as DriveFilters['date']);
                                        }
                                    }}
                                    aria-label="Filter by date"
                                    aria-labelledby="drive-date-label"
                                    className="flex-wrap"
                                >
                                    {dateFilters.map(({ value, label }) => (
                                        <ToggleGroupItem key={value} value={value}>
                                            {label}
                                        </ToggleGroupItem>
                                    ))}
                                </ToggleGroup>
                            </Field>
                            <div className="ml-auto flex flex-wrap items-center justify-end gap-3">
                                {filtered && (
                                    <Button type="button" variant="secondary" size="sm" disabled={pending} onClick={() => visit('all', '')}>
                                        <X aria-hidden="true" data-icon="inline-start" />
                                        Clear filters
                                    </Button>
                                )}
                                <Field orientation="horizontal" data-disabled={pending} className="w-auto">
                                    <Select
                                        value={filters.sort}
                                        disabled={pending}
                                        onValueChange={(sort) => visit(filters.date, search, sort as DriveFilters['sort'])}
                                    >
                                        <SelectTrigger id="drive-sort" aria-label="Sort blood drives" size="sm">
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent position="popper">
                                            <SelectGroup>
                                                <SelectItem value="soonest">Date (soonest)</SelectItem>
                                                <SelectItem value="latest">Date (latest)</SelectItem>
                                            </SelectGroup>
                                        </SelectContent>
                                    </Select>
                                </Field>
                            </div>
                        </FieldGroup>
                    </FieldSet>
                </form>
                <div aria-busy={pending}>
                    <div className="mb-5 flex flex-wrap items-center justify-between gap-3">
                        <p role="status" className="text-muted-foreground text-sm">
                            {pending
                                ? 'Finding blood drives…'
                                : drives.total > 0
                                  ? `Showing ${drives.from}–${drives.to} of ${drives.total} blood ${drives.total === 1 ? 'drive' : 'drives'}`
                                  : '0 blood drives found'}
                        </p>
                    </div>
                    {drives.data.length === 0 && filtered ? (
                        <Empty>
                            <EmptyHeader>
                                <EmptyMedia variant="icon">
                                    <CalendarDays aria-hidden="true" />
                                </EmptyMedia>
                                <EmptyTitle>No matching blood drives</EmptyTitle>
                                <EmptyDescription>Try another date or search, or check a blood bank’s donation hours.</EmptyDescription>
                            </EmptyHeader>
                            <EmptyContent>
                                <div className="flex flex-wrap justify-center gap-2">
                                    <Button
                                        variant="secondary"
                                        type="button"
                                        disabled={pending}
                                        onClick={() => visit('all', '')}
                                        className="cursor-pointer"
                                    >
                                        Clear filters
                                    </Button>
                                    <Button asChild variant="outline">
                                        <Link href={route('facilities.index')} className="cursor-pointer">
                                            Find a blood bank <ArrowRight aria-hidden="true" data-icon="inline-end" />
                                        </Link>
                                    </Button>
                                </div>
                            </EmptyContent>
                        </Empty>
                    ) : (
                        <BloodDriveGrid drives={drives.data} directoryQuery={{ ...filters, page: drives.current_page }} />
                    )}
                </div>
                {drives.last_page > 1 && (
                    <Pagination aria-label="Blood drive pages" className="mt-8">
                        <PaginationContent>
                            <PaginationItem>
                                {drives.prev_page_url ? (
                                    <Button asChild variant="ghost" size="default" className="pl-2">
                                        <Link
                                            href={drives.prev_page_url}
                                            preserveState
                                            preserveScroll
                                            onBefore={() => !pending}
                                            aria-disabled={pending || undefined}
                                            tabIndex={pending ? -1 : undefined}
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
                            {drives.links.map((link, index) =>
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
                                                    preserveState
                                                    preserveScroll
                                                    onBefore={() => !pending}
                                                    aria-disabled={pending || undefined}
                                                    tabIndex={pending ? -1 : undefined}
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
                                {drives.next_page_url ? (
                                    <Button asChild variant="ghost" size="default" className="pr-2">
                                        <Link
                                            href={drives.next_page_url}
                                            preserveState
                                            preserveScroll
                                            onBefore={() => !pending}
                                            aria-disabled={pending || undefined}
                                            tabIndex={pending ? -1 : undefined}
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
            </Section>
        </PublicLayout>
    );
}
