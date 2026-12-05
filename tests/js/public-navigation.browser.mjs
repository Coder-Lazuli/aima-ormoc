import assert from 'node:assert/strict';
import { writeFileSync } from 'node:fs';
const debugUrl = process.env.CDP_URL ?? 'http://127.0.0.1:9231';
const baseUrl = process.env.PUBLIC_BASE_URL ?? 'http://aima-ormoc.test';
const target = (await (await fetch(debugUrl + '/json')).json()).find((t) => t.type === 'page');
const ws = new WebSocket(target.webSocketDebuggerUrl);
await new Promise((r) => ws.addEventListener('open', r, { once: true }));
let id = 0;
const pending = new Map();
const errors = [];
ws.addEventListener('message', ({ data }) => {
    const m = JSON.parse(data);
    if (m.id) {
        pending.get(m.id)?.(m);
        pending.delete(m.id);
    }
    if (m.method === 'Runtime.exceptionThrown') errors.push(m.params.exceptionDetails);
});
const send = (method, params = {}) =>
    new Promise((r) => {
        const next = ++id;
        pending.set(next, r);
        ws.send(JSON.stringify({ id: next, method, params }));
    });
const evaluate = async (expression) =>
    (await send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true })).result?.result?.value;
const delay = (ms) => new Promise((r) => setTimeout(r, ms));
await send('Runtime.enable');
await send('Page.enable');
await send('Emulation.setFocusEmulationEnabled', { enabled: true });
const results = [];
for (const width of [1440, 390, 320]) {
    await send('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: false });
    for (const path of ['/', '/faq', '/donation-guide', '/install-app', '/facilities', '/terms']) {
        await send('Page.navigate', { url: baseUrl + path });
        await delay(1100);
        const state = await evaluate(
            `({path:location.pathname,title:document.title,overflow:document.documentElement.scrollWidth>document.documentElement.clientWidth,ready:!!document.querySelector('header')&&!!document.querySelector('main')&&!!document.querySelector('footer'),clipped:[...document.querySelectorAll('main *')].filter(e=>e.getBoundingClientRect().right>document.documentElement.clientWidth+1).map(e=>e.dataset.slot||e.tagName).slice(0,5),contacts:[...document.querySelectorAll('a[href^="tel:"],a[href^="mailto:"]')].map(a=>a.getAttribute('href'))})`,
        );
        assert.ok(state.ready, JSON.stringify(state));
        assert.equal(state.overflow, false, JSON.stringify(state));
        // The shell clips overflow, so a wide row can be cut off without the document scrolling.
        assert.deepEqual(state.clipped, [], JSON.stringify(state));
        if (path === '/install-app')
            assert.deepEqual(
                await evaluate(
                    `[...document.querySelectorAll('main a')].filter(a=>['/donor/login','/account-link'].includes(new URL(a.href).pathname)).map(a=>new URL(a.href).pathname).sort()`,
                ),
                ['/account-link', '/donor/login'],
            );
        results.push({ width, ...state });
        if (['/', '/install-app'].includes(path)) {
            const image = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: false });
            writeFileSync(
                `.scratch/public-site-tailwind-migration/task5-${width}-${path === '/' ? 'home' : path.slice(1)}.png`,
                Buffer.from(image.result.data, 'base64'),
            );
        }
    }
    await send('Page.navigate', { url: baseUrl });
    await delay(1000);
    if (width < 980) {
        await evaluate(`document.querySelector('[data-slot="sheet-trigger"]').focus()`);

        await send('Input.dispatchKeyEvent', {
            type: 'keyDown',
            key: 'Enter',
            code: 'Enter',
            windowsVirtualKeyCode: 13,
            text: '\r',
            unmodifiedText: '\r',
        });
        await send('Input.dispatchKeyEvent', { type: 'keyUp', key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13 });
        await delay(150);
        assert.equal(await evaluate(`document.querySelector('[data-slot="sheet-trigger"]').getAttribute('aria-expanded')`), 'true');
        await send('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Tab', code: 'Tab', windowsVirtualKeyCode: 9 });
        await send('Input.dispatchKeyEvent', { type: 'keyUp', key: 'Tab', code: 'Tab', windowsVirtualKeyCode: 9 });
        results.push({
            width,
            keyboardFocus: await evaluate(`({text:document.activeElement.textContent,href:document.activeElement.getAttribute('href')})`),
        });
        await evaluate(`[...document.querySelectorAll('[data-slot="sheet-content"] a')].find(a=>a.textContent.includes('About Us')).focus()`);
    } else {
        await evaluate(
            `[...document.querySelectorAll('[data-slot="navigation-menu-trigger"]')].find(button=>button.textContent.includes('About & Help')).click()`,
        );
        await delay(200);
        await evaluate(
            `[...document.querySelectorAll('nav[aria-label="Primary Navigation"] a')].find(a=>new URL(a.href).pathname==='/about-us').focus()`,
        );
    }
    await send('Input.dispatchKeyEvent', {
        type: 'keyDown',
        key: 'Enter',
        code: 'Enter',
        windowsVirtualKeyCode: 13,
        text: '\r',
        unmodifiedText: '\r',
    });
    await send('Input.dispatchKeyEvent', { type: 'keyUp', key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13 });
    await delay(1100);
    assert.equal(await evaluate('location.pathname'), '/about-us');
    await send('Page.navigate', { url: baseUrl + '/facilities' });
    await delay(1100);
    const detail = await evaluate(`[...document.querySelectorAll('main a')].find(a=>new URL(a.href).pathname.startsWith('/facilities/'))?.href`);
    if (detail) {
        await send('Page.navigate', { url: detail });
        await delay(1100);
        assert.ok(
            await evaluate(`!!document.querySelector('main a[href^="https://www.google.com/maps/"]')`),
            'Facility detail must offer external directions',
        );
        results.push({ width, facilityDetail: true });
    }
}
results.push({ errors });
const chromeDir = '.scratch/public-site-tailwind-migration';
// Header and footer on Tailwind: capture both ends of the page at the two widths.
for (const width of [1440, 390]) {
    await send('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: false });
    await send('Page.navigate', { url: baseUrl });
    await delay(1100);
    const shot = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: false });
    writeFileSync(`${chromeDir}/task3-4-${width}-header.png`, Buffer.from(shot.result.data, 'base64'));
    await evaluate(`window.scrollTo(0, document.body.scrollHeight)`);
    await delay(400);
    const foot = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: false });
    writeFileSync(`${chromeDir}/task3-4-${width}-footer.png`, Buffer.from(foot.result.data, 'base64'));
}
writeFileSync(`${chromeDir}/task5-browser-results.json`, JSON.stringify(results, null, 2));
assert.deepEqual(errors, []);
console.log('Public routes, keyboard navigation, account links and responsive layouts: ok');
ws.close();
