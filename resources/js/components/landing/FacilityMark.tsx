import { cn } from '@/lib/utils';
import { useState } from 'react';

/**
 * B99: a facility as its mark: its uploaded logo in a rounded square, or its initials when staff have not uploaded
 * one or the file will not load, never a broken-image mark. One component for every public page, fed from the
 * server's `logo_url` and `initials` for the facility, so the pages cannot disagree about it.
 */
export default function FacilityMark({ logoUrl, initials, className }: { logoUrl: string | null; initials: string; className?: string }) {
    const [failedLogo, setFailedLogo] = useState<string | null>(null);

    if (logoUrl && logoUrl !== failedLogo) {
        return (
            <img
                src={logoUrl}
                alt=""
                width={96}
                height={96}
                loading="lazy"
                onError={() => setFailedLogo(logoUrl)}
                className={cn('shrink-0 rounded-xl bg-white object-contain', className)}
            />
        );
    }

    return (
        <span
            aria-hidden="true"
            className={cn('bg-muted/40 text-foreground border-border/50 grid shrink-0 place-items-center rounded-xl border font-semibold', className)}
        >
            {initials}
        </span>
    );
}
