import { build } from 'esbuild';
import assert from 'node:assert/strict';
import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { pathToFileURL } from 'node:url';

const directory = mkdtempSync(join(tmpdir(), 'aima-welcome-motion-'));
const bundle = await build({
    stdin: {
        contents: `import { animateWelcome } from './resources/js/lib/welcome-motion';
            import { gsap } from 'gsap';
            import { ScrollTrigger } from 'gsap/ScrollTrigger';
            import React from 'react';
            import { createRoot } from 'react-dom/client';
            import { flushSync } from 'react-dom';
            import BloodNeeds from './resources/js/components/landing/BloodNeeds';
            flushSync(() => createRoot(document.querySelector('#needs-root')).render(React.createElement(BloodNeeds)));
            window.mount = () => window.cleanup = animateWelcome(document.querySelector('main'));
            window.triggerCount = () => ScrollTrigger.getAll().length;
            window.outsideTween = gsap.to('#outside', { x: 10, duration: 100 });
            window.mount();`,
        resolveDir: process.cwd(),
        loader: 'ts',
    },
    bundle: true,
    write: false,
    format: 'iife',
    alias: { '@': resolve('resources/js') },
});
writeFileSync(join(directory, 'motion.js'), bundle.outputFiles[0].contents);
writeFileSync(
    join(directory, 'index.html'),
    `<!doctype html><html><head><style>
    body { margin: 0; } section { padding: 24px; }
    #hero { min-height: 900px; overflow: hidden; }
    [data-welcome-hero-line] { display: block; }
    [data-slot=card] { min-height: 300px; margin-bottom: 24px; }
    [aria-labelledby="blood-needs-title"] > .grid { display: grid; gap: 24px; }
    @media (min-width: 768px) { [aria-labelledby="blood-needs-title"] > .grid { grid-template-columns: repeat(3, 1fr); } }
    </style></head><body><div id="outside">Outside the welcome page</div><main>
    <section id="hero" data-welcome-hero><div data-welcome-hero-backdrop></div><h1>
    <span data-welcome-hero-line>Give blood</span><span data-welcome-hero-line>Build a healthier Ormoc</span>
    </h1><p data-welcome-hero-copy>Plan your visit</p><div data-welcome-hero-actions><a href="#cards">Find a blood drive</a></div></section>
    <div id="needs-root"></div>
    <section id="cards"><h2>Donation locations</h2><div data-slot="card">First location</div><div data-slot="card">Second location</div></section>
    </main><script src="motion.js"></script></body></html>`,
);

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
const send = (method, params = {}) =>
    new Promise((resolve, reject) => {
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
    for (let attempt = 0; attempt < 100; attempt++) {
        if (await evaluate(condition)) return;
        await new Promise((resolve) => setTimeout(resolve, 30));
    }
    assert.fail(`Condition never became true: ${condition}`);
};
const styles = `[...document.querySelectorAll('main [style]')].map(element => element.getAttribute('style')).filter(Boolean)`;
const values = `[...document.querySelectorAll('[data-blood-needs-value]')].map(element => element.textContent)`;
const finalValues = ['≈239,600', '2,396', '200'];

try {
    await send('Page.enable');
    await send('Runtime.enable');
    for (const width of [1440, 390]) {
        await send('Emulation.setDeviceMetricsOverride', { width, height: 800, deviceScaleFactor: 1, mobile: false });
        await send('Emulation.setEmulatedMedia', { features: [{ name: 'prefers-reduced-motion', value: 'no-preference' }] });
        await send('Page.navigate', { url: pathToFileURL(join(directory, 'index.html')).href });
        await waitFor('typeof window.cleanup === "function"');
        assert.ok(await evaluate('window.triggerCount() > 0'), 'Cards have scroll animations');
        assert.ok(await evaluate(`${styles}.some(style => style.includes('transform'))`), 'Welcome content animates');
        assert.deepEqual(await evaluate(values), finalValues, 'Offscreen values retain the complete formatted statistics');
        await waitFor(`getComputedStyle(document.querySelector('[data-welcome-hero-actions]')).opacity === '1'`);
        await evaluate(`document.querySelector('[data-slot="card"]').scrollIntoView()`);
        await waitFor(`${values}[0] !== '≈239,600'`);
        assert.equal(
            await evaluate(
                `(() => { const value = Number(document.querySelector('[data-blood-needs-value]').textContent.replace(/\\D/g, '')); return value >= 0 && value < 239600; })()`,
            ),
            true,
            'The population counts toward its final value after entering the viewport',
        );
        assert.deepEqual(
            await evaluate(
                `[...document.querySelectorAll('[aria-labelledby="blood-needs-title"] dd > .sr-only')].map(element => element.textContent)`,
            ),
            finalValues,
            'Assistive technology retains stable final values during the count-up',
        );
        for (let index = 0; index < finalValues.length; index++) {
            await evaluate(`document.querySelectorAll('[data-blood-needs-value]')[${index}].closest('[data-slot="card"]').scrollIntoView()`);
            await waitFor(`${values}[${index}] === ${JSON.stringify(finalValues[index])}`);
        }
        assert.deepEqual(await evaluate(values), finalValues, 'All three counters preserve number formatting and the approximation prefix');
        await evaluate('window.scrollTo(0, 0)');
        await evaluate(`document.querySelector('[data-slot="card"]').scrollIntoView()`);
        assert.deepEqual(await evaluate(values), finalValues, 'Scrolling back does not replay completed counters');
        await waitFor(`getComputedStyle(document.querySelector('[data-slot="card"]')).opacity === '1'`);
        assert.equal(await evaluate('document.documentElement.scrollWidth > innerWidth'), false, 'Animation creates no horizontal overflow');

        await send('Emulation.setEmulatedMedia', { features: [{ name: 'prefers-reduced-motion', value: 'reduce' }] });
        await waitFor('window.triggerCount() === 0');
        assert.deepEqual(await evaluate(styles), [], 'Changing reduced motion restores original styles');
        assert.deepEqual(await evaluate(values), finalValues, 'Reduced motion restores all final statistic values');
        assert.equal(await evaluate('window.outsideTween.isActive()'), true, 'Other animations are unaffected');

        await evaluate('window.cleanup(); window.mount()');
        assert.equal(await evaluate('window.triggerCount()'), 0, 'Reduced motion also works on initial mount');
        assert.deepEqual(await evaluate(styles), [], 'Reduced motion keeps all content immediately visible');

        await evaluate('window.scrollTo(0, 0)');
        await send('Emulation.setEmulatedMedia', { features: [{ name: 'prefers-reduced-motion', value: 'no-preference' }] });
        await waitFor('window.triggerCount() > 0');
        await evaluate(`document.querySelector('[data-slot="card"]').scrollIntoView()`);
        await waitFor(`${values}[0] !== '≈239,600'`);
        await send('Emulation.setEmulatedMedia', { features: [{ name: 'prefers-reduced-motion', value: 'reduce' }] });
        await waitFor('window.triggerCount() === 0');
        assert.deepEqual(await evaluate(values), finalValues, 'Enabling reduced motion during count-up immediately restores the final values');
        await send('Emulation.setEmulatedMedia', { features: [{ name: 'prefers-reduced-motion', value: 'no-preference' }] });
        await waitFor('window.triggerCount() > 0');
        await evaluate('window.cleanup()');
        assert.equal(await evaluate('window.triggerCount()'), 0, 'Navigation removes welcome ScrollTriggers');
        assert.deepEqual(await evaluate(styles), [], 'Navigation restores all animated styles');
        assert.deepEqual(await evaluate(values), finalValues, 'Navigation cleanup restores final statistic values');
        await evaluate('window.mount(); window.cleanup()');
        assert.equal(await evaluate('window.triggerCount()'), 0, 'Repeated mounts clean up safely');
    }
    if (process.env.PUBLIC_BASE_URL) {
        await send('Security.setIgnoreCertificateErrors', { ignore: true });
        for (const width of [1440, 390]) {
            await send('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: false });
            await send('Page.navigate', { url: process.env.PUBLIC_BASE_URL });
            await waitFor(`!!document.querySelector('[data-welcome-hero] h1')`);
            await waitFor(`!document.querySelector('[data-welcome-hero-actions]').style.transform`);
            assert.equal(await evaluate('document.documentElement.scrollWidth > innerWidth'), false);
            const screenshot = await send('Page.captureScreenshot', { format: 'png' });
            writeFileSync(join(tmpdir(), `aima-welcome-motion-${width}.png`), Buffer.from(screenshot.data, 'base64'));
            for (let index = 0; index < finalValues.length; index++) {
                await evaluate(
                    `window.scrollTo(0, scrollY + document.querySelectorAll('[data-blood-needs-value]')[${index}].closest('[data-slot="card"]').getBoundingClientRect().top)`,
                );
                await waitFor(`!document.querySelectorAll('[data-blood-needs-value]')[${index}].closest('[data-slot="card"]').style.transform`);
                await waitFor(`${values}[${index}] === ${JSON.stringify(finalValues[index])}`);
            }
            await evaluate(`window.scrollTo(0, scrollY + document.getElementById('blood-needs-title').getBoundingClientRect().top - 100)`);
            await waitFor(`!document.querySelector('[data-blood-needs-value]').closest('[data-slot="card"]').style.transform`);
            assert.deepEqual(await evaluate(values), finalValues, 'The live homepage reaches all final statistics');
            const needsScreenshot = await send('Page.captureScreenshot', { format: 'png' });
            writeFileSync(join(tmpdir(), `aima-blood-needs-motion-${width}.png`), Buffer.from(needsScreenshot.data, 'base64'));
            await evaluate(`window.scrollTo(0, scrollY + document.querySelector('#donation-guide').getBoundingClientRect().top)`);
            await waitFor(`!document.querySelector('#donation-guide [data-slot="card"]').style.transform`);
            const guideScreenshot = await send('Page.captureScreenshot', { format: 'png' });
            writeFileSync(join(tmpdir(), `aima-welcome-guide-${width}.png`), Buffer.from(guideScreenshot.data, 'base64'));
            await evaluate(`document.querySelector('#donation-guide a').click()`);
            await waitFor(`location.pathname === '/blood-drives' && !document.querySelector('[data-welcome-hero]')`);
            assert.equal(await evaluate('!!document.querySelector("main h1")'), true, 'Inertia navigation remains usable');
        }
        console.log('Live welcome page: desktop/mobile screenshots, scroll reveal and Inertia navigation pass');
    }
    assert.deepEqual(errors, [], 'No browser errors');
    console.log('Welcome motion: desktop, mobile, scroll entrance, reduced motion, scoped cleanup and remount pass');
} finally {
    await send('Page.close');
    socket.close();
}
