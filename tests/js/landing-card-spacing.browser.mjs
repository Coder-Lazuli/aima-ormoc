import assert from 'node:assert/strict';
import { Buffer } from 'node:buffer';
import { writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import process from 'node:process';

const debugUrl = process.env.CDP_URL ?? 'http://127.0.0.1:9233';
const baseUrl = process.env.PUBLIC_BASE_URL ?? 'https://aima-ormoc.test';
const target = await (await fetch(`${debugUrl}/json/new?about:blank`, { method: 'PUT' })).json();
const socket = new WebSocket(target.webSocketDebuggerUrl);
await new Promise((resolve) => socket.addEventListener('open', resolve, { once: true }));
let id = 0;
const pending = new Map();
socket.addEventListener('message', ({ data }) => {
    const message = JSON.parse(data);
    if (message.id) {
        pending.get(message.id)?.(message);
        pending.delete(message.id);
    }
});
const send = (method, params = {}) =>
    new Promise((resolve) => {
        pending.set(++id, resolve);
        socket.send(JSON.stringify({ id, method, params }));
    });
const evaluate = async (expression) => {
    const response = await send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true });
    assert.ok(!response.result?.exceptionDetails, JSON.stringify(response.result?.exceptionDetails));
    return response.result.result.value;
};

try {
    await send('Page.enable');
    await send('Page.navigate', { url: baseUrl });
    for (let attempt = 0; attempt < 150; attempt++) {
        if (await evaluate(`document.querySelectorAll('main [data-slot="card"]').length > 0`)) break;
        await new Promise((resolve) => setTimeout(resolve, 100));
    }
    const cardCount = await evaluate(`document.querySelectorAll('main [data-slot="card"]').length`);
    assert.ok(cardCount > 0, 'The homepage renders cards to check');
    // Checks are content-independent: they hold for whatever cards the server
    // renders, so the suite does not depend on how many fixtures the database seeds.
    for (const dark of [false, true]) {
        await evaluate(`(async () => {
            document.documentElement.classList.toggle('dark', ${dark});
            await Promise.all(document.getAnimations({ subtree: true }).map(animation => animation.finished.catch(() => {})));
        })()`);
        for (const width of [375, 768, 1024, 1440]) {
            await send('Emulation.setDeviceMetricsOverride', { width, height: 1000, deviceScaleFactor: 1, mobile: false });
            const cards = await evaluate(`(() => [...document.querySelectorAll('main [data-slot="card"]')].map(card => ({
                label: card.querySelector('h2, h3, dt, [data-slot="card-title"]')?.textContent?.trim() || '(unlabelled card)',
                overflow: card.scrollWidth - card.clientWidth,
                readable: card.getBoundingClientRect().height > 0
                    && (card.textContent ?? '').trim().length > 0,
            })))()`);
            assert.ok(cards.length > 0, `Cards render at ${width}px, dark=${dark}`);
            for (const card of cards) {
                assert.ok(card.overflow <= 1, `${card.label}: content stays inside the card at ${width}px, dark=${dark} (overflow ${card.overflow}px)`);
                assert.ok(card.readable, `${card.label}: the card exposes readable text at ${width}px, dark=${dark}`);
            }
            assert.equal(await evaluate('document.documentElement.scrollWidth > innerWidth'), false, `No overflow at ${width}px, dark=${dark}`);
            if ([375, 1440].includes(width)) {
                for (const selector of ['#open-requests-title', '#blood-drives', '#facilities', '#donation-guide', '#mobile-app']) {
                    await evaluate(`document.querySelector('${selector}').scrollIntoView({ block: 'start' })`);
                    const screenshot = await send('Page.captureScreenshot', { format: 'png' });
                    writeFileSync(
                        join(tmpdir(), `aima-card-containment-${selector.slice(1)}-${width}-${dark ? 'dark' : 'light'}.png`),
                        Buffer.from(screenshot.result.data, 'base64'),
                    );
                }
            }
        }
    }
    console.log(`Landing page: ${cardCount} cards contained and readable at all widths in both themes`);
} finally {
    await evaluate(`document.documentElement.classList.remove('dark')`);
    await send('Emulation.clearDeviceMetricsOverride');
    socket.close();
    await fetch(`${debugUrl}/json/close/${target.id}`);
}
