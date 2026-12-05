/*
 * R6.1 (B176, B178): the service worker that receives a person's push notifications in the browser, with the site closed, for the
 * donor, facility and administrator panels alike.
 *
 * A push says only that there is a new notification, and which page to open (the server's own, never the notice's
 * text). It is not shown while a tab of this site is on screen, since the bell there updates itself. It has no fetch
 * handler: it cannot touch how any page loads.
 */
self.addEventListener('install', () => {
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(self.clients.claim());
});

self.addEventListener('push', (event) => {
    let data = {};

    try {
        data = event.data ? event.data.json() : {};
    } catch (error) {
        data = {};
    }

    event.waitUntil((async () => {
        const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });

        if (windows.some((client) => client.visibilityState === 'visible')) {
            return;
        }

        await self.registration.showNotification(data.title || 'AIMA Ormoc', {
            body: data.body || 'You have a new notification.',
            icon: '/images/brand/aima-logo-160.png',
            tag: data.notification_id ? `notice-${data.notification_id}` : 'notice',
            data: { url: typeof data.url === 'string' ? data.url : '/' },
        });
    })());
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();

    // Only a path on this site is opened, whatever the push said.
    let target = new URL('/', self.location.origin);

    try {
        const requested = new URL(event.notification.data?.url ?? '/', self.location.origin);

        if (requested.origin === self.location.origin) {
            target = requested;
        }
    } catch (error) {
        // Keep the site's front page.
    }

    // An open window of the same panel (its first path segment: /donor, /facility, /admin) is reused rather than a new one opened.
    const panel = target.pathname.split('/')[1] ?? '';

    event.waitUntil((async () => {
        const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
        const open = panel === '' ? undefined : windows.find((client) => new URL(client.url).pathname.split('/')[1] === panel);

        if (open) {
            await open.focus();
            if ('navigate' in open) {
                await open.navigate(target.href);
            }

            return;
        }

        await self.clients.openWindow(target.href);
    })());
});
