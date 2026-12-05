import { type ClassValue, clsx } from 'clsx';
import { ScrollSmoother } from 'gsap/ScrollSmoother';
import { twMerge } from 'tailwind-merge';

export function cn(...inputs: ClassValue[]) {
    return twMerge(clsx(inputs));
}

export function scrollToSection(id: string): void {
    if (typeof document === 'undefined') return;
    const el = document.getElementById(id);
    if (!el) return;
    const smoother = ScrollSmoother.get();
    if (smoother) {
        smoother.scrollTo(id === 'top' ? 0 : el, true, 'top 75px');
    } else {
        const behavior = window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth';
        if (id === 'top') {
            window.scrollTo({ top: 0, behavior });
        } else {
            el.scrollIntoView({ behavior, block: 'start' });
        }
    }
}
