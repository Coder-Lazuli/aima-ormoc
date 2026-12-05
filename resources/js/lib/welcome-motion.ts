import { gsap } from 'gsap';
import { ScrollTrigger } from 'gsap/ScrollTrigger';

/** Animate only the welcome page; reverting restores styles and removes its scroll triggers. */
export function animateWelcome(root: HTMLElement): () => void {
    gsap.registerPlugin(ScrollTrigger);

    const media = gsap.matchMedia();

    media.add(
        '(prefers-reduced-motion: no-preference)',
        () => {
            const hero = root.querySelector('[data-welcome-hero]');

            if (hero && hero.getBoundingClientRect().bottom > 0) {
                gsap.timeline({ defaults: { duration: 0.65, ease: 'power3.out', clearProps: 'opacity,transform' } })
                    .from('[data-welcome-hero-backdrop]', { scale: 1.04, duration: 1 }, 0)
                    .from('[data-welcome-hero-line]', { y: 24, opacity: 0.2, stagger: 0.12 }, 0)
                    .from('[data-welcome-hero-copy]', { y: 12, opacity: 0.2 }, 0.16)
                    .from('[data-welcome-hero-actions]', { y: 12, opacity: 0.2, duration: 0.5 }, 0.28);
            }

            const cards = root.querySelectorAll<HTMLElement>('[data-slot="card"]');
            const statisticValues = Array.from(root.querySelectorAll<HTMLElement>('[data-blood-needs-value]'), (element) => ({
                element,
                text: element.textContent ?? '',
            }));

            statisticValues.forEach(({ element, text }, index) => {
                const card = element.closest<HTMLElement>('[data-slot="card"]');

                if (!card || card.getBoundingClientRect().top < 0) {
                    return;
                }

                const counter = { value: 0 };
                const prefix = text.replace(/[\d,]/g, '');

                gsap.timeline({
                    scrollTrigger: {
                        trigger: card,
                        start: 'clamp(top 92%)',
                        once: true,
                    },
                })
                    .from(
                        card,
                        { y: 24, scale: 0.98, autoAlpha: 0.2, duration: 0.6, ease: 'power3.out', clearProps: 'opacity,visibility,transform' },
                        index * 0.1,
                    )
                    .to(
                        counter,
                        {
                            value: Number(text.replace(/\D/g, '')),
                            duration: 1,
                            ease: 'power2.out',
                            onUpdate: () => {
                                element.textContent = prefix + Math.round(counter.value).toLocaleString('en-US');
                            },
                        },
                        index * 0.1,
                    );
            });

            cards.forEach((card) => {
                if (
                    card.querySelector('[data-blood-needs-value]') ||
                    card.parentElement?.closest('[data-slot="card"]') ||
                    card.getBoundingClientRect().top < 0
                ) {
                    return;
                }

                gsap.from(card, {
                    y: 20,
                    opacity: 0.3,
                    duration: 0.55,
                    ease: 'power3.out',
                    clearProps: 'opacity,transform',
                    scrollTrigger: {
                        trigger: card,
                        start: 'clamp(top 92%)',
                        once: true,
                    },
                });
            });

            const storyImage = root.querySelector('[data-welcome-story-image]');

            if (storyImage) {
                gsap.from(storyImage, {
                    scale: 1.06,
                    duration: 0.85,
                    ease: 'power2.out',
                    clearProps: 'transform',
                    scrollTrigger: {
                        trigger: storyImage.parentElement,
                        start: 'clamp(top 85%)',
                        once: true,
                    },
                });
            }

            return () => {
                statisticValues.forEach(({ element, text }) => {
                    element.textContent = text;
                });
            };
        },
        root,
    );

    return () => media.revert();
}
