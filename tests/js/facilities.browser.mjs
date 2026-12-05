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
const errors = [];
socket.addEventListener('message', ({ data }) => {
    const message = JSON.parse(data);
    if (message.method === 'Runtime.exceptionThrown') errors.push(message.params.exceptionDetails.text);
    if (message.id) {
        pending.get(message.id)?.(message);
        pending.delete(message.id);
    }
});
const send = (method, params = {}) => new Promise((resolve) => {
    pending.set(++id, resolve);
    socket.send(JSON.stringify({ id, method, params }));
});
const evaluate = async (expression) => {
    const response = await send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true });
    assert.ok(!response.result?.exceptionDetails, JSON.stringify(response.result?.exceptionDetails));
    return response.result.result.value;
};
const waitFor = async (expression) => {
    for (let attempt = 0; attempt < 100; attempt++) {
        if (await evaluate(expression)) return;
        await new Promise((resolve) => setTimeout(resolve, 100));
    }
    assert.fail(`Timed out: ${expression}`);
};
const press = async (key, windowsVirtualKeyCode) => {
    await send('Input.dispatchKeyEvent', { type: 'keyDown', key, code: key, windowsVirtualKeyCode, text: key === 'Enter' ? '\r' : undefined });
    await send('Input.dispatchKeyEvent', { type: 'keyUp', key, code: key, windowsVirtualKeyCode });
};

try {
    await send('Page.enable');
    await send('Runtime.enable');
    await send('Page.bringToFront');
    await send('Emulation.setFocusEmulationEnabled', { enabled: true });
    await send('Page.navigate', { url: `${baseUrl}/facilities` });
    await waitFor(`!!document.getElementById('facility-filters')`);
    const total = await evaluate(`document.querySelectorAll('main [data-slot="card"]').length`);
    assert.ok(total > 0, 'Live fixtures have facilities');
    for (const dark of [false, true]) {
        await evaluate(`document.documentElement.classList.toggle('dark', ${dark})`);
        for (const width of [375, 768, 1024, 1440]) {
            await send('Emulation.setDeviceMetricsOverride', { width, height: 1000, deviceScaleFactor: 1, mobile: false });
            await evaluate(`document.querySelector('form[role="search"]').scrollIntoView({block:'center'})`);
            assert.equal(await evaluate(`document.documentElement.scrollWidth > innerWidth`), false, `No overflow at ${width}px dark=${dark}`);
            const layout = await evaluate(`(() => {
                const input = document.querySelector('[data-slot="input-group"]').getBoundingClientRect();
                const button = document.querySelector('button[type="submit"]').getBoundingClientRect();
                return { gap: button.left - input.right, buttonVisible: button.width > 0 && button.height > 0 };
            })()`);
            assert.ok(layout.gap > 0 && layout.buttonVisible, 'Search submit sits beside the input without overlapping it');
            const choices = await evaluate(`[...document.querySelectorAll('[data-slot="toggle-group-item"]')].map((button) => button.textContent.trim())`);
            for (const label of ['All Facilities', 'Blood Banks', 'Blood Stations']) {
                assert.ok(choices.includes(label), `The ${label} choice is offered`);
            }
            assert.ok(await evaluate(`[...document.querySelectorAll('#facility-filters button')].every(button => {
                const box = button.getBoundingClientRect();
                return box.width > 0 && box.left >= 0 && box.right <= innerWidth && !button.closest('[data-slot="popover-content"]');
            })`), 'All facility types are visible on the page and fit the viewport');
            if ([375, 1440].includes(width)) {
                await evaluate('window.scrollTo(0,0)');
                await evaluate(`Promise.all([...document.querySelectorAll('main img')].map(img => img.decode().catch(() => {})))`);
                const screenshot = await send('Page.captureScreenshot', { format: 'png' });
                writeFileSync(join(tmpdir(), `aima-facilities-${width}-${dark ? 'dark' : 'light'}.png`), Buffer.from(screenshot.result.data, 'base64'));
            }
        }
    }
    await evaluate(`document.querySelector('#facility-filters button').focus()`);
    await press('ArrowRight', 39);
    await waitFor(`document.activeElement.textContent === 'Blood Banks'`);
    await press('Enter', 13);
    await waitFor(`document.querySelectorAll('#facility-filters button')[1].getAttribute('aria-checked') === 'true'`);
    assert.ok(await evaluate(`[...document.querySelectorAll('main [data-slot="card"] [data-slot="badge"]')].every(b => b.textContent === 'Blood Bank')`));
    const bankCount = await evaluate(`document.querySelectorAll('main [data-slot="card"]').length`);
    assert.ok(bankCount > 0, 'Blood bank filter has matching cards');
    await evaluate(`document.querySelectorAll('[data-slot="toggle-group-item"]')[1].click()`);
    assert.equal(await evaluate(`document.querySelectorAll('main [data-slot="card"]').length`), bankCount, 'Selected kind cannot be deselected into invalid state');
    await evaluate(`document.getElementById('facility-search').focus()`);
    await send('Input.insertText', { text: '  ' });
    await press('Enter', 13);
    await waitFor(`document.getElementById('facility-search').value === ''`);
    assert.equal(await evaluate(`document.querySelectorAll('#facility-filters button')[1].getAttribute('aria-checked')`), 'true', 'Submitting search preserves the facility type');
    await evaluate(`document.getElementById('facility-search').focus()`);
    await send('Input.insertText', { text: 'no-such-facility-zzzz' });
    await waitFor(`!!document.querySelector('main [data-slot="empty"]')`);
    assert.ok(await evaluate(`document.querySelector('[role="status"]').textContent.includes('Showing 0')`));
    await evaluate(`document.querySelector('[data-slot="empty-content"] button').click()`);
    await waitFor(`document.querySelectorAll('main [data-slot="card"]').length === ${total}`);
    assert.equal(await evaluate(`document.getElementById('facility-search').value`), '');
    assert.equal(await evaluate(`document.querySelector('#facility-filters button').getAttribute('aria-checked')`), 'true');
    assert.deepEqual(errors, [], 'No browser runtime errors');
    console.log('Facility directory browser: visible filters, keyboard selection, search, reset, both themes and 375/768/1024/1440px pass');
} finally {
    socket.close();
    await fetch(`${debugUrl}/json/close/${target.id}`);
}
