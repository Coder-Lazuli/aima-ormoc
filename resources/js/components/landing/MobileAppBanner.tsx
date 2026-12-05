import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Link } from '@inertiajs/react';
import { ArrowRight, Bell, CalendarDays, ChartNoAxesColumnIncreasing, Download, Droplet, Heart, MapPin } from 'lucide-react';
import { Kicker, Section, SectionDesc, SectionTitle } from './Section';

const FEATURES = [
    { icon: ChartNoAxesColumnIncreasing, title: 'Donation history', description: 'View your past donations and see your impact.' },
    { icon: Bell, title: 'Request alerts', description: 'Get notified when your blood type is needed.' },
    { icon: CalendarDays, title: 'Readiness reminders', description: 'Know when you can donate again.' },
];

export default function MobileAppBanner() {
    return (
        <>
            <Section id="mobile-app" className="py-16">
                <div className="border-primary/10 from-primary/5 via-background to-primary/10 grid items-center gap-10 overflow-hidden rounded-2xl border bg-linear-to-br p-6 sm:p-10 lg:grid-cols-[0.9fr_1.1fr] lg:gap-16 lg:p-14">
                    <div aria-label="Illustrative app preview" className="flex justify-center">
                        <div className="relative w-64 shrink-0 overflow-hidden rounded-[2.5rem] border-8 border-slate-950 bg-slate-50 p-4 text-slate-950 shadow-xl sm:w-72">
                            <div aria-hidden="true" className="absolute top-0 left-1/2 h-4 w-28 -translate-x-1/2 rounded-b-xl bg-slate-950" />
                            <div className="flex items-center justify-between pt-3 pb-6 text-xs font-semibold">
                                <span>9:41</span>
                                <span>5G</span>
                            </div>
                            <div className="mb-5 flex items-center gap-2 text-sm font-semibold">
                                <Droplet aria-hidden="true" className="text-primary size-5" /> Aima Ormoc
                            </div>
                            <div className="to-primary rounded-xl bg-linear-to-br from-rose-500 p-4 text-white">
                                <p className="text-xs">Total donations</p>
                                <div className="mt-2 flex items-center gap-3">
                                    <strong className="text-4xl">3</strong>
                                    <p className="text-xs">
                                        Last donation
                                        <br />
                                        Oct 12, 2024
                                    </p>
                                    <Heart aria-hidden="true" className="ml-auto size-9 fill-white/25" />
                                </div>
                            </div>
                            <div className="my-4 flex flex-col gap-2">
                                <div className="flex items-center gap-3 rounded-xl bg-white p-3 text-xs">
                                    <CalendarDays aria-hidden="true" className="size-5 text-amber-600" />
                                    <div>
                                        <p className="text-slate-500">Next eligible date</p>
                                        <p className="font-semibold">Staff screening required</p>
                                    </div>
                                </div>
                                <div className="flex items-center gap-3 rounded-xl bg-white p-3 text-xs">
                                    <Bell aria-hidden="true" className="size-5 text-emerald-600" />
                                    <div>
                                        <p className="font-semibold">Request alerts</p>
                                        <p className="text-slate-500">2 active alerts</p>
                                    </div>
                                </div>
                                <div className="flex items-center gap-3 rounded-xl bg-white p-3 text-xs">
                                    <MapPin aria-hidden="true" className="size-5 text-blue-600" />
                                    <div>
                                        <p className="font-semibold">Saved facilities</p>
                                        <p className="text-slate-500">3 locations</p>
                                    </div>
                                </div>
                            </div>
                            <p className="mb-3 text-xs font-semibold">Recent donations</p>
                            <div className="flex flex-col gap-2">
                                {['Oct 12, 2024', 'Jun 18, 2024'].map((date) => (
                                    <div key={date} className="flex items-center gap-3 rounded-xl bg-white p-3 text-xs">
                                        <Droplet aria-hidden="true" className="text-primary size-5" />
                                        <div>
                                            <p className="font-semibold">{date}</p>
                                            <p className="text-xs text-slate-500">Whole blood</p>
                                        </div>
                                    </div>
                                ))}
                            </div>
                            <div aria-hidden="true" className="mt-5 flex justify-around border-t border-slate-200 pt-3 text-xs text-slate-500">
                                <span className="text-primary">Home</span>
                                <span>Drives</span>
                                <span>Donations</span>
                                <span>More</span>
                            </div>
                        </div>
                    </div>
                    <div className="flex min-w-0 flex-col gap-6">
                        <div>
                            <Kicker>YOUR DONOR JOURNEY</Kicker>
                            <SectionTitle>Track your donor journey.</SectionTitle>
                            <SectionDesc>See your impact, get reminders, and stay updated on blood requests in Ormoc, wherever you are.</SectionDesc>
                        </div>
                        <div className="flex flex-col gap-3">
                            {FEATURES.map(({ icon: Icon, title, description }) => (
                                <Card key={title} size="sm" className="shadow-2xs data-[size=sm]:[--card-spacing:--spacing(4)]">
                                    <CardContent>
                                        <div className="flex items-start gap-4">
                                            <div className="bg-primary/5 text-primary grid size-11 shrink-0 place-items-center rounded-full">
                                                <Icon aria-hidden="true" className="size-5" />
                                            </div>
                                            <div>
                                                <h3 className="font-medium">{title}</h3>
                                                <p className="text-muted-foreground mt-1 text-sm">{description}</p>
                                            </div>
                                        </div>
                                    </CardContent>
                                </Card>
                            ))}
                        </div>
                        <div className="flex flex-wrap gap-3">
                            <Button asChild size="lg">
                                <Link href="/install-app">
                                    Learn about the app <ArrowRight aria-hidden="true" />
                                </Link>
                            </Button>
                            <Button disabled variant="outline" size="lg">
                                <Download aria-hidden="true" /> Download app
                            </Button>
                        </div>
                        <p className="text-muted-foreground text-xs">Illustrative app preview. App download is not yet available.</p>
                    </div>
                </div>
            </Section>
            <Section aria-labelledby="final-cta-title" className="py-16">
                <div className="bg-primary text-primary-foreground grid overflow-hidden rounded-xl md:grid-cols-2">
                    <div className="flex flex-col items-start justify-center gap-5 p-6 sm:p-12">
                        <SectionTitle id="final-cta-title" className="mb-0">
                            Ready to make a difference
                        </SectionTitle>
                        <p className="max-w-lg text-base leading-relaxed">
                            Join the next blood drive or visit a blood bank near you. We'll keep you updated. No account required.
                        </p>
                        <Button asChild variant="secondary" size="lg">
                            <Link href={route('blood-drives.index')}>
                                <CalendarDays aria-hidden="true" /> Find a blood drive <ArrowRight aria-hidden="true" />
                            </Link>
                        </Button>
                    </div>
                    <img
                        src="/images/landing/community-donors.jpg"
                        alt="Community members supporting one another"
                        loading="lazy"
                        decoding="async"
                        className="h-64 w-full object-cover md:h-full"
                    />
                </div>
            </Section>
        </>
    );
}
