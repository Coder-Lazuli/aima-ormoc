import assert from 'node:assert/strict';

const debugUrl = process.env.CDP_URL ?? 'http://127.0.0.1:9241';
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
const settle = () => new Promise((resolve) => setTimeout(resolve, 650));
try {
    await send('Page.enable');
    await send('Emulation.setFocusEmulationEnabled', { enabled: true });
    await send('Page.navigate', { url: `${baseUrl}/requests` });
    await evaluate(
        `new Promise(resolve => { const timer = setInterval(() => { if (document.querySelector('[data-slot="navigation-menu-trigger"]')) { clearInterval(timer); resolve(true); } }, 100); })`,
    );
    for (const width of [1440, 1024, 980]) {
        await send('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: false });
        for (const index of [0, 1]) {
            await send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: 5, y: 300 });
            await settle();
            const trigger = await evaluate(
                `(() => { const r = document.querySelectorAll('[data-slot="navigation-menu-trigger"]')[${index}].getBoundingClientRect(); return { x: r.x, y: r.y, width: r.width, bottom: r.bottom, right: r.right }; })()`,
            );
            await send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: trigger.x + trigger.width / 2, y: trigger.y + 15 });
            await settle();
            const menu = await evaluate(
                `(() => { const trigger = document.querySelectorAll('[data-slot="navigation-menu-trigger"]')[${index}]; const content = document.getElementById(trigger.getAttribute('aria-controls')); if (!content) return null; const r = content.getBoundingClientRect(); return { left: r.left, right: r.right, top: r.top, height: r.height, expanded: trigger.getAttribute('aria-expanded') }; })()`,
            );
            assert.equal(menu?.expanded, 'true', 'Hover opens the menu');
            assert.ok(menu.height > 0 && menu.top >= trigger.bottom && menu.top - trigger.bottom < 12, 'Menu appears below its trigger');
            assert.ok(
                menu.left <= trigger.x && menu.right >= trigger.x + trigger.width / 2,
                `Menu is anchored to its trigger: ${JSON.stringify({ width, trigger, menu })}`,
            );
            assert.ok(menu.left >= 0 && menu.right <= width, 'Menu stays within the window');
            await send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: menu.left + 20, y: menu.top + 20 });
            await settle();
            assert.equal(
                await evaluate(`document.querySelectorAll('[data-slot="navigation-menu-trigger"]')[${index}].getAttribute('aria-expanded')`),
                'true',
                'Menu stays open when entering the links',
            );
            await send('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Escape', code: 'Escape', windowsVirtualKeyCode: 27 });
            await send('Input.dispatchKeyEvent', { type: 'keyUp', key: 'Escape', code: 'Escape', windowsVirtualKeyCode: 27 });
        }
    }
    console.log('Header dropdown hover positioning: ok');
} finally {
    socket.close();
    await fetch(`${debugUrl}/json/close/${target.id}`);
}
