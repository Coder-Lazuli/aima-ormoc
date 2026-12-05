<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>@yield('title') · Aima Ormoc</title>
    <script>
        // Filament's theme switcher keeps 'light' | 'dark' | 'system' in localStorage; follow it here too.
        try {
            const theme = localStorage.getItem('theme');
            if (theme === 'dark' || theme === 'light') {
                document.documentElement.classList.add(theme);
            }
        } catch (e) {}
    </script>
    <link rel="icon" href="{{ asset('images/brand/aima-logo.png') }}">
    <style>
        :root { --bg: #f3f4f6; --card: #ffffff; --text: #111827; --muted: #6b7280; --line: #d1d5db; --accent: #e11d48; --accent-text: #ffffff; --error: #b91c1c; --ok-bg: #ecfdf5; --ok-text: #065f46; }
        /* Same choice as the panels: the script below sets `dark` or `light` from the browser's stored theme;
           with none stored, the device decides. */
        @media (prefers-color-scheme: dark) {
            :root:not(.light) { --bg: #111113; --card: #1c1c1f; --text: #f4f4f5; --muted: #a1a1aa; --line: #3f3f46; --error: #fca5a5; --ok-bg: #052e22; --ok-text: #6ee7b7; }
        }
        :root.dark { --bg: #111113; --card: #1c1c1f; --text: #f4f4f5; --muted: #a1a1aa; --line: #3f3f46; --error: #fca5a5; --ok-bg: #052e22; --ok-text: #6ee7b7; }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 1rem; background: var(--bg); color: var(--text); font-family: ui-sans-serif, system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif; line-height: 1.5; }
        .card { width: 100%; max-width: 26rem; background: var(--card); border: 1px solid var(--line); border-radius: 0.75rem; padding: 1.75rem; }
        .brand { display: flex; align-items: center; gap: 0.6rem; margin-bottom: 1.25rem; font-weight: 600; }
        .brand img { width: 2rem; height: 2rem; }
        h1 { margin: 0 0 0.5rem; font-size: 1.35rem; }
        p { margin: 0 0 1rem; }
        .muted { color: var(--muted); font-size: 0.9rem; }
        label { display: block; margin: 0 0 0.25rem; font-size: 0.875rem; font-weight: 600; }
        input[type=password], input[type=text] { width: 100%; padding: 0.6rem 0.75rem; border: 1px solid var(--line); border-radius: 0.5rem; background: transparent; color: var(--text); font-size: 1rem; }
        .field { margin-bottom: 1rem; }
        .error { margin-top: 0.25rem; color: var(--error); font-size: 0.85rem; }
        button, .button { display: inline-block; width: 100%; padding: 0.65rem 1rem; border: 0; border-radius: 0.5rem; background: var(--accent); color: var(--accent-text); font-size: 1rem; font-weight: 600; text-align: center; text-decoration: none; cursor: pointer; }
        /* The six boxes of a code, as the panels' code input draws them (R1.6, R1.22), without Filament. */
        .code-boxes { display: flex; gap: 0.5rem; }
        .code-boxes .code-box { flex: 1 1 0; min-width: 0; width: auto; height: 3.5rem; padding: 0; text-align: center; font-size: 1.5rem; }
        button.link { display: inline; width: auto; padding: 0; background: none; color: var(--accent); font-size: inherit; font-weight: inherit; text-decoration: underline; }
        button[aria-disabled=true] { opacity: 0.7; cursor: wait; }
        .form-status { margin: 0; }
        .form-status:not(:empty) { margin-top: 1rem; }
        .notice { padding: 0.75rem 1rem; border-radius: 0.5rem; background: var(--ok-bg); color: var(--ok-text); margin-bottom: 1rem; font-size: 0.95rem; }
        a { color: var(--accent); }
    </style>
</head>
<body>
    <main class="card">
        <div class="brand"><img src="{{ asset('images/brand/aima-logo.png') }}" alt=""> Aima Ormoc</div>
        @yield('content')
    </main>
    @stack('scripts')
    <script>
        // Keep native POST and validation. Never retry a password change whose outcome is unknown.
        document.querySelectorAll('form').forEach((form) => {
            const status = form.querySelector('[role=status]');
            let slowTimer;

            form.addEventListener('submit', (event) => {
                if (form.dataset.sending) {
                    event.preventDefault();

                    return;
                }

                if (navigator.onLine === false) {
                    event.preventDefault();
                    status.textContent = 'You appear to be offline. Your entries are still here. Reconnect, then submit again.';

                    return;
                }

                form.dataset.sending = '1';
                form.setAttribute('aria-busy', 'true');
                status.textContent = form.dataset.pendingLabel;
                form.querySelectorAll('button[type=submit]').forEach((button) => {
                    button.dataset.label = button.textContent;
                    button.textContent = form.dataset.pendingLabel;
                    button.disabled = true;
                    button.setAttribute('aria-disabled', 'true');
                });
                slowTimer = window.setTimeout(() => {
                    status.textContent = 'This is taking longer than usual. Keep this page open and avoid submitting again while we wait for a response.';
                }, 10000);
            });

            window.addEventListener('offline', () => {
                status.textContent = form.dataset.sending
                    ? 'Your connection was interrupted. The request may already have reached us; avoid submitting again while we wait for a response.'
                    : 'You appear to be offline. Your entries are still here. Reconnect, then submit again.';
            });

            window.addEventListener('online', () => {
                if (! form.dataset.sending && status.textContent) {
                    status.textContent = 'Your connection is back. Check your entries and submit again when ready.';
                }
            });

            window.addEventListener('pageshow', (event) => {
                if (! event.persisted) {
                    return;
                }

                window.clearTimeout(slowTimer);
                delete form.dataset.sending;
                form.removeAttribute('aria-busy');
                status.textContent = '';
                form.querySelectorAll('button[type=submit]').forEach((button) => {
                    button.textContent = button.dataset.label ?? button.textContent;
                    button.disabled = false;
                    button.removeAttribute('aria-disabled');
                });
            });
        });
    </script>
</body>
</html>
