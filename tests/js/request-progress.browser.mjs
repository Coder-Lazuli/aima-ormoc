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
    assert.fail(`Timed out: ${expression}; ${await evaluate('JSON.stringify({ url: location.href, text: document.body?.innerText.slice(0, 500) })')}`);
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
    await send('Page.navigate', { url: `${baseUrl}/requests` });
    await waitFor(`!!document.querySelector('main a[href*="/requests/"]')`);
    const url = await evaluate(`document.querySelector('main a[href*="/requests/"]').href`);
    await send('Page.navigate', { url });
    await waitFor(`!!document.getElementById('request-progress-title')`);
    const reference = await evaluate(`document.querySelector('[aria-labelledby="request-reference-title"] [data-slot="card-content"] p').textContent`);
    for (const dark of [false, true]) {
        await evaluate(`document.documentElement.classList.toggle('dark', ${dark})`);
        for (const width of [375, 768, 1024, 1440]) {
            await send('Emulation.setDeviceMetricsOverride', { width, height: 1000, deviceScaleFactor: 1, mobile: false });
            await waitFor(`document.getAnimations().every(animation => animation.playState !== 'running')`);
            const layout = await evaluate(`(() => {
                const progress = document.querySelector('[aria-labelledby="request-progress-title"]');
                const locations = document.querySelector('[aria-labelledby="donation-locations-title"]');
                const reference = document.querySelector('[aria-labelledby="request-reference-title"]');
                const qr = document.querySelector('[aria-label="Request reference QR code"]');
                const progressBox = progress.getBoundingClientRect();
                const referenceBox = reference.getBoundingClientRect();
                const guide = document.querySelector('[aria-labelledby="donation-guide-title"]').getBoundingClientRect();
                const qrBox = qr.getBoundingClientRect();
                const code = qr.querySelector('svg, img').getBoundingClientRect();
                const referenceText = reference.querySelector('[data-slot="card-content"] p');
                return {
                    overflow: document.documentElement.scrollWidth > innerWidth,
                    counts: progress.querySelectorAll('dl[aria-label="Request totals"] > div > dd').length,
                    qrFits: code.right <= qrBox.right && code.bottom <= qrBox.bottom,
                    referenceFits: referenceText.scrollWidth <= referenceText.clientWidth && referenceText.getBoundingClientRect().right <= referenceBox.right,
                    twoColumns: referenceBox.left >= progressBox.right && Math.abs(referenceBox.top - progressBox.top) < 2,
                    mobileOrder: progressBox.bottom <= locations.getBoundingClientRect().top && locations.getBoundingClientRect().bottom <= referenceBox.top,
                    guideAfterReference: guide.top >= referenceBox.bottom,
                    guideSteps: document.querySelectorAll('[aria-labelledby="donation-guide-title"] ol > li').length,
                    tableFits: [...document.querySelectorAll('main [data-slot="table-container"]')].every(table => table.scrollWidth <= table.clientWidth),
                    allHoursVisible: [...document.querySelectorAll('main [data-slot="table"] tbody tr')].every(row => row.getBoundingClientRect().bottom <= row.closest('[data-slot="accordion-content"]').getBoundingClientRect().bottom + 1),
                    locationDetailsStacked: [...locations.querySelectorAll('[data-slot="accordion-content"]')].filter(content => content.getBoundingClientRect().height > 0).every(content => {
                        const headings = [...content.querySelectorAll('h3')];
                        const hours = headings.find(heading => heading.textContent === 'Donation hours').parentElement.getBoundingClientRect();
                        const contact = headings.find(heading => heading.textContent === 'Contact').parentElement.getBoundingClientRect();
                        return hours.bottom <= contact.top && Math.abs(hours.left - contact.left) < 1;
                    }),
                    contactsHaveIcons: [...locations.querySelectorAll('a[href^="mailto:"], a[href^="tel:"]')].every(link => !!link.querySelector('svg[aria-hidden="true"]')),
                };
            })()`);
            assert.equal(layout.overflow, false, `No overflow at ${width}px dark=${dark}`);
            assert.equal(layout.counts, 3, 'The three aggregate totals render as a labelled list');
            assert.ok(layout.qrFits && layout.referenceFits && layout.guideAfterReference, 'QR and reference fit their panel, followed by the guide');
            assert.ok(width >= 1024 ? layout.twoColumns : layout.mobileOrder, 'Desktop columns and mobile reading order stay coherent');
            assert.ok(layout.guideSteps > 0, 'The guide lists the donation steps');
            assert.ok(layout.tableFits, 'Hours fit without horizontal scrolling');
            assert.ok(layout.allHoursVisible, `All published days remain visible after resizing to ${width}px dark=${dark}`);
            assert.ok(layout.locationDetailsStacked, `Stack donation hours and contact details at ${width}px dark=${dark}`);
            assert.ok(layout.contactsHaveIcons, 'Contact actions remain visible');
            if ([375, 1440].includes(width)) {
                await evaluate('window.scrollTo(0,0)');
                const screenshot = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true });
                writeFileSync(join(tmpdir(), `aima-request-progress-${width}-${dark ? 'dark' : 'light'}.png`), Buffer.from(screenshot.result.data, 'base64'));
            }
        }
    }
    const shareTrigger = 'main header button[data-slot="dialog-trigger"]';
    const shareDialog = '[data-slot="dialog-content"]';
    const headerActions = await evaluate(`(() => {
        const share = document.querySelector(${JSON.stringify(shareTrigger)});
        return [...share.parentElement.children].map(action => action.textContent.trim());
    })()`);
    const requestingSite = await evaluate(`(() => {
        const { details, donationSites } = JSON.parse(document.getElementById('app').dataset.page).props;
        return donationSites.find(site => site.slug === details?.requesting_facility_slug) ?? null;
    })()`);
    const expectedActions = ['Share'];
    if (requestingSite) expectedActions.unshift('Blood bank details');
    if (requestingSite?.maps_query) expectedActions.unshift('View location (opens in a new tab)');
    assert.deepEqual(headerActions, expectedActions);
    await evaluate(`document.querySelector(${JSON.stringify(shareTrigger)}).focus()`);
    await press('Enter', 13);
    await waitFor(`!!document.querySelector(${JSON.stringify(shareDialog)})`);
    const shareLinks = await evaluate(`(() => {
        const dialog = document.querySelector(${JSON.stringify(shareDialog)});
        return {
            title: dialog.querySelector('[data-slot="dialog-title"]').textContent,
            fields: [...dialog.querySelectorAll('input')].map(input => ({ value: input.value, readOnly: input.readOnly, label: input.labels[0].textContent })),
            actions: [...dialog.querySelector('[data-slot="dialog-footer"]').querySelectorAll('a, button')].map(action => action.textContent.trim()),
            facebookUrl: dialog.querySelector('a').href,
        };
    })()`);
    assert.equal(shareLinks.title, 'Share this request');
    const [publicLink, referenceField] = shareLinks.fields;
    assert.equal(publicLink.label, 'Public progress link');
    assert.equal(referenceField.label, 'Request reference');
    assert.equal(referenceField.value, reference);
    assert.ok(shareLinks.fields.every(field => field.readOnly), 'The share fields can be selected without being edited');
    assert.deepEqual(shareLinks.actions, ['Share to Facebook (opens in a new tab)', 'Close']);
    const facebookUrl = new URL(shareLinks.facebookUrl);
    assert.equal(facebookUrl.origin + facebookUrl.pathname, 'https://www.facebook.com/sharer/sharer.php');
    assert.equal(facebookUrl.searchParams.get('u'), publicLink.value, 'Copy and Facebook share the same public link');
    assert.equal(new URL(facebookUrl.searchParams.get('u')).pathname, new URL(url).pathname, 'Facebook shares the public request page');
    await evaluate(`Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText: async value => { window.__copiedShareValue = value; } } }); document.querySelector('${shareDialog} [aria-label="Copy link"]').click()`);
    await waitFor('!!window.__copiedShareValue');
    assert.equal(await evaluate('window.__copiedShareValue'), publicLink.value);
    await evaluate(`document.querySelector('${shareDialog} [aria-label="Copy reference"]').click()`);
    assert.equal(await evaluate('window.__copiedShareValue'), reference);
    const opened = await evaluate(`(() => {
        const originalOpen = window.open;
        let opened;
        window.open = (...args) => { opened = args; };
        try {
            document.querySelector(${JSON.stringify(`${shareDialog} a`)}).click();
            return opened;
        } finally {
            window.open = originalOpen;
        }
    })()`);
    assert.deepEqual(opened, [shareLinks.facebookUrl, '_blank', 'noopener,noreferrer']);
    await press('Escape', 27);
    await waitFor(`document.activeElement.matches(${JSON.stringify(shareTrigger)})`);

    await evaluate(`document.querySelector('button[aria-label="About these numbers"]').focus()`);
    await press('Enter', 13);
    await waitFor(`document.querySelector('button[aria-label="About these numbers"]').getAttribute('aria-expanded') === 'true'`);
    assert.ok(await evaluate(`document.querySelector('[data-slot="popover-content"]').textContent.includes('A visit may end without a donation.')`));
    await press('Escape', 27);
    await waitFor(`document.querySelector('button[aria-label="About these numbers"]').getAttribute('aria-expanded') === 'false'`);
    await waitFor(`document.activeElement.getAttribute('aria-label') === 'About these numbers'`);
    const successCount = await evaluate(`document.querySelectorAll('[data-sonner-toast][data-type="success"]').length`);
    await evaluate(`Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText: async value => { window.__copiedRequest = value; } } }); document.querySelector('[aria-labelledby="request-reference-title"] button').click()`);
    await waitFor(`document.querySelectorAll('[data-sonner-toast][data-type="success"]').length === ${successCount + 1}`);
    assert.equal(await evaluate('window.__copiedRequest'), reference, 'Copy sends only the reference');
    for (const value of ["{ writeText: async () => { throw new Error('NotAllowedError'); } }", 'undefined']) {
        const errorCount = await evaluate(`document.querySelectorAll('[data-sonner-toast][data-type="error"]').length`);
        await evaluate(`Object.defineProperty(navigator, 'clipboard', { configurable: true, value: ${value} }); document.querySelector('[aria-labelledby="request-reference-title"] button').click()`);
        await waitFor(`document.querySelectorAll('[data-sonner-toast][data-type="error"]').length === ${errorCount + 1}`);
        assert.match(
            await evaluate(`[...document.querySelectorAll('[data-sonner-toast][data-type="error"]')].at(-1).textContent`),
            /copy/i,
            'Failed copy points visitors at the manual copy path',
        );
    }
    const recoveredCount = await evaluate(`document.querySelectorAll('[data-sonner-toast][data-type="success"]').length`);
    await evaluate(`Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText: async value => { window.__copiedRequest = value; } } }); document.querySelector('[aria-labelledby="request-reference-title"] button').click()`);
    await waitFor(`document.querySelectorAll('[data-sonner-toast][data-type="success"]').length === ${recoveredCount + 1}`);
    assert.equal(await evaluate(`new URL(document.querySelector('[aria-labelledby="donation-guide-title"] a').href).pathname`), '/donation-guide', 'The guide links to full donation instructions');
    assert.deepEqual(errors, [], 'No runtime errors');
    console.log('Request progress browser: responsive composition, both themes, hours table, donation guide, QR, keyboard popover and clipboard success/failure pass');
} finally {
    socket.close();
    await fetch(`${debugUrl}/json/close/${target.id}`);
}
