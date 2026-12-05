import { Button } from '@/components/ui/button';
import { Item, ItemContent, ItemDescription, ItemTitle } from '@/components/ui/item';
import {
    NavigationMenu,
    NavigationMenuContent,
    NavigationMenuItem,
    NavigationMenuLink,
    NavigationMenuList,
    NavigationMenuTrigger,
} from '@/components/ui/navigation-menu';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle, SheetTrigger } from '@/components/ui/sheet';
import { followBrowserLink } from '@/lib/browser-links';
import { cn, scrollToSection } from '@/lib/utils';
import type { SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/react';
import { ArrowRight, Menu, UserRound } from 'lucide-react';
import { type ComponentPropsWithoutRef, useEffect, useState } from 'react';
import { SHELL_WIDTH } from './Section';

type NavItem = { label: string; href: string; id?: string; description?: string };

const PRIMARY_ITEMS: NavItem[] = [
    { label: 'Home', href: '/', id: 'top' },
    { label: 'Open requests', href: '/requests' },
    { label: 'Facilities', href: '/facilities' },
    { label: 'Blood Drives', href: '/blood-drives' },
];

const NAV_GROUPS = [
    {
        label: 'Donating',
        items: [
            { label: 'Donation Guide', href: '/donation-guide', description: 'Prepare for your visit' },
            { label: 'FAQ', href: '/faq', description: 'Answers to common donation questions' },
        ],
    },
    {
        label: 'About & Help',
        items: [
            { label: 'About Us', href: '/about-us', description: 'Learn about Aima Ormoc' },
            { label: 'Mobile app availability', href: '/install-app', description: 'Check app access and installation information' },
        ],
    },
];

export default function Header() {
    const [open, setOpen] = useState(false);
    const [activeMenu, setActiveMenu] = useState('');
    const {
        url,
        props: { auth },
    } = usePage<{ auth?: SharedData['auth'] }>();
    const pathname = url.split(/[?#]/)[0];

    useEffect(() => {
        const onResize = () => {
            if (window.matchMedia('(min-width: 980px)').matches) {
                setOpen(false);
            } else {
                setActiveMenu('');
            }
        };
        window.addEventListener('resize', onResize);
        return () => window.removeEventListener('resize', onResize);
    }, []);

    const handleNavClick = (item: NavItem) => (event: React.MouseEvent) => {
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button > 0) {
            return;
        }
        setOpen(false);
        setActiveMenu('');
        if (pathname === '/' && item.id) {
            event.preventDefault();
            scrollToSection(item.id);
        }
    };

    const isCurrent = (item: NavItem) =>
        item.href === '/' ? pathname === '/' : item.id ? url === item.href : pathname === item.href || pathname.startsWith(`${item.href}/`);

    const account = auth?.user
        ? { label: 'My Account', href: route('filament.donor.home') }
        : { label: 'Donor sign in', href: route('filament.donor.auth.login') };

    return (
        <header id="top" className="bg-background/95 fixed inset-x-0 top-0 z-50 border-b shadow-[0_1px_4px_rgb(0_0_0/0.03)] backdrop-blur-md">
            <div className={cn('flex min-h-18.5 items-center justify-between gap-4', SHELL_WIDTH)}>
                <Link
                    href={route('home')}
                    aria-label="Aima Ormoc — home"
                    className="focus-visible:outline-primary flex shrink-0 items-center gap-3 rounded-sm focus-visible:outline-2 focus-visible:outline-offset-4"
                >
                    <img src="/images/brand/aima-logo.png" alt="" className="size-9 object-contain" />
                    <span className="font-heading text-xl font-bold tracking-tight">Aima Ormoc</span>
                </Link>

                <div className="hidden items-center gap-4 min-[980px]:flex">
                    <NavigationMenu viewport={false} aria-label="Primary Navigation" value={activeMenu} onValueChange={setActiveMenu}>
                        <NavigationMenuList>
                            {PRIMARY_ITEMS.map((item) => (
                                <NavigationMenuItem key={item.href}>
                                    <NavigationMenuLink asChild active={isCurrent(item)}>
                                        <Link href={item.href} onClick={handleNavClick(item)}>
                                            {item.label}
                                        </Link>
                                    </NavigationMenuLink>
                                </NavigationMenuItem>
                            ))}
                            {NAV_GROUPS.map((group) => (
                                <NavigationMenuItem key={group.label} value={group.label}>
                                    <NavigationMenuTrigger>
                                        {group.label}
                                        {group.items.some(isCurrent) && (
                                            <span className="bg-primary size-1.5 rounded-full" aria-label="Current section" />
                                        )}
                                    </NavigationMenuTrigger>
                                    <NavigationMenuContent className="right-0 left-auto">
                                        <ul className="grid w-80">
                                            {group.items.map((item) => (
                                                <ListItem
                                                    key={item.href}
                                                    title={item.label}
                                                    href={item.href}
                                                    active={isCurrent(item)}
                                                    onNavigate={handleNavClick(item)}
                                                >
                                                    {item.description}
                                                </ListItem>
                                            ))}
                                        </ul>
                                    </NavigationMenuContent>
                                </NavigationMenuItem>
                            ))}
                        </NavigationMenuList>
                    </NavigationMenu>
                    <Button asChild size="default">
                        <Link onClick={followBrowserLink} href={account.href}>
                            <UserRound />
                            {account.label}
                        </Link>
                    </Button>
                </div>

                <Sheet open={open} onOpenChange={setOpen}>
                    <SheetTrigger asChild>
                        <Button variant="outline" size="icon" className="min-[980px]:hidden" aria-label="Toggle mobile menu" aria-expanded={open}>
                            <Menu />
                        </Button>
                    </SheetTrigger>
                    <SheetContent side="right">
                        <SheetHeader>
                            <SheetTitle>Menu</SheetTitle>
                            <SheetDescription>Find a place to donate and prepare for your visit.</SheetDescription>
                        </SheetHeader>
                        <nav aria-label="Mobile Navigation" className="flex min-h-0 flex-1 flex-col gap-3 overflow-y-auto px-3 pb-4">
                            <ul>
                                {PRIMARY_ITEMS.map((item) => (
                                    <li key={item.href}>
                                        <Item asChild size="xs" variant={isCurrent(item) ? 'muted' : 'default'}>
                                            <Link href={item.href} onClick={handleNavClick(item)} aria-current={isCurrent(item) ? 'page' : undefined}>
                                                <ItemContent>
                                                    <ItemTitle>{item.label}</ItemTitle>
                                                </ItemContent>
                                                <ArrowRight className="text-muted-foreground size-4" aria-hidden="true" />
                                            </Link>
                                        </Item>
                                    </li>
                                ))}
                            </ul>
                            {NAV_GROUPS.map((group) => (
                                <section key={group.label} aria-label={group.label} className="flex flex-col gap-1 border-t pt-3">
                                    <h2 className="text-muted-foreground px-3.5 text-sm font-medium">{group.label}</h2>
                                    <ul>
                                        {group.items.map((item) => (
                                            <li key={item.href}>
                                                <Item asChild size="xs" variant={isCurrent(item) ? 'muted' : 'default'}>
                                                    <Link
                                                        href={item.href}
                                                        onClick={handleNavClick(item)}
                                                        aria-current={isCurrent(item) ? 'page' : undefined}
                                                    >
                                                        <ItemContent>
                                                            <ItemTitle>{item.label}</ItemTitle>
                                                            <ItemDescription>{item.description}</ItemDescription>
                                                        </ItemContent>
                                                    </Link>
                                                </Item>
                                            </li>
                                        ))}
                                    </ul>
                                </section>
                            ))}
                        </nav>
                        <div className="shrink-0 border-t p-4">
                            <Button asChild variant="outline" className="w-full">
                                <Link onClick={followBrowserLink} href={account.href}>
                                    <UserRound />
                                    {account.label}
                                </Link>
                            </Button>
                        </div>
                    </SheetContent>
                </Sheet>
            </div>
        </header>
    );
}

function ListItem({
    title,
    children,
    href,
    active,
    onNavigate,
    ...props
}: ComponentPropsWithoutRef<'li'> & {
    title: string;
    href: string;
    active: boolean;
    onNavigate: ComponentPropsWithoutRef<typeof Link>['onClick'];
}) {
    return (
        <li {...props}>
            <NavigationMenuLink asChild active={active}>
                <Link href={href} onClick={onNavigate}>
                    <div className="flex flex-col gap-1 text-sm">
                        <div className="leading-none font-medium">{title}</div>
                        <div className="text-muted-foreground line-clamp-2">{children}</div>
                    </div>
                </Link>
            </NavigationMenuLink>
        </li>
    );
}
