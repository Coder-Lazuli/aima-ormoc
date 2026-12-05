import DirectoryHero from '@/components/landing/DirectoryHero';
import FacilityCard, { type PublicFacility } from '@/components/landing/FacilityCard';
import PublicLayout from '@/components/landing/PublicLayout';
import { Section } from '@/components/landing/Section';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Empty, EmptyContent, EmptyDescription, EmptyHeader, EmptyMedia, EmptyTitle } from '@/components/ui/empty';
import { Field, FieldGroup, FieldLegend, FieldSet } from '@/components/ui/field';
import { InputGroup, InputGroupAddon, InputGroupButton, InputGroupInput } from '@/components/ui/input-group';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { Building2, HeartHandshake, Search, X } from 'lucide-react';
import { useState } from 'react';

interface Props {
    facilities: PublicFacility[];
}

const KINDS = ['ALL', 'Blood Bank', 'Blood Station'];

/** Directory search and filter, hoisted so the behaviour is testable without a browser. */
export function filterFacilities(facilities: PublicFacility[], search: string, kind: string): PublicFacility[] {
    return facilities.filter((f) => {
        const matchesSearch = f.name.toLowerCase().includes(search.toLowerCase()) || (f.address ?? '').toLowerCase().includes(search.toLowerCase());

        const matchesKind = kind === 'ALL' || f.kind === kind;

        return matchesSearch && matchesKind;
    });
}

/**
 * R5.4's public facility directory.
 *
 * Backed by the real facilities table rather than the six hardcoded rows this
 * page used to carry.
 *
 * Discovery only: no scarcity here. R5.4-EX1 means a combination at zero always
 * reports, so any summary on a directory card would read "every blood type is
 * low" for a facility holding nothing in 31 of its 32 combinations - true, and
 * useless to someone deciding where to travel. The live per-combination grid is
 * on each facility's detail page.
 */
export default function FacilitiesPage({ facilities }: Props) {
    const [search, setSearch] = useState('');
    const [selectedKind, setSelectedKind] = useState<string>('ALL');

    const filtered = filterFacilities(facilities, search, selectedKind);
    const hasFilters = search !== '' || selectedKind !== 'ALL';

    function clearFilters() {
        setSearch('');
        setSelectedKind('ALL');
    }

    return (
        <PublicLayout
            title="Registered Facilities Directory"
            description="Find blood banks and blood stations in Ormoc City, with published hours, public contacts and directions."
        >
            <DirectoryHero
                title="Blood service facilities"
                description="Find a blood bank for your donation visit, or contact a blood station. Check published hours and get directions before you go."
                image="/images/landing/lab-storage.png"
            />

            <Section aria-label="Blood service facilities" className="py-8 sm:py-10">
                <form
                    role="search"
                    onSubmit={(event) => {
                        event.preventDefault();
                        setSearch(search.trim());
                    }}
                    className="mb-8"
                >
                    <FieldSet className="ml-auto w-full max-w-2xl">
                        <FieldLegend className="sr-only">Find a blood service facility</FieldLegend>
                        <FieldGroup className="flex-row items-center gap-3">
                            <Field className="min-w-0 flex-1">
                                <InputGroup>
                                    <InputGroupAddon>
                                        <Search aria-hidden="true" />
                                    </InputGroupAddon>
                                    <InputGroupInput
                                        id="facility-search"
                                        name="search"
                                        type="search"
                                        placeholder="Name or address"
                                        value={search}
                                        onChange={(event) => setSearch(event.target.value)}
                                        aria-label="Search blood donation facilities"
                                    />
                                    {search && (
                                        <InputGroupAddon align="inline-end">
                                            <InputGroupButton size="icon-xs" variant="ghost" aria-label="Clear search" onClick={() => setSearch('')}>
                                                <X aria-hidden="true" />
                                            </InputGroupButton>
                                        </InputGroupAddon>
                                    )}
                                </InputGroup>
                            </Field>
                            <Button type="submit">Search</Button>
                        </FieldGroup>
                    </FieldSet>
                </form>

                <div className="mb-6 flex flex-wrap items-center justify-between gap-3">
                    <p role="status" className="text-muted-foreground text-sm">
                        Showing {filtered.length} of {facilities.length} active {facilities.length === 1 ? 'facility' : 'facilities'} in Ormoc
                    </p>
                    <div className="flex flex-wrap items-center gap-3">
                        <ToggleGroup
                            id="facility-filters"
                            type="single"
                            variant="outline"
                            size="sm"
                            value={selectedKind}
                            onValueChange={(kind) => {
                                if (kind) {
                                    setSelectedKind(kind);
                                }
                            }}
                            aria-label="Filter by facility type"
                            className="flex-wrap"
                        >
                            {KINDS.map((kind) => (
                                <ToggleGroupItem key={kind} value={kind}>
                                    {kind === 'ALL' ? 'All Facilities' : `${kind}s`}
                                </ToggleGroupItem>
                            ))}
                        </ToggleGroup>
                        {hasFilters && (
                            <Button type="button" variant="secondary" size="sm" onClick={clearFilters}>
                                <X aria-hidden="true" data-icon="inline-start" />
                                Clear filters
                            </Button>
                        )}
                    </div>
                </div>

                {filtered.length === 0 ? (
                    <Empty>
                        <EmptyHeader>
                            <EmptyMedia variant="icon">
                                <Building2 aria-hidden="true" />
                            </EmptyMedia>
                            <EmptyTitle>No facilities found</EmptyTitle>
                            <EmptyDescription>
                                {hasFilters
                                    ? 'Try adjusting your search or filter.'
                                    : 'Active blood banks and blood stations will appear here when available.'}
                            </EmptyDescription>
                        </EmptyHeader>
                        {hasFilters && (
                            <EmptyContent>
                                <div className="flex flex-wrap justify-center gap-2">
                                    <Button type="button" variant="secondary" onClick={clearFilters} className="cursor-pointer">
                                        Clear filters
                                    </Button>
                                </div>
                            </EmptyContent>
                        )}
                    </Empty>
                ) : (
                    <div className="grid gap-6 sm:grid-cols-2 lg:grid-cols-3">
                        {filtered.map((facility) => (
                            <FacilityCard key={facility.slug} facility={facility} />
                        ))}
                    </div>
                )}
                <Alert role="note" className="mt-8">
                    <HeartHandshake aria-hidden="true" />
                    <AlertTitle>How to get a Donor Account</AlertTitle>
                    <AlertDescription>
                        Visit a blood bank listed above. After attempting or completing a blood donation, the clinical staff will register your
                        account in the Aima Ormoc system.
                    </AlertDescription>
                </Alert>
            </Section>
        </PublicLayout>
    );
}
