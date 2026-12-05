import assert from 'node:assert/strict';
import { mkdirSync, writeFileSync } from 'node:fs';

const baseUrl = process.env.PUBLIC_BASE_URL ?? 'http://127.0.0.1:18763';
const debugUrl = process.env.CDP_URL ?? 'http://127.0.0.1:9231';
const target = (await (await fetch(debugUrl + '/json')).json()).find((tab) => tab.type === 'page');
const ws = new WebSocket(target.webSocketDebuggerUrl);
await new Promise((resolve) => ws.addEventListener('open', resolve, { once: true }));
const calls = new Map();
const errors = [];
const held = new Set();
let id = 0;
let mode = 'pass';
ws.addEventListener('message', ({ data }) => {
    const message = JSON.parse(data);
    if (message.id) { calls.get(message.id)?.(message); calls.delete(message.id); }
    if (message.method === 'Runtime.exceptionThrown') errors.push(message.params.exceptionDetails);
    if (message.method === 'Fetch.requestPaused') {
        const requestId = message.params.requestId;
        if (mode === 'slow') held.add(requestId);
        else if (mode === 'error') void send('Fetch.fulfillRequest', {
            requestId, responseCode: 503,
            responseHeaders: [{ name: 'Content-Type', value: 'text/html' }],
            body: Buffer.from('<html><body>PrivateDiagnosticSentinel</body></html>').toString('base64'),
        });
        else void send('Fetch.continueRequest', { requestId });
    }
});
function send(method, params = {}) {
    return new Promise((resolve, reject) => {
        const next = ++id;
        const timeout = setTimeout(() => reject(new Error(`CDP timeout: ${method}`)), 20000);
        calls.set(next, (message) => {
            clearTimeout(timeout);
            if (message.error) reject(new Error(message.error.message));
            else resolve(message.result);
        });
        ws.send(JSON.stringify({ id: next, method, params }));
    });
}
async function evaluate(expression) {
    const result = await send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true });
    if (result.exceptionDetails) throw new Error(JSON.stringify(result.exceptionDetails));
    return result.result?.value;
}
async function until(expression, message) {
    const start = Date.now();
    while (Date.now() - start < 14000) {
        if (await evaluate(expression)) return;
        await new Promise((resolve) => setTimeout(resolve, 100));
    }
    throw new Error(message + ': ' + await evaluate('document.body.innerText.slice(0, 1200)'));
}
const clickFeedback = (text) => evaluate(`[...document.querySelectorAll('[data-public-navigation-feedback] button')].find(button => button.textContent === ${JSON.stringify(text)}).click()`);
const notice = (text) => `document.querySelector('[data-public-navigation-feedback]')?.textContent.includes(${JSON.stringify(text)})`;
const settled = `!document.querySelector('[aria-busy="true"]') && !document.querySelector('[data-public-navigation-feedback]')`;
const submit = () => evaluate(`document.querySelector('form[role="search"]').requestSubmit()`);
mkdirSync('.scratch/public-states', { recursive: true });

