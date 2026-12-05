import assert from 'node:assert/strict';
import { writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const debugUrl = process.env.CDP_URL ?? 'http://127.0.0.1:9234';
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
const evaluate = async (expression) =>
    (await send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true })).result?.result?.value;

try {
    await send('Page.enable');
    await send('Page.navigate', {
        url: `${process.env.PROTOTYPE_BASE_URL ?? 'http://127.0.0.1:5181'}/resources/js/pages/open-requests-prototype.html?variant=A&request=DEMO-001`,
    });
    assert.equal(await evaluate(`new Promise(resolve => {
        let attempts = 0;
        const timer = setInterval(() => {
            if ([...document.querySelectorAll('button')].some(button => button.textContent.includes('About these numbers'))) {
                clearInterval(timer);
                resolve(true);
            } else if (++attempts === 100) {
                clearInterval(timer);
                resolve(false);
            }
        }, 100);
    })`), true, 'Request details load');

    for (const width of process.env.LOCATION_ONLY ? [] : [375, 768, 1024, 1440]) {
        await send('Emulation.setDeviceMetricsOverride', { width, height: 1000, deviceScaleFactor: 1, mobile: false });
        for (const dark of [false, true]) {
            const state = await evaluate(`(async () => {
                document.documentElement.classList.toggle('dark', ${dark});
                const trigger = [...document.querySelectorAll('button')].find(button => button.textContent.includes('About these numbers'));
                const closed = trigger.getAttribute('aria-expanded') === 'false';
                trigger.click();
                await new Promise(resolve => setTimeout(resolve, 350));
                const panel = document.getElementById(trigger.getAttribute('aria-controls'));
                const alert = panel.querySelector('[data-slot="alert"]');
                const box = alert?.getBoundingClientRect();
                const context = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
                const luminance = (color) => {
                    context.fillStyle = color;
                    context.fillRect(0, 0, 1, 1);
                    const channels = [...context.getImageData(0, 0, 1, 1).data].slice(0, 3).map(value => {
                        const channel = value / 255;
                        return channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4;
                    });
                    return channels[0] * 0.2126 + channels[1] * 0.7152 + channels[2] * 0.0722;
                };
                const background = luminance(getComputedStyle(alert).backgroundColor);
                const contrast = [...alert.querySelectorAll('dt, dd, p')].map(element => {
                    const foreground = luminance(getComputedStyle(element).color);
                    return (Math.max(background, foreground) + 0.05) / (Math.min(background, foreground) + 0.05);
                });
                const result = {
                    contrast,
                    labelWeight: getComputedStyle(alert.querySelector('dt')).fontWeight,
                    bodyWeight: getComputedStyle(alert.querySelector('dd')).fontWeight,
                    closed,
                    open: trigger.getAttribute('aria-expanded') === 'true',
                    text: alert?.textContent,
                    muted: alert?.classList.contains('bg-muted'),
                    visible: !!box && box.height > 0 && box.left >= 0 && box.right <= innerWidth,
                    overflow: document.documentElement.scrollWidth > innerWidth,
                };
                trigger.click();
                await new Promise(resolve => setTimeout(resolve, 350));
                return result;
            })()`);
            assert.ok(state?.closed && state.open, 'Count help remains collapsible');
            assert.ok(state.muted && state.visible && !state.overflow, `Gray callout fits at ${width}px, dark=${dark}`);
            assert.ok(state.contrast.length === 7 && state.contrast.every(ratio => ratio >= 4.5), `All callout text meets 4.5:1 contrast at ${width}px, dark=${dark}: ${state.contrast}`);
            assert.ok(state.contrast[0] > state.contrast[1], 'Labels have stronger contrast than definitions');
            assert.ok(Number(state.labelWeight) > Number(state.bodyWeight), 'Labels remain visually stronger than definitions');
            for (const text of ['Still needed', 'Donations ongoing', 'Units ready', 'These totals cover the whole request.']) {
                assert.ok(state.text.includes(text), `Callout retains ${text}`);
            }
        }
    }

    await send('Page.navigate', {
        url: `${process.env.PROTOTYPE_BASE_URL ?? 'http://127.0.0.1:5181'}/resources/js/pages/open-requests-prototype.html?variant=A&request=DEMO-002`,
    });
    assert.equal(await evaluate(`new Promise(resolve => {
        let attempts = 0;
        const timer = setInterval(() => {
            if (document.body.textContent.includes('The requesting facility is a blood station.')) {
                clearInterval(timer);
                resolve(true);
            } else if (++attempts === 100) {
                clearInterval(timer);
                resolve(false);
            }
        }, 100);
    })`), true, 'Blood station request shows collection guidance');
    for (const width of [375, 1440]) {
        await send('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: false });
        const locations = await evaluate(`(async () => {
            const trigger = [...document.querySelectorAll('button')].find(button => button.textContent.includes('Sample Community Blood Bank'));
            const hasAddress = trigger.textContent.includes('Example address');
            if (trigger.getAttribute('aria-expanded') !== 'true') trigger.click();
            await new Promise(resolve => setTimeout(resolve, 350));
            const panel = document.getElementById(trigger.getAttribute('aria-controls'));
            const details = panel.textContent;
            panel.querySelector('button').click();
            await new Promise(resolve => setTimeout(resolve, 200));
            const sheet = document.querySelector('[role="dialog"]');
            const opened = sheet?.textContent.includes('Sample Community Blood Bank');
            document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
            await new Promise(resolve => setTimeout(resolve, 200));
            return { hasAddress, details, opened, overflow: document.documentElement.scrollWidth > innerWidth };
        })()`);
        assert.ok(locations?.hasAddress && locations.opened && !locations.overflow, `Location selection works at ${width}px`);
        assert.ok(locations.details.includes('Contact') && locations.details.includes('Donation hours'), 'Location details stay grouped');
        if (process.env.LOCATION_SCREENSHOTS) {
            await evaluate(`[...document.querySelectorAll('[data-slot="card-title"]')].find(element => element.textContent.includes('Suggested donation locations'))?.scrollIntoView()`);
            const screenshot = await send('Page.captureScreenshot', { format: 'png' });
            writeFileSync(join(tmpdir(), `aima-locations-${width}.png`), Buffer.from(screenshot.result.data, 'base64'));
        }
    }

    console.log(process.env.LOCATION_ONLY ? 'Donation location details: ok' : 'Request count accordion and donation locations: ok');
} finally {
    await send('Page.close');
    socket.close();
}
