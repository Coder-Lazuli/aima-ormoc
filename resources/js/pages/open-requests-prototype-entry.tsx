/** THROWAWAY: standalone Inertia bootstrap; no Laravel server or database needed. */
import { createInertiaApp } from '@inertiajs/react';
import { createRoot } from 'react-dom/client';
import '../../css/app.css';
import Prototype from './open-requests-prototype';

// Existing public shell expects these named routes. This preview never contacts Laravel.
Object.assign(globalThis, {
    route: (name: string) =>
        ({ home: '/', 'facilities.index': '/facilities', 'blood-drives.index': '/blood-drives', 'filament.donor.auth.login': '/donor/login' })[
            name
        ] ?? '/',
});

createInertiaApp({
    page: {
        component: 'open-requests-prototype',
        props: { errors: {}, auth: { user: null } },
        url: location.pathname + location.search,
        version: null,
        clearHistory: false,
        encryptHistory: false,
        rememberedState: {},
    },
    resolve: () => Prototype,
    setup: ({ el, App, props }) => {
        createRoot(el).render(<App {...props} />);
    },
});
