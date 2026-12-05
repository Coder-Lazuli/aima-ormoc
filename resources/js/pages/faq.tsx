import PublicLayout from '@/components/landing/PublicLayout';
import { PageTitle, Section, SHELL_WIDTH } from '@/components/landing/Section';
import { Accordion, AccordionContent, AccordionItem, AccordionTrigger } from '@/components/ui/accordion';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Empty, EmptyContent, EmptyDescription, EmptyHeader, EmptyMedia, EmptyTitle } from '@/components/ui/empty';
import { InputGroup, InputGroupAddon, InputGroupButton, InputGroupInput } from '@/components/ui/input-group';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { faqs } from '@/lib/landingData';
import { cn } from '@/lib/utils';
import { Link } from '@inertiajs/react';
import { ArrowRight, HelpCircle, Search, ShieldCheck, X } from 'lucide-react';
import { useState } from 'react';

const CATEGORIES = ['ALL', 'Eligibility', 'Donation Process', 'Safety & Health', 'Donor Accounts'] as const;
const OPEN_BY_DEFAULT = ['faq-1', 'faq-3'];

/** Category and search filtering, hoisted so the behaviour is testable without a browser. */
export function filterFaqs(category: string, search: string) {
    return faqs.filter((faq) => {
        const matchesCategory = category === 'ALL' || faq.category === category;
        const matchesSearch = faq.question.toLowerCase().includes(search.toLowerCase()) || faq.answer.toLowerCase().includes(search.toLowerCase());
        return matchesCategory && matchesSearch;
    });
}

export default function FaqPage() {
    const [activeCategory, setActiveCategory] = useState<string>('ALL');
    const [search, setSearch] = useState('');

    const filteredFaqs = filterFaqs(activeCategory, search);
    const hasFilters = activeCategory !== 'ALL' || search !== '';

    function resetFilters() {
        setSearch('');
        setActiveCategory('ALL');
    }

    return (
        <PublicLayout
            title="Frequently Asked Questions (FAQ)"
            description="Everything you need to know about blood donation eligibility, safety protocols, health checks, and getting your Aima Ormoc donor account."
        >
            <header className={cn(SHELL_WIDTH, 'border-b pt-10 pb-8 sm:pt-12')}>
                <div className="max-w-3xl">
                    <PageTitle>Frequently Asked Questions</PageTitle>
                    <p className="text-muted-foreground max-w-2xl text-base leading-relaxed">
                        Quick answers about donor eligibility, preparing for donation day, safety, and your donor account.
                    </p>
                </div>
            </header>

            <Section className="py-8 sm:py-10">
                <div className="grid gap-8 lg:grid-cols-[minmax(0,16rem)_minmax(0,1fr)] lg:items-start lg:gap-12">
                    <div className="flex flex-col gap-4 lg:sticky lg:top-24">
                        <InputGroup>
                            <InputGroupAddon>
                                <Search aria-hidden="true" />
                            </InputGroupAddon>
                            <InputGroupInput
                                type="text"
                                placeholder="Search questions…"
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                aria-label="Search FAQs"
                            />
                            {search && (
                                <InputGroupAddon align="inline-end">
                                    <InputGroupButton size="icon-sm" variant="ghost" aria-label="Clear search" onClick={() => setSearch('')}>
                                        <X />
                                    </InputGroupButton>
                                </InputGroupAddon>
                            )}
                        </InputGroup>

                        <div className="flex flex-col gap-2">
                            <p id="faq-topics" className="text-muted-foreground text-xs font-medium">
                                Filter by topic
                            </p>
                            <ToggleGroup
                                type="single"
                                value={activeCategory}
                                onValueChange={(value) => setActiveCategory(value || 'ALL')}
                                aria-labelledby="faq-topics"
                                variant="outline"
                                size="sm"
                                className="flex-wrap"
                            >
                                {CATEGORIES.map((category) => (
                                    <ToggleGroupItem key={category} value={category}>
                                        {category === 'ALL' ? 'All questions' : category}
                                    </ToggleGroupItem>
                                ))}
                            </ToggleGroup>
                        </div>

                        {hasFilters && (
                            <Button type="button" variant="secondary" size="sm" onClick={resetFilters} className="self-start">
                                <X aria-hidden="true" data-icon="inline-start" />
                                Clear filters
                            </Button>
                        )}
                    </div>

                    <div className="min-w-0">
                        <p role="status" className="text-muted-foreground mb-4 text-sm">
                            {filteredFaqs.length} of {faqs.length} questions
                        </p>

                        {filteredFaqs.length === 0 ? (
                            <Empty>
                                <EmptyHeader>
                                    <EmptyMedia variant="icon">
                                        <HelpCircle aria-hidden="true" />
                                    </EmptyMedia>
                                    <EmptyTitle>No matching questions</EmptyTitle>
                                    <EmptyDescription>
                                        Nothing matches your search{activeCategory !== 'ALL' ? ` in ${activeCategory}` : ''}. Try a different term or
                                        show every question.
                                    </EmptyDescription>
                                </EmptyHeader>
                                <EmptyContent>
                                    <Button type="button" variant="outline" size="sm" onClick={resetFilters}>
                                        Show all questions
                                    </Button>
                                </EmptyContent>
                            </Empty>
                        ) : (
                            <Accordion type="multiple" defaultValue={OPEN_BY_DEFAULT} className="w-full">
                                {filteredFaqs.map((faq) => (
                                    <AccordionItem key={faq.id} value={faq.id}>
                                        {/* This registry's AccordionTrigger ships `outline-none` with no focus ring of its own. */}
                                        <AccordionTrigger className="focus-visible:outline-primary focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-solid">
                                            <span className="flex flex-col items-start gap-1.5 pr-3 sm:flex-row sm:items-center sm:gap-3">
                                                <span>{faq.question}</span>
                                            </span>
                                        </AccordionTrigger>
                                        <AccordionContent className="text-muted-foreground max-w-2xl">{faq.answer}</AccordionContent>
                                    </AccordionItem>
                                ))}
                            </Accordion>
                        )}

                        <Card className="mt-10 shadow-2xs">
                            <CardContent className="flex flex-col gap-4">
                                <div className="flex items-start gap-3">
                                    <span className="bg-primary/10 text-primary grid size-10 shrink-0 place-items-center rounded-full">
                                        <ShieldCheck className="size-5" aria-hidden="true" />
                                    </span>
                                    <div className="max-w-xl">
                                        <h2 className="font-heading text-base font-semibold">Still have questions?</h2>
                                        <p className="text-muted-foreground mt-1 text-sm leading-relaxed">
                                            Blood banks and donation stations publish verified contact details. Confirm the schedule with a listed
                                            facility before visiting.
                                        </p>
                                    </div>
                                </div>

                                <div className="flex flex-wrap gap-2 pl-13">
                                    <Button asChild variant="secondary" size="sm">
                                        <Link href={route('facilities.index')}>Find facility contacts</Link>
                                    </Button>
                                    <Button asChild variant="outline" size="sm">
                                        <Link href={route('donation-guide')}>
                                            Donation guide
                                            <ArrowRight aria-hidden="true" data-icon="inline-end" />
                                        </Link>
                                    </Button>
                                </div>
                            </CardContent>
                        </Card>
                    </div>
                </div>
            </Section>
        </PublicLayout>
    );
}
