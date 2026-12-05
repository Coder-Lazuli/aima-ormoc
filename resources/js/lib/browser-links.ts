import type { MouseEvent } from 'react';

/** Inertia 2.0 rewrites non-HTTP schemes; retain them on the rendered link. */
export function preserveBrowserHref(href: string): (element: unknown) => void {
    return (element: unknown): void => {
        if (element instanceof HTMLAnchorElement) {
            element.setAttribute('href', href);
        }
    };
}

/** Keep browser destinations out of Inertia's page-request lifecycle. */
export function followBrowserLink(event: MouseEvent<Element>): void {
    if (event.defaultPrevented || event.button !== 0 || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) {
        return;
    }

    const href = event.currentTarget.getAttribute('href');

    if (!href) {
        return;
    }

    event.preventDefault();

    if (event.currentTarget.getAttribute('target') === '_blank') {
        window.open(href, '_blank', 'noopener,noreferrer');
    } else {
        window.location.assign(href);
    }
}
