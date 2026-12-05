import assert from 'node:assert/strict';
import { Buffer } from 'node:buffer';
import { writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import process from 'node:process';

const debugUrl = process.env.CDP_URL ?? 'http://127.0.0.1:9241';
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

try {
    await send('Page.enable');
    await send('Runtime.enable');
    await send('Page.bringToFront');
    await send('Emulation.setFocusEmulationEnabled', { enabled: true });
    await send('Page.navigate', { url: `${baseUrl}/facilities/prc-ormoc-city` });
    await waitFor(`!!document.getElementById('donation-needs-title')`);
    await evaluate('document.fonts.ready.then(() => true)');
    await evaluate(`document.querySelector('main img').decode().then(() => true)`);
    await waitFor(`!!document.getElementById('facility-guide-title')`);
    await evaluate(`document.querySelector('[aria-labelledby="facility-guide-title"]').scrollIntoView()`);
    await evaluate(`document.querySelector('[aria-labelledby="facility-guide-title"] img').decode().then(() => true)`);
    await evaluate('window.scrollTo(0, 0)');
    const supply = await evaluate(`JSON.parse(document.getElementById('app').dataset.page).props.facility.scarcity_groups`);
    const orderedSupply = [...supply].sort((a, b) => Number(b.critical) - Number(a.critical));
    assert.ok(supply.length > 0, 'This browser fixture needs published supply to exercise disclosure');
    const triggerSelector = '[aria-labelledby="donation-needs-title"] button[aria-expanded]';
    assert.equal(await evaluate(`document.querySelector('${triggerSelector}').getAttribute('aria-expanded')`), 'false', 'Full supply starts collapsed');
    for (const dark of [false, true]) {
        await evaluate(`document.documentElement.classList.toggle('dark', ${dark})`);
        await waitFor(`[...document.querySelectorAll('[aria-labelledby="facility-visit-title"] tbody tr')].every(tr => getComputedStyle(tr.querySelector('td')).color === getComputedStyle(tr.querySelector('th')).color)`);
        for (const width of [375, 768, 1024, 1440]) {
            await send('Emulation.setDeviceMetricsOverride', { width, height: 1000, deviceScaleFactor: 1, mobile: false });
            const state = await evaluate(`(() => {
                const image = document.querySelector('main img');
                const banner = document.querySelector('[aria-labelledby="facility-name"]').getBoundingClientRect();
                const title = document.querySelector('main h1').getBoundingClientRect();
                const needs = document.querySelector('[aria-labelledby="donation-needs-title"]').getBoundingClientRect();
                const visit = document.querySelector('[aria-labelledby="facility-visit-title"]').getBoundingClientRect();
                const rows = [...document.querySelectorAll('[aria-label="Reported blood supply"] > [role="listitem"]')];
                return {
                    overflow: document.documentElement.scrollWidth > innerWidth,
                    clipped: [...document.querySelectorAll('main [data-slot="card"], main [data-slot="item"], main h1')].some(el => el.scrollWidth > el.clientWidth + 1),
                    imageWidth: image.getBoundingClientRect().width,
                    contentWidth: document.documentElement.clientWidth,
                    imageFit: getComputedStyle(image).objectFit,
                    titleInsideBanner: title.top >= banner.top && title.bottom <= banner.bottom,
                    imageBehindTitle: image.getBoundingClientRect().top <= title.top && image.getBoundingClientRect().bottom >= title.bottom,
                    needsFirst: needs.bottom <= visit.top,
                    criticalFirst: rows.every((row, index) => !row.querySelector('[data-slot="badge"]') || rows.slice(0, index).every(previous => previous.querySelector('[data-slot="badge"]'))),
                    supplyRows: rows.length,
                    details: rows.map(row => row.innerText),
                    schedules: [...document.querySelectorAll('[aria-labelledby="facility-visit-title"] table')].map(table => ({
                        name: table.getAttribute('aria-label'),
                        headings: [...table.querySelectorAll('thead th')].map(th => th.textContent.trim()),
                        alignedHours: [...table.querySelectorAll('tbody td')].every(td => getComputedStyle(td).textAlign === 'right'),
                        readableHours: [...table.querySelectorAll('tbody tr')].every(tr => getComputedStyle(tr.querySelector('td')).color === getComputedStyle(tr.querySelector('th')).color),
                        colors: [...table.querySelectorAll('tbody tr')].slice(0, 1).map(tr => ({ table: getComputedStyle(table).color, day: getComputedStyle(tr.querySelector('th')).color, hours: getComputedStyle(tr.querySelector('td')).color })),
                        dividedRows: [...table.querySelectorAll('tbody tr')].slice(0, -1).every(tr => getComputedStyle(tr).borderBottomWidth === '1px'),
                    })),
                    guideBanner: (() => {
                        const guide = document.querySelector('[aria-labelledby="facility-guide-title"]');
                        const photo = guide.querySelector('img');
                        return photo.complete && photo.naturalWidth > 0 && getComputedStyle(photo).objectFit === 'cover' && !!guide.querySelector('a[href$="/donation-guide"]');
                    })(),
                    fontSizes: [...new Set(rows.flatMap(row => [...row.querySelectorAll('h3, li span:not([data-slot="badge"])')].map(el => getComputedStyle(el).fontSize)))].sort(),
                    fontWeights: [...new Set(rows.flatMap(row => [...row.querySelectorAll('h3, li span:not([data-slot="badge"])')].map(el => getComputedStyle(el).fontWeight)))].sort(),
                    defaultBadges: rows.every(row => [...row.querySelectorAll('[data-slot="badge"]')].every(badge => getComputedStyle(badge).fontSize === '12px' && getComputedStyle(badge).fontWeight === '500')),
                    alignedToolbar: (() => {
                        const button = document.querySelector('${triggerSelector}').getBoundingClientRect();
                        const count = document.querySelector('${triggerSelector}').previousElementSibling.getBoundingClientRect();
                        return Math.abs(button.top + button.height / 2 - count.top - count.height / 2) < 1 && button.left >= count.right;
                    })(),
                };
            })()`);
            assert.equal(state.overflow || state.clipped, false, `No overflow or clipped content at ${width}px dark=${dark}`);
            assert.equal(state.imageWidth, state.contentWidth, 'The facility image fills the page width');
            assert.equal(state.imageFit, 'cover');
            assert.ok(state.titleInsideBanner && state.imageBehindTitle, 'The identity sits over the full-width image banner');
            assert.ok(state.needsFirst && state.criticalFirst, 'Supply leads with critical combinations');
            assert.equal(state.schedules.length, 2, 'Both published schedules have separate tables');
            for (const schedule of state.schedules) {
                assert.deepEqual(schedule.headings, ['Day', 'Hours'], `${schedule.name} has clear column headings`);
                assert.ok(schedule.alignedHours && schedule.dividedRows, 'Hours align right and rows have subtle dividers');
                assert.ok(schedule.readableHours, `Hours use the same readable foreground as their day labels: ${JSON.stringify(schedule.colors)}`);
            }
            assert.ok(state.guideBanner, 'The guide banner has a loaded image and a working destination');
            assert.equal(state.supplyRows, Math.min(3, supply.length), 'Show at most three labels, including when many combinations are critical');
            assert.deepEqual(state.fontSizes, ['14px', '24px'], 'Supply cards use only two font sizes');
            assert.deepEqual(state.fontWeights, ['400', '600'], 'Supply cards use only default and semibold weights');
            assert.ok(state.defaultBadges, 'Supply badges retain the shared typography defaults');
            if (width >= 768) assert.ok(state.alignedToolbar, 'Counts and the top-right action share one row');
            for (const [index, group] of orderedSupply.slice(0, 3).entries()) {
                assert.ok(state.details[index].includes(group.blood_type), 'Preview cards lead with their blood type');
                for (const line of group.components) {
                    assert.ok(state.details[index].includes(line.component) && state.details[index].includes(line.text), 'Preview cards include each component and its published supply details');
                }
            }
            if ([375, 1440].includes(width)) {
                await evaluate('window.scrollTo(0, 0)');
                const screenshot = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true });
                const filename = join(tmpdir(), `aima-facility-detail-${width}-${dark ? 'dark' : 'light'}.png`);
                writeFileSync(filename, Buffer.from(screenshot.result.data, 'base64'));
                console.log(filename);
            }
            await evaluate(`document.querySelector('${triggerSelector}').focus()`);
            await send('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13, text: '\r' });
            await send('Input.dispatchKeyEvent', { type: 'keyUp', key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13 });
            await waitFor(`document.querySelector('${triggerSelector}').getAttribute('aria-expanded') === 'true'`);
            await waitFor(`document.querySelectorAll('[aria-label="Reported blood supply"] > [role="listitem"]').length === ${supply.length}`);
            const expanded = await evaluate(`(() => {
                const section = document.querySelector('[aria-labelledby="donation-needs-title"]');
                const rows = [...section.querySelectorAll('[aria-label="Reported blood supply"] > [role="listitem"]')];
                return {
                    rows: rows.map(row => row.innerText.replace(/\\s+/g, ' ').trim()),
                    summary: section.innerText,
                    overflow: document.documentElement.scrollWidth > innerWidth,
                    clipped: rows.some(row => row.scrollWidth > row.clientWidth + 1),
                    focusVisible: document.activeElement.matches(':focus-visible') && (getComputedStyle(document.activeElement).outlineStyle !== 'none' || getComputedStyle(document.activeElement).boxShadow !== 'none'),
                    buttonLabel: section.querySelector('button[aria-expanded]').innerText,
                };
            })()`);
            assert.equal(expanded.overflow || expanded.clipped, false, `Expanded supply fits at ${width}px dark=${dark}`);
            assert.ok(expanded.focusVisible, 'The view-all button has visible keyboard focus');
            assert.ok(expanded.buttonLabel.includes('Show fewer supply updates'), 'The expanded control describes its collapse action');
            assert.ok(expanded.summary.includes(`${supply.length} supply ${supply.length === 1 ? 'update' : 'updates'}`));
            const criticalCount = supply.filter(row => row.critical).length;
            if (criticalCount > 0) assert.ok(expanded.summary.includes(`${criticalCount} critical ${criticalCount === 1 ? 'supply' : 'supplies'}`));
            for (const [index, row] of orderedSupply.entries()) {
                for (const part of [...row.label.split(/\s+—\s+/), ...row.text.split(/\s+—\s+/)]) {
                    assert.ok(expanded.rows[index].includes(part), `Preserve published content: ${part}`);
                }
            }
            assert.ok(expanded.rows.every(row => !row.includes('—')), 'Hierarchy replaces em-dash separators');
            if ([375, 1440].includes(width)) {
                await evaluate(`document.querySelector('[aria-labelledby="donation-needs-title"]').scrollIntoView()`);
                const screenshot = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true });
                const filename = join(tmpdir(), `aima-facility-supply-${width}-${dark ? 'dark' : 'light'}.png`);
                writeFileSync(filename, Buffer.from(screenshot.result.data, 'base64'));
                console.log(filename);
            }
            await evaluate(`document.querySelector('${triggerSelector}').focus()`);
            await send('Input.dispatchKeyEvent', { type: 'keyDown', key: ' ', code: 'Space', windowsVirtualKeyCode: 32, text: ' ' });
            await send('Input.dispatchKeyEvent', { type: 'keyUp', key: ' ', code: 'Space', windowsVirtualKeyCode: 32 });
            await waitFor(`document.querySelector('${triggerSelector}').getAttribute('aria-expanded') === 'false'`);
            assert.equal(await evaluate(`document.querySelectorAll('[aria-label="Reported blood supply"] > [role="listitem"]').length`), 3, 'Collapsing restores the three-card preview without duplicates');
        }
    }
    const maps = await evaluate(`(() => {
        const link = document.querySelector('main a[href*="google.com/maps"]');
        const open = window.open;
        const calls = [];
        window.open = (...args) => { calls.push(args); return null; };
        try { link.click(); } finally { window.open = open; }
        return { href: link.href, calls };
    })()`);
    assert.deepEqual(maps.calls, [[maps.href, '_blank', 'noopener,noreferrer']], 'Maps open through the browser');
    assert.ok(await evaluate(`[...document.querySelectorAll('main a[href^="tel:"], main a[href^="mailto:"]')].every(link => link.getAttribute('href').startsWith('tel:') || link.getAttribute('href').startsWith('mailto:'))`), 'Contact URI schemes survive Inertia rendering');
    await evaluate(`document.querySelector('main a').focus()`);
    await send('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Tab', code: 'Tab', windowsVirtualKeyCode: 9 });
    await send('Input.dispatchKeyEvent', { type: 'keyUp', key: 'Tab', code: 'Tab', windowsVirtualKeyCode: 9 });
    assert.ok(await evaluate(`document.activeElement.closest('main') !== null && document.activeElement.matches(':focus-visible') && (getComputedStyle(document.activeElement).outlineStyle !== 'none' || getComputedStyle(document.activeElement).boxShadow !== 'none')`), 'Keyboard focus is visible');
    await evaluate(`document.querySelector('main img').dispatchEvent(new Event('error'))`);
    await waitFor(`document.querySelector('main img').getAttribute('src') === '/images/landing/blood-bank-placeholder.svg'`);
    await evaluate(`document.querySelector('main img').decode().then(() => true)`);
    assert.equal(await evaluate(`document.querySelector('main img').alt`), '', 'Failed photos use a decorative fallback');
    await evaluate(`document.querySelector('main a[href$="/donation-guide"]').click()`);
    await waitFor(`location.pathname === '/donation-guide' && !document.getElementById('donation-needs-title')`);
    await send('Page.navigate', { url: `${baseUrl}/facilities/gatchalian-medical-center` });
    await waitFor(`!!document.querySelector('[data-slot="alert"][role="note"]')`);
    for (const dark of [false, true]) {
        await evaluate(`document.documentElement.classList.toggle('dark', ${dark})`);
        const infoNote = await evaluate(`(() => {
            const note = document.querySelector('[data-slot="alert"][role="note"]');
            const probe = document.createElement('div');
            probe.className = 'bg-info text-info-foreground';
            document.body.append(probe);
            const expected = getComputedStyle(probe);
            const matches = getComputedStyle(note).backgroundColor === expected.backgroundColor && getComputedStyle(note).color === expected.color && getComputedStyle(note.querySelector('[data-slot="alert-description"]')).color === expected.color;
            probe.remove();
            return matches;
        })()`);
        assert.ok(infoNote, `Blood station guidance uses the theme's info background and foreground dark=${dark}`);
    }
    assert.deepEqual(errors, [], 'No runtime errors');
    console.log('Facility detail browser: four widths, both themes, preview cap, full supply content, keyboard disclosure, maps, contacts, photo fallback and guide navigation pass');
} finally {
    socket.close();
    await fetch(`${debugUrl}/json/close/${target.id}`);
}