try {
    await send('Runtime.enable');
    await send('Page.enable');
    await send('Network.enable');
    await send('Emulation.setEmulatedMedia', { features: [{ name: 'prefers-reduced-motion', value: 'reduce' }] });
    await send('Fetch.enable', { patterns: [
        { urlPattern: baseUrl + '/requests*', resourceType: 'XHR' },
        { urlPattern: baseUrl + '/blood-drives*', resourceType: 'XHR' },
    ] });
    for (const [width, path] of [[1440, '/requests?search=ZZZSENTINEL'], [320, '/blood-drives?search=ZZZSENTINEL']]) {
        await send('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: false });
        await send('Page.navigate', { url: baseUrl + path });
        await until(`location.search.includes('ZZZSENTINEL') && !!document.querySelector('form[role="search"]')`, 'Directory did not mount');
        const emptyText = await evaluate(`document.querySelector('main [data-slot="empty-title"]').textContent`);
        mode = 'slow';
        await submit();
        await until(`!!document.querySelector('[aria-busy="true"]')`, 'Directory did not become busy');
        assert.equal(await evaluate(`document.querySelector('form[role="search"] button[type="submit"]').disabled`), true);
        assert.equal(await evaluate(`document.querySelector('main [data-slot="empty-title"]').textContent`), emptyText);
        await until(notice('Still loading'), 'Missing prolonged-wait guidance');
        await evaluate('window.scrollTo(0, 500)');
        const bounds = await evaluate(`(() => {
            const feedback = document.querySelector('[data-public-navigation-feedback]');
            const header = document.querySelector('header');
            return { feedbackTop: feedback?.getBoundingClientRect().top ?? -1, headerBottom: header?.getBoundingClientRect().bottom ?? 0 };
        })()`);
        assert.ok(bounds.feedbackTop >= bounds.headerBottom - 1, `The feedback banner clears the header (banner top ${bounds.feedbackTop}px, header bottom ${bounds.headerBottom}px)`);
        assert.equal(await evaluate('document.documentElement.scrollWidth > innerWidth'), false);
        let shot = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: false });
        writeFileSync(`.scratch/public-states/${width}-slow.png`, Buffer.from(shot.data, 'base64'));
        await clickFeedback('Stop loading');
        await until(settled, 'Stopping did not release the directory');
        mode = 'pass';
        for (const requestId of held) await send('Fetch.continueRequest', { requestId }).catch(() => {});
        held.clear();
        mode = 'error';
        await submit();
        await until(notice('Service temporarily unavailable'), 'Missing actionable HTTP error');
        assert.equal(await evaluate(`document.querySelector('main [data-slot="empty-title"]').textContent`), emptyText);
        assert.equal(await evaluate('document.body.innerText.includes("PrivateDiagnosticSentinel")'), false);
        assert.equal(await evaluate(`document.querySelector('form[role="search"] button[type="submit"]').disabled`), false);
        assert.equal(await evaluate('document.documentElement.scrollWidth > innerWidth'), false);
        shot = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: false });
        writeFileSync(`.scratch/public-states/${width}-error.png`, Buffer.from(shot.data, 'base64'));
        mode = 'pass';
        await clickFeedback('Try again');
        await until(settled, 'Retry did not recover');
        await send('Network.emulateNetworkConditions', { offline: true, latency: 0, downloadThroughput: -1, uploadThroughput: -1 });
        await until(notice("You're offline"), 'Missing offline feedback');
        await submit();
        await until(`!document.querySelector('[aria-busy="true"]') && ${notice("You're offline")}`, 'Offline read froze the directory');
        await send('Network.emulateNetworkConditions', { offline: false, latency: 0, downloadThroughput: -1, uploadThroughput: -1 });
        await until(notice('Connection restored'), 'Missing reconnect recovery');
        await clickFeedback('Try again');
        await until(settled, 'Offline retry did not recover');
        console.log(`${width}px ${path}: retained content, slow/cancel, service error/retry, offline/reconnect passed`);
    }
    await send('Page.navigate', { url: baseUrl + '/account-link' });
    await until(`location.pathname === '/account-link' && !!document.querySelector('#contact')`, 'Account form did not render');
    await evaluate(`document.querySelector('#contact').value = 'visitor@example.test'`);
    await send('Network.emulateNetworkConditions', { offline: true, latency: 0, downloadThroughput: -1, uploadThroughput: -1 });
    await evaluate('document.querySelector("form").requestSubmit()');
    assert.equal(await evaluate('location.pathname'), '/account-link');
    assert.match(await evaluate('document.querySelector("form [role=status]").textContent'), /offline/);
    assert.equal(await evaluate('document.querySelector("#contact").value'), 'visitor@example.test');
    assert.equal(await evaluate('document.querySelector("button[type=submit]").disabled'), false);
    await send('Network.emulateNetworkConditions', { offline: false, latency: 0, downloadThroughput: -1, uploadThroughput: -1 });
    await until(`document.querySelector('form [role=status]').textContent.includes('connection is back')`, 'Account form did not recover');
    assert.deepEqual(errors, [], 'No uncaught browser errors');
    console.log('Account form: offline input preservation and explicit recovery passed');
} finally {
    await send('Network.emulateNetworkConditions', { offline: false, latency: 0, downloadThroughput: -1, uploadThroughput: -1 }).catch(() => {});
    await send('Fetch.disable').catch(() => {});
    ws.close();
}
