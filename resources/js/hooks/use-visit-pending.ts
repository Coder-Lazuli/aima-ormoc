import type { PendingVisit } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';

/** Include searches, pagination and retries in a directory's pending feedback. */
export function useVisitPending() {
    const [pending, setPending] = useState(false);

    useEffect(() => {
        let active: PendingVisit | null = null;
        const removeStart = router.on('start', ({ detail: { visit } }) => {
            if (visit.method === 'get' && !visit.prefetch) {
                active = visit;
                setPending(true);
            }
        });
        const removeFinish = router.on('finish', ({ detail: { visit } }) => {
            if (visit === active) {
                active = null;
                setPending(false);
            }
        });
        return () => {
            removeStart();
            removeFinish();
        };
    }, []);

    return pending;
}
