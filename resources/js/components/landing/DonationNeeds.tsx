import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Empty, EmptyDescription, EmptyHeader, EmptyMedia, EmptyTitle } from '@/components/ui/empty';
import { cn } from '@/lib/utils';
import { ChevronDown, ChevronUp, Droplets, TriangleAlert } from 'lucide-react';
import { useId, useState } from 'react';

/** One component of a blood type: its units, and the server's full wording for them. */
export interface ScarcityLine {
    component: string;
    units: number | null;
    text: string;
    critical: boolean;
    alert: boolean;
}

/** A card: one blood type with the components the facility reports on (B188). */
export interface ScarcityGroup {
    blood_type: string;
    critical: boolean;
    components: ScarcityLine[];
}

function SupplyCard({ group }: { group: ScarcityGroup }) {
    return (
        <article className="bg-card text-foreground flex h-full min-w-0 flex-col overflow-hidden rounded-3xl border text-sm shadow-2xs">
            <header className="from-primary/10 flex flex-wrap items-center justify-between gap-3 bg-linear-to-br to-transparent px-5 py-4">
                <h3 className="min-w-0 text-2xl font-semibold wrap-anywhere">{group.blood_type}</h3>
                {group.critical && (
                    <Badge variant="destructive">
                        <TriangleAlert data-icon="inline-start" />
                        <span>Critical</span>
                    </Badge>
                )}
            </header>
            <ul aria-label={`${group.blood_type} supply by component`} className="flex flex-1 flex-col gap-2 p-5">
                {group.components.map((line) => (
                    <li key={line.component} className="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1">
                        {/* One compact row: an icon-only badge when it is critical, the component, its units. A screen reader hears the full wording. */}
                        <span className="sr-only">
                            {line.component}: {line.text}
                        </span>
                        {line.critical ? (
                            <Badge variant="destructive" aria-hidden="true" className="size-5 justify-center p-0">
                                <TriangleAlert />
                            </Badge>
                        ) : (
                            // The icon's place, so the component names line up down the card.
                            <span aria-hidden="true" className="size-5 shrink-0" />
                        )}
                        <span aria-hidden="true" className="wrap-anywhere">
                            {line.component}
                        </span>
                        <span aria-hidden="true" className={cn('wrap-anywhere', line.critical ? 'font-semibold' : 'text-muted-foreground')}>
                            — {typeof line.units === 'number' ? `${line.units} ${line.units === 1 ? 'unit' : 'units'}` : line.text}
                        </span>
                    </li>
                ))}
            </ul>
        </article>
    );
}

/** Quantities, supply wording and critical flags remain server-owned; the page only lays them out. */
export default function DonationNeeds({ groups }: { groups: ScarcityGroup[] }) {
    const [expanded, setExpanded] = useState(false);
    const supplyListId = useId();
    const orderedGroups = [...groups].sort((a, b) => Number(b.critical) - Number(a.critical));
    const criticalCount = orderedGroups.filter((group) => group.critical).length;
    const visibleGroups = expanded ? orderedGroups : orderedGroups.slice(0, 3);
    const ExpandIcon = expanded ? ChevronUp : ChevronDown;

    return (
        <section aria-labelledby="donation-needs-title">
            <Card className="shadow-2xs">
                <CardHeader>
                    <CardTitle id="donation-needs-title" role="heading" aria-level={2}>
                        Donation needs
                    </CardTitle>
                    <CardDescription>Reported blood supply by blood type and component. Critical needs are shown first.</CardDescription>
                </CardHeader>
                <CardContent>
                    {orderedGroups.length === 0 ? (
                        <Empty>
                            <EmptyHeader>
                                <EmptyMedia variant="icon">
                                    <Droplets />
                                </EmptyMedia>
                                <EmptyTitle>No supply updates listed</EmptyTitle>
                                <EmptyDescription>
                                    No blood supply information is currently published here. Contact the facility to ask about current needs.
                                </EmptyDescription>
                            </EmptyHeader>
                        </Empty>
                    ) : (
                        <div className="flex flex-col gap-4">
                            <div className="flex flex-wrap items-center justify-between gap-3">
                                <div className="flex flex-wrap items-center gap-3">
                                    <p className="text-muted-foreground text-sm">
                                        {orderedGroups.length} blood {orderedGroups.length === 1 ? 'type' : 'types'}
                                    </p>
                                    {criticalCount > 0 && <Badge variant="destructive">{criticalCount} critical</Badge>}
                                </div>
                                {orderedGroups.length > 3 && (
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        aria-expanded={expanded}
                                        aria-controls={supplyListId}
                                        onClick={() => setExpanded((current) => !current)}
                                        className="ml-auto cursor-pointer"
                                    >
                                        {expanded ? 'Show fewer blood types' : 'View all blood types'}
                                        <ExpandIcon data-icon="inline-end" />
                                    </Button>
                                )}
                            </div>
                            <ul id={supplyListId} aria-label="Reported blood supply" role="list" className="grid items-stretch gap-3 md:grid-cols-3">
                                {visibleGroups.map((group) => (
                                    <li key={group.blood_type} role="listitem" className="min-w-0">
                                        <SupplyCard group={group} />
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}
                </CardContent>
            </Card>
        </section>
    );
}
