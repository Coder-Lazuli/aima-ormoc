import assert from 'node:assert/strict';
import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';
import { build } from 'esbuild';

const directory = mkdtempSync(join(tmpdir(), 'aima-smooth-scroll-'));
const bundle = await build({
    stdin: {
        contents: `import { createElement } from 'react';
            import { flushSync } from 'react-dom';
            import { createRoot } from 'react-dom/client';
            import { SiteShell } from './resources/js/components/landing/PublicLayout';
            import { scrollToSection } from './resources/js/lib/utils';
            import { ScrollSmoother } from 'gsap/ScrollSmoother';
            const root = createRoot(document.querySelector('#app'));
            window.mount = () => flushSync(() => root.render(createElement(SiteShell, null, createElement('h1', null, 'Welcome'))));
            window.cleanup = () => flushSync(() => root.render(null));
            window.smoother = () => ScrollSmoother.get();
            window.scrollToTop = () => scrollToSection('top');
            window.mount();`,
        resolveDir: process.cwd(),
        loader: 'ts',
    },
    bundle: true,
    write: false,
    format: 'iife',
    plugins: [{
        name: 'isolate-public-shell',
        setup(builder) {
            builder.onResolve({ filter: /^(?:\.\/(?:Header|Footer|NavigationFeedback)|@inertiajs\/react)$/ }, ({ path }) => ({ path, namespace: 'shell-fixture' }));
            builder.onLoad({ filter: /.*/, namespace: 'shell-fixture' }, ({ path }) => ({
                contents: path === '@inertiajs/react'
                    ? 'export const Head = () => null;'
                    : path === './NavigationFeedback'
                      ? 'export default () => null;'
                    : `import { createElement } from 'react'; export default () => createElement('${path === './Header' ? 'header' : 'footer'}', ${path === './Header' ? '{ id: "top" }' : 'null'}, 'Public shell');`,
                resolveDir: process.cwd(),
                loader: 'js',
            }));
        },
    }],
});
writeFileSync(join(directory, 'scroll.js'), bundle.outputFiles[0].contents);
writeFileSync(join(directory, 'index.html'), `<!doctype html><html><head><style>
    body { margin: 0; } header { position: fixed; top: 0; height: 75px; z-index: 50; background: white; }
    #smooth-content { padding-top: 75px; }
    main { display: flow-root; height: 3500px; } footer { height: 200px; }
    </style></head><body><div id="app"></div><script src="scroll.js"></script></body></html>`);

const debugUrl = process.env.CDP_URL ?? 'http://127.0.0.1:9235';
const target = await (await fetch(`${debugUrl}/json/new?about:blank`, { method: 'PUT' })).json();
const socket = new WebSocket(target.webSocketDebuggerUrl);
await new Promise((resolve) => socket.addEventListener('open', resolve, { once: true }));
let id = 0;
const pending = new Map();
const errors = [];
socket.addEventListener('message', ({ data }) => {
    const message = JSON.parse(data);
    if (message.method === 'Runtime.exceptionThrown') errors.push(message.params.exceptionDetails);
    if (message.id) {
        pending.get(message.id)?.(message);
        pending.delete(message.id);
    }
});
const send = (method, params = {}) => new Promise((resolve, reject) => {
    const next = ++id;
    const timeout = setTimeout(() => reject(new Error(`Timed out: ${method}`)), 10000);
    pending.set(next, (message) => {
        clearTimeout(timeout);
        if (message.error) reject(new Error(JSON.stringify(message.error)));
        else resolve(message.result);
    });
    socket.send(JSON.stringify({ id: next, method, params }));
});
const evaluate = async (expression) => {
    const result = await send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true });
    assert.equal(result.exceptionDetails, undefined, JSON.stringify(result.exceptionDetails));
    return result.result.value;
};
const waitFor = async (condition) => {
    for (let attempt = 0; attempt < 300; attempt++) {
        if (await evaluate(condition)) return;
        await new Promise((resolve) => setTimeout(resolve, 30));
    }
    const state = await evaluate(`({path: location.pathname, ready: document.readyState, hasHero: !!document.querySelector('[data-welcome-hero]')})`);
    assert.fail(`Condition never became true: ${condition}; ${JSON.stringify(state)}`);
};
const reducedMotion = (value) => send('Emulation.setEmulatedMedia', { features: [{ name: 'prefers-reduced-motion', value }] });

