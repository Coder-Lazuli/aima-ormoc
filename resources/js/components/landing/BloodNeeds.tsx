import { Card, CardContent } from '@/components/ui/card';
import { cn } from '@/lib/utils';
import { BriefcaseMedicalIcon, Syringe, TrendingDown, Users } from 'lucide-react';
import { Section, SectionDesc, SectionTitle } from './Section';

const STATS = [
    { label: 'Ormoc City population', value: '≈239,600', emphasis: false, icon: Users },
    { label: 'Blood units needed per year', value: '2,396', emphasis: true, icon: BriefcaseMedicalIcon },
    { label: 'Blood units needed per month', value: '200', emphasis: false, icon: Syringe },
];

export default function BloodNeeds() {
    return (
        <Section aria-labelledby="blood-needs-title" className="flex flex-col gap-10 py-16 sm:gap-12">
            <div className="mx-auto max-w-3xl text-center">
                <SectionTitle id="blood-needs-title">
                    Ormoc&apos;s blood supply remains low
                    <TrendingDown aria-hidden="true" className="ml-3 inline-block size-8 align-middle text-red-700 sm:size-10 dark:text-red-300" />
                </SectionTitle>
                <SectionDesc className="mx-auto max-w-xl dark:text-slate-300">
                    Local facilities struggle to find and retain donors. Based on local blood bank reports in 2026.
                </SectionDesc>
            </div>

            <div className="grid gap-4 md:grid-cols-3 lg:gap-6">
                {STATS.map(({ label, value, emphasis, icon: Icon }) => (
                    <Card
                        key={label}
                        className={cn(
                            'shadow-2xs [--card-spacing:--spacing(6)]',
                            emphasis ? 'bg-rose-50 dark:bg-rose-950/30' : 'bg-slate-50 dark:bg-slate-900',
                        )}
                    >
                        <CardContent>
                            <dl className="flex flex-col gap-8">
                                <dt className="text-muted-foreground flex items-center justify-between gap-3">
                                    {label}
                                    <Icon aria-hidden="true" className="size-5 shrink-0" />
                                </dt>
                                <dd
                                    className={`leading-none font-medium tracking-tight tabular-nums ${emphasis ? 'text-4xl text-rose-700 lg:text-5xl dark:text-rose-300' : 'text-foreground text-3xl lg:text-4xl'}`}
                                >
                                    <span className="sr-only">{value}</span>
                                    <span aria-hidden="true" data-blood-needs-value>
                                        {value}
                                    </span>
                                </dd>
                            </dl>
                        </CardContent>
                    </Card>
                ))}
            </div>
        </Section>
    );
}
