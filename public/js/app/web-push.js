/*
 * R6.1 (B176, B178): turns push notifications on and off for this browser in the panel it is on (the donor's Notifications settings, a
 * staff member's Account Settings, or the sign-in banner).
 *
 * The browser's own permission question is asked only when the donor presses the button, because browsers treat an
 * unasked question as spam and a refusal is hard to undo. The browser has one subscription, which every panel the person
 * turned push on in shares; it goes to the server through the page's Livewire methods, and the server decides whether to accept its
 * address.
 */
window.webPush = ({ wire, publicKey }) => ({
    busy: false,
    message: '',
    permission: 'default',

    // 'unsupported' | 'blocked' | 'off' | 'on'
    get state() {
        const supported = window.isSecureContext
            && 'serviceWorker' in navigator
            && 'PushManager' in window
            && 'Notification' in window;

        if (!supported) {
            return 'unsupported';
        }

        if (this.permission === 'denied') {
            return 'blocked';
        }

        return wire.webPushOn ? 'on' : 'off';
    },

    init() {
        this.permission = 'Notification' in window ? Notification.permission : 'default';
    },

    keyBytes() {
        const padded = (publicKey + '='.repeat((4 - (publicKey.length % 4)) % 4)).replace(/-/g, '+').replace(/_/g, '/');
        const raw = atob(padded);

        return Uint8Array.from(raw, (character) => character.charCodeAt(0));
    },

    async turnOn() {
        this.busy = true;
        this.message = '';

        try {
            this.permission = await Notification.requestPermission();

            if (this.permission !== 'granted') {
                return;
            }

            const registration = await navigator.serviceWorker.register('/push-sw.js');
            await navigator.serviceWorker.ready;

            // A subscription made with another key (the server's keys were changed) cannot be reused.
            await (await registration.pushManager.getSubscription())?.unsubscribe();

            const subscription = await registration.pushManager.subscribe({
                userVisibleOnly: true,
                applicationServerKey: this.keyBytes(),
            });

            await wire.saveWebPush(subscription.toJSON());
        } catch (error) {
            // The donor sees one plain line; the reason (a blocked push service, a service worker that would not start)
            // goes to the browser console so it can be told apart when someone reports it.
            console.error('Turning on push failed:', error);
            this.message = 'Push notifications could not be turned on in this browser.';
        } finally {
            this.busy = false;
        }
    },

    async turnOff() {
        this.busy = true;
        this.message = '';

        try {
            // The server forgets this panel's subscription first and says whether another panel still uses the browser's own; only
            // when none does is it dropped, so turning push off in one panel never silences another.
            const stillUsed = await wire.removeWebPush();

            if (!stillUsed) {
                const registration = await navigator.serviceWorker.getRegistration();
                await (await registration?.pushManager.getSubscription())?.unsubscribe();
            }
        } catch (error) {
            // The server has forgotten the subscription, so nothing more is pushed to this panel either way.
        } finally {
            this.busy = false;
        }
    },
});