try {
    await send('Page.enable');
    await send('Runtime.enable');
    for (const width of [1440, 390]) {
        await send('Emulation.setDeviceMetricsOverride', { width, height: 800, deviceScaleFactor: 1, mobile: false });
        await send('Emulation.setTouchEmulationEnabled', { enabled: width === 390 });
        await reducedMotion('no-preference');
        await send('Page.navigate', { url: pathToFileURL(join(directory, 'index.html')).href });
        await waitFor('typeof window.cleanup === "function"');
        assert.equal(await evaluate('!!window.smoother()'), true, 'Smooth scrolling activates');
        assert.equal(await evaluate('document.querySelector("main").getBoundingClientRect().top'), 75, 'Header space is preserved by the page layout');
        await evaluate('window.scrollTo(0, 600)');
        await waitFor('Math.abs(window.smoother().scrollTop() - 600) < 1');
        assert.equal(await evaluate('document.querySelector("header").getBoundingClientRect().top'), 0, 'Header remains visible during scroll');
        await evaluate('new Promise(resolve => setTimeout(resolve, 600))');
        const reversal = await evaluate(`new Promise(resolve => {
            const positions = [1600, 200, 1500, 300, 1400, 400, 1300, 500];
            let frame = 0;
            let finalInputAt = 0;
            function sample(now) {
                if (frame % 3 === 0 && positions.length) {
                    window.scrollTo(0, positions.shift());
                    if (!positions.length) finalInputAt = now;
                }
                frame++;
                if (finalInputAt && (Math.abs(window.smoother().scrollTop() - 500) < 2 || now - finalInputAt > 2000)) {
                    resolve({ settleMs: now - finalInputAt, finalPosition: window.smoother().scrollTop() });
                } else requestAnimationFrame(sample);
            }
            requestAnimationFrame(sample);
        })`);
        console.log('Rapid direction changes', { width, ...reversal });
        assert.ok(reversal.settleMs < 300, `Scrolling must catch up within 300 ms after rapid reversals: ${JSON.stringify(reversal)}`);
        await send('Emulation.setDeviceMetricsOverride', { width, height: 780, deviceScaleFactor: 1, mobile: false });
        assert.equal(await evaluate('getComputedStyle(document.querySelector("#smooth-content")).paddingTop'), '75px', 'Header spacing survives viewport resizing');
        await evaluate('window.scrollTo(0, document.body.scrollHeight)');
        await waitFor('Math.abs(document.querySelector("footer").getBoundingClientRect().bottom - innerHeight) < 2');
        await evaluate('window.scrollToTop()');
        await waitFor('window.smoother().scrollTop() < 1');

        await reducedMotion('reduce');
        await waitFor('!window.smoother()');
        assert.equal(await evaluate('getComputedStyle(document.querySelector("header")).position'), 'fixed');
        assert.equal(await evaluate('document.querySelector("#smooth-content").style.paddingTop'), '', 'Header spacing needs no JavaScript style writes');
        await evaluate('window.scrollTo(0, 600); window.scrollToTop()');
        assert.equal(await evaluate('window.scrollY'), 0, 'Reduced motion makes back-to-top immediate');
        await evaluate('window.cleanup(); window.mount()');
        assert.equal(await evaluate('!!window.smoother()'), false, 'Reduced motion skips smoothing on mount');
        await reducedMotion('no-preference');
        await waitFor('!!window.smoother()');
        await evaluate('window.cleanup(); window.mount(); window.cleanup()');
        assert.equal(await evaluate('!!window.smoother()'), false, 'Unmount and remount leave no smoother');
        assert.equal(await evaluate('document.querySelector("#smooth-wrapper")'), null, 'React unmount removes the wrappers');
    }
    if (process.env.PUBLIC_BASE_URL) {
        await send('Security.setIgnoreCertificateErrors', { ignore: true });
        await reducedMotion('no-preference');
        for (const width of [1440, 390]) {
            await send('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: false });
            await send('Emulation.setTouchEmulationEnabled', { enabled: width === 390 });
            await send('Page.navigate', { url: process.env.PUBLIC_BASE_URL });
            await waitFor(`document.querySelector('#smooth-wrapper')?.style.position === '${width === 1440 ? 'fixed' : 'relative'}'`);
            await waitFor(`!document.querySelector('[data-welcome-hero-actions]').style.transform`);
            await evaluate('window.scrollTo(0, 700)');
            await waitFor(`Math.abs(scrollY - 700) < 2 && Math.abs(document.querySelector('[data-public-scroll-content]').getBoundingClientRect().top + scrollY) < 2`);
            if (width === 1440) {
                for (const deltaY of [1200, -1000, 1200, -1000, 1200, -1000]) {
                    await send('Input.dispatchMouseEvent', { type: 'mouseWheel', x: 400, y: 400, deltaX: 0, deltaY });
                    await evaluate('new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)))');
                }
                const wheelSettleMs = await evaluate(`new Promise(resolve => {
                    const start = performance.now();
                    function sample(now) {
                        const visualPosition = -document.querySelector('[data-public-scroll-content]').getBoundingClientRect().top;
                        if (Math.abs(visualPosition - scrollY) < 2 || now - start > 2000) resolve(now - start);
                        else requestAnimationFrame(sample);
                    }
                    requestAnimationFrame(sample);
                })`);
                console.log('Live rapid wheel reversals', { wheelSettleMs });
                assert.ok(wheelSettleMs < 300, `Live wheel reversals must settle within 300 ms, got ${wheelSettleMs}`);
                await evaluate('window.scrollTo(0, 700)');
                await waitFor(`Math.abs(scrollY - 700) < 2 && Math.abs(document.querySelector('[data-public-scroll-content]').getBoundingClientRect().top + scrollY) < 2`);
            }
            assert.equal(await evaluate('document.querySelector("header").getBoundingClientRect().top'), 0);
            assert.equal(await evaluate('document.documentElement.scrollWidth > innerWidth'), false);

            if (width === 390) {
                await evaluate(`document.querySelector('[data-slot="sheet-trigger"]').click()`);
                await waitFor(`document.querySelector('[data-slot="sheet-trigger"]').getAttribute('aria-expanded') === 'true'`);
                await send('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Escape', code: 'Escape', windowsVirtualKeyCode: 27 });
                await waitFor(`document.querySelector('[data-slot="sheet-trigger"]').getAttribute('aria-expanded') === 'false'`);
                await waitFor(`!document.querySelector('[data-slot="sheet-content"]')`);
            }

            const screenshot = await send('Page.captureScreenshot', { format: 'png' });
            writeFileSync(join(tmpdir(), `aima-smooth-scroll-${width}.png`), Buffer.from(screenshot.data, 'base64'));
            await evaluate(`document.querySelector('[data-welcome-hero] a').click()`);
            await waitFor(`location.pathname === '/blood-drives' && !!document.querySelector('[data-public-scroll-wrapper]')`);
            await waitFor('window.scrollY < 2');
            assert.equal(await evaluate(`document.querySelector('#smooth-wrapper').style.position`), width === 1440 ? 'fixed' : 'relative', 'ScrollSmoother survives Inertia navigation');
            await evaluate('history.back()');
            await waitFor(`location.pathname === '/' && !!document.querySelector('[data-welcome-hero]')`);
            await waitFor('Math.abs(window.scrollY - 700) < 2');

            await reducedMotion('reduce');
            await waitFor(`document.querySelector('[data-public-scroll-wrapper]').style.position !== 'fixed'`);
            assert.equal(await evaluate('document.querySelector("header").style.position'), '');
            await reducedMotion('no-preference');
            await waitFor(`document.querySelector('#smooth-wrapper').style.position === '${width === 1440 ? 'fixed' : 'relative'}'`);
            await evaluate(`document.querySelector('footer a[href="/blood-drives"]').click()`);
            await waitFor(`location.pathname === '/blood-drives' && !!document.querySelector('[data-public-scroll-wrapper]')`);
            await waitFor('window.scrollY < 2');
        }
        console.log('Live public site: smooth scrolling, fixed header, mobile menu, navigation, history restoration and reduced motion pass');
    }
    assert.deepEqual(errors, []);
    console.log('Smooth scrolling: activation, scroll position, fixed header, header resizing, footer reachability, reduced motion and cleanup pass');
} finally {
    await send('Page.close');
    socket.close();
}
