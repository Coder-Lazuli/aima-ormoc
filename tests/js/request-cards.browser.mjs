import assert from 'node:assert/strict';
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
    for (let attempt = 0; attempt < 150; attempt++) {
        if (await evaluate(expression)) return;
        await new Promise((resolve) => setTimeout(resolve, 100));
    }
    assert.fail(`Timed out: ${expression}`);
};

try {
    await send('Page.enable');
    await send('Page.navigate', { url: baseUrl });
    await waitFor(`document.querySelectorAll('#open-requests-title').length > 0
        && [...document.getElementById('open-requests-title').closest('section').querySelectorAll('[data-slot="card"]')].length > 0`);
    for (const dark of [false, true]) {
        await evaluate(`(async () => {
            document.documentElement.classList.toggle('dark', ${dark});
            await Promise.all(document.getAnimations({ subtree: true }).map(animation => animation.finished.catch(() => {})));
        })()`);
        for (const width of [375, 768, 1024, 1440]) {
            await send('Emulation.setDeviceMetricsOverride', { width, height: 1000, deviceScaleFactor: 1, mobile: false });
            const referencesFit = await evaluate(`(() => {
                const heading = document.getElementById('open-requests-title');
                return [...heading.closest('section').querySelectorAll('[data-slot="card"]')].every(card => {
                    const content = card.querySelector('[data-slot="card-content"]');
                    const reference = [...content.querySelectorAll('p')].find(element => element.textContent.includes('Request reference:'));
                    if (!reference?.textContent.includes('Request reference:')) return false;
                    const bounds = reference.getBoundingClientRect();
                    const counts = content.querySelector('dl');
                    const rows = [...counts.children].map(row => ({
                        value: row.querySelector('dd').getBoundingClientRect(),
                        label: row.querySelector('dt').getBoundingClientRect(),
                    }));
                    return bounds.bottom <= counts.getBoundingClientRect().top
                        && bounds.bottom <= card.querySelector('[data-slot="card-footer"]').getBoundingClientRect().top
                        && rows.length > 0
                        && rows.every(({ value, label }, index) =>
                            value.right <= label.left
                            && Math.abs((value.top + value.bottom - label.top - label.bottom) / 2) <= 1
                            && (index === 0 || value.top >= rows[index - 1].value.bottom)
                            && label.right <= counts.getBoundingClientRect().right)
                        && reference.scrollWidth <= reference.clientWidth
                        && bounds.left >= 0 && bounds.right <= innerWidth;
                });
            })()`);
            assert.ok(referencesFit, `Request counts form aligned list rows with the reference above at ${width}px, dark=${dark}`);
            const typography = await evaluate(`(() => {
                const section = document.getElementById('open-requests-title').closest('section');
                return [...section.querySelectorAll('[data-slot="card"]')].map(card => {
                    const probe = document.createElement('span');
                    card.append(probe);
                    probe.className = 'text-foreground';
                    const foreground = getComputedStyle(probe).color;
                    probe.className = 'text-muted-foreground';
                    const muted = getComputedStyle(probe).color;
                    probe.remove();
                    const walker = document.createTreeWalker(card, NodeFilter.SHOW_TEXT);
                    const text = [];
                    while (walker.nextNode()) {
                        const node = walker.currentNode;
                        const parent = node.parentElement;
                        if (!node.textContent.trim() || parent.closest('.sr-only, svg, [data-slot="badge"]')) continue;
                        const style = getComputedStyle(parent);
                        text.push({ text: node.textContent.trim(), size: style.fontSize, weight: style.fontWeight, color: style.color, action: !!parent.closest('[data-slot="button"]') });
                    }
                    return { text, foreground, muted };
                });
            })()`);
            for (const { text, foreground, muted } of typography) {
                // Recorded hierarchy (owner-confirmed 2026-11-04): blood type largest,
                // counts next, copy smallest — no exact size values frozen here.
                const bloodType = text.find((item) => /^(O|A|B|AB)[+−-]$/.test(item.text));
                const countNodes = text.filter((item) => /^\d+$/.test(item.text));
                assert.ok(bloodType, 'The blood type renders as text');
                assert.ok(countNodes.length > 0, 'The aggregate totals render as text');
                const sizes = text.map((item) => parseFloat(item.size));
                assert.equal(parseFloat(bloodType.size), Math.max(...sizes), 'The blood type is the largest text on the card');
                const countSize = Math.min(...countNodes.map((item) => parseFloat(item.size)));
                const smallestCopy = Math.min(...text.filter((item) => !countNodes.includes(item)).map((item) => parseFloat(item.size)));
                assert.ok(countSize > smallestCopy, 'The counts are set larger than the body copy');
                assert.ok(text.every(item => ['400', '500', '600'].includes(item.weight)), 'Request card copy preserves normal, registry medium and semibold weights');
                assert.ok(text.every(item => item.action || [foreground, muted].includes(item.color)), `Card information uses default or muted text colors at ${width}px, dark=${dark}: ${JSON.stringify({ text, foreground, muted })}`);
            }
        }
    }
    console.log('Homepage request cards: aligned count rows and type scale at all widths in both themes');
} finally {
    await evaluate(`document.documentElement.classList.remove('dark')`);
    await send('Emulation.clearDeviceMetricsOverride');
    socket.close();
    await fetch(`${debugUrl}/json/close/${target.id}`);
}
