import type { PendingVisit } from '@inertiajs/core';
import { router } from '@inertiajs/react';

interface NavigationNotice {
    title: string;
    description: string;
    canRetry: boolean;
    isError?: boolean;
}

export interface PublicNavigationState {
    pending: boolean;
    slow: boolean;
    notice: NavigationNotice | null;
}

/** Keep failed public reads recoverable without replacing the visitor's current page. */
export function watchPublicNavigation(update: (state: PublicNavigationState) => void) {
    let active: PendingVisit | null = null;
    let failed: PendingVisit | null = null;
    let timer: ReturnType<typeof setTimeout>;
    let state: PublicNavigationState = { pending: false, slow: false, notice: null };

    function publish(next: PublicNavigationState) {
        state = next;
        update(state);
    }

    function fail(notice: NavigationNotice) {
        clearTimeout(timer);
        failed = notice.canRetry ? active : null;
        publish({ pending: false, slow: false, notice });
    }

    function offline() {
        if (active && state.pending) {
            failed = active;
        }
        clearTimeout(timer);
        publish({
            pending: false,
            slow: false,
            notice: {
                title: "You're offline",
                description: 'You can keep reading this page. Reconnect before trying to load another page.',
                canRetry: false,
                isError: false,
            },
        });
        if (active) {
            router.cancel();
        }
    }

    function online() {
        if (failed) {
            publish({
                pending: false,
                slow: false,
                notice: {
                    title: 'Connection restored',
                    description: 'Try loading the page again when you are ready.',
                    canRetry: true,
                    isError: false,
                },
            });
        } else {
            publish({ pending: false, slow: false, notice: null });
        }
    }

    const removeListeners = [
        router.on('start', ({ detail: { visit } }) => {
            if (visit.method !== 'get' || visit.prefetch) {
                return;
            }
            clearTimeout(timer);
            active = visit;
            failed = null;
            publish({ pending: true, slow: false, notice: null });
            timer = setTimeout(() => publish({ ...state, slow: true }), 8000);
        }),
        router.on('finish', ({ detail: { visit } }) => {
            if (visit !== active) {
                return;
            }
            clearTimeout(timer);
            active = null;
            publish({ ...state, pending: false, slow: false });
        }),
        router.on('navigate', () => {
            if (active) {
                return;
            }
            clearTimeout(timer);
            failed = null;
            publish({ pending: false, slow: false, notice: null });
        }),
        router.on('exception', (event) => {
            if (!active) {
                return;
            }
            event.preventDefault();
            if (!navigator.onLine) {
                offline();
                return;
            }
            fail({
                title: "Couldn't load the page",
                description: 'The page could not be loaded. Check your connection and try again.',
                canRetry: true,
            });
        }),
        router.on('invalid', (event) => {
            if (!active) {
                return;
            }
            event.preventDefault();
            const status = event.detail.response.status;
            const notices: Record<number, NavigationNotice> = {
                403: {
                    title: "Can't open this page",
                    description: 'This page is not available to you. Choose another public page below.',
                    canRetry: false,
                },
                404: {
                    title: 'Page unavailable',
                    description: 'The link may be out of date, or this information is no longer public. Browse other donation opportunities below.',
                    canRetry: false,
                },
                419: { title: 'This page expired', description: 'Reload this page before trying again.', canRetry: true },
                429: { title: 'Too many requests', description: 'Please wait before trying again. You can keep reading this page.', canRetry: true },
                503: {
                    title: 'Service temporarily unavailable',
                    description: 'Please try again later. You can keep reading this page.',
                    canRetry: true,
                },
            };
            fail(
                notices[status] ?? {
                    title: "Couldn't load the page",
                    description: 'The server did not return the page. Try again in a moment.',
                    canRetry: true,
                },
            );
        }),
        router.on('error', ({ detail: { errors } }) => {
            if (!active) {
                return;
            }
            const message = Object.values(errors)
                .flat()
                .find((error) => typeof error === 'string');
            fail({ title: 'Check your search or filters', description: message ?? 'Adjust your search or filters and try again.', canRetry: false });
        }),
    ];

    window.addEventListener('offline', offline);
    window.addEventListener('online', online);
    if (!navigator.onLine) {
        offline();
    }

    return {
        retry() {
            if (failed && state.notice?.canRetry && navigator.onLine) {
                router.get(failed.url, failed.data, { preserveState: true, preserveScroll: true });
            }
        },
        cancel() {
            router.cancel();
        },
        dismiss() {
            publish({ ...state, notice: null });
        },
        dispose() {
            clearTimeout(timer);
            removeListeners.forEach((remove) => remove());
            window.removeEventListener('offline', offline);
            window.removeEventListener('online', online);
        },
    };
}
