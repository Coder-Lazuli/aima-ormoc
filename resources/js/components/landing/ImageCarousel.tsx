import { communityImages, type CommunityImageSlot } from '@/lib/landingData';
import { cn } from '@/lib/utils';
import { ChevronLeft, ChevronRight, Pause, Play } from 'lucide-react';
import { useEffect, useState } from 'react';

interface ImageCarouselProps {
    images?: readonly CommunityImageSlot[];
    intervalMs?: number;
    showDetails?: boolean;
}

export default function ImageCarousel({ images = communityImages, intervalMs = 2000, showDetails = true }: ImageCarouselProps) {
    const [index, setIndex] = useState(0);
    const [isPaused, setIsPaused] = useState(false);
    const total = images.length;

    useEffect(() => {
        if (total <= 1 || isPaused) return undefined;
        if (typeof window !== 'undefined' && window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            return undefined;
        }

        const timer = window.setInterval(() => {
            setIndex((prev) => (prev + 1) % total);
        }, intervalMs);

        return () => window.clearInterval(timer);
    }, [total, isPaused, intervalMs]);

    const prev = () => setIndex((v) => (v - 1 + total) % total);
    const next = () => setIndex((v) => (v + 1) % total);

    if (total === 0) return null;

    const current = images[index];

    return (
        <div
            onMouseEnter={() => setIsPaused(true)}
            onMouseLeave={() => setIsPaused(false)}
            className="bg-muted relative aspect-video overflow-hidden rounded-[20px] border shadow-2xs"
        >
            {images.map((slot, idx) => (
                <div
                    key={slot.url || idx}
                    className={cn(
                        'absolute inset-0 transition-[opacity,transform] duration-700 ease-out',
                        idx === index ? 'scale-100 opacity-100' : 'pointer-events-none scale-[1.03] opacity-0',
                    )}
                >
                    <img
                        src={slot.url}
                        alt={slot.alt ?? 'Facility snapshot'}
                        loading="lazy"
                        className="size-full object-cover"
                        onError={(e) => {
                            // Fallback placeholder gradient if image URL is missing
                            e.currentTarget.style.display = 'none';
                        }}
                    />
                </div>
            ))}

            <div className="pointer-events-none absolute inset-0 bg-[linear-gradient(180deg,rgb(7_16_20/0.2)_0%,transparent_40%,rgb(7_16_20/0.85)_100%)]" />

            {showDetails && current && (
                <div className="pointer-events-none absolute inset-x-6 bottom-[60px] z-10">
                    {current.title && (
                        <div className="font-heading mb-1 text-lg font-bold text-[#f4f0e8] [text-shadow:0_2px_8px_rgb(0_0_0/0.7)]">
                            {current.title}
                        </div>
                    )}
                    {current.caption && (
                        <div className="max-w-[540px] text-sm leading-[1.45] text-[rgb(244_240_232/0.82)] [text-shadow:0_2px_6px_rgb(0_0_0/0.8)]">
                            {current.caption}
                        </div>
                    )}
                </div>
            )}

            <div className="absolute inset-x-5 bottom-4 z-20 flex items-center justify-between">
                <div className="flex items-center gap-1.5">
                    {images.map((_, idx) => (
                        <button
                            key={idx}
                            type="button"
                            aria-label={`Go to photo ${idx + 1}`}
                            onClick={() => setIndex(idx)}
                            className={cn(
                                'h-[5px] rounded-full border-0 transition-all duration-300',
                                idx === index ? 'w-6 bg-[#ff6b68] shadow-[0_0_10px_rgb(255_107_104/0.6)]' : 'w-2 bg-white/25',
                            )}
                        />
                    ))}

                    <button
                        type="button"
                        onClick={() => setIsPaused((v) => !v)}
                        aria-label={isPaused ? 'Resume auto-play' : 'Pause auto-play'}
                        className="ml-2 grid place-items-center border-0 bg-transparent p-1 text-[#94a3b8]"
                    >
                        {isPaused ? <Play className="size-3" /> : <Pause className="size-3" />}
                    </button>
                </div>

                <div className="flex gap-2">
                    <button
                        type="button"
                        onClick={prev}
                        aria-label="Previous photo"
                        className="grid size-[34px] place-items-center rounded-full border border-white/30 bg-[rgb(7_16_20/0.65)] text-[#f4f0e8] backdrop-blur transition-all"
                    >
                        <ChevronLeft className="size-4" />
                    </button>
                    <button
                        type="button"
                        onClick={next}
                        aria-label="Next photo"
                        className="grid size-[34px] place-items-center rounded-full border border-white/30 bg-[rgb(7_16_20/0.65)] text-[#f4f0e8] backdrop-blur transition-all"
                    >
                        <ChevronRight className="size-4" />
                    </button>
                </div>
            </div>
        </div>
    );
}
