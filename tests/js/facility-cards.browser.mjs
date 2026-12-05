import assert from 'node:assert/strict';
import { Buffer } from 'node:buffer';
import { writeFileSync } from 'node:fs';
import { createRequire } from 'node:module';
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
    for (const path of ['/', '/facilities']) {
        await send('Page.navigate', { url: `${baseUrl}${path}` });
        const selector = path === '/' ? '#facilities [data-slot="card"]' : 'main [data-slot="card"]';
        await waitFor(`document.querySelectorAll('${selector}').length > 0 && document.body.textContent.includes('Donation hours today')`);
        await evaluate('document.fonts.ready.then(() => true)');
        await evaluate(`Promise.all([...document.querySelectorAll('${selector} img')].map(image => {
            image.loading = 'eager';
            return image.decode();
        })).then(() => true)`);
        const mapNavigation = await evaluate(`(() => {
            const link = document.querySelector('${selector} a[href*="google.com/maps"]');
            const originalOpen = window.open;
            const calls = [];
            window.open = (...args) => { calls.push(args); return null; };
            try { link.click(); } finally { window.open = originalOpen; }
            return { calls, href: link.href };
        })()`);
        assert.deepEqual(mapNavigation.calls, [[mapNavigation.href, '_blank', 'noopener,noreferrer']], 'The real Inertia Link opens maps through the browser');

        if (path === '/') {
            const directory = await evaluate(`document.querySelector('#facilities a[data-variant="ghost"]').getAttribute('href')`);
            assert.equal(new URL(directory, baseUrl).pathname, '/facilities', 'The homepage facilities section links to the directory');
            const brokenImages = await evaluate(`[...document.querySelectorAll('main img')].filter(img => img.complete && !img.naturalWidth).length`);
            assert.equal(brokenImages, 0, 'No broken images in main');
        }
        for (const width of [390, 768, 1440]) {
            await send('Emulation.setDeviceMetricsOverride', { width, height: 1000, deviceScaleFactor: 1, mobile: false });
            for (const dark of [false, true]) {
                await evaluate(`(async () => {
                    document.documentElement.classList.toggle('dark', ${dark});
                    await Promise.all(document.getAnimations({ subtree: true }).map(animation => animation.finished.catch(() => {})));
                })()`);
                const state = await evaluate(`(() => {
                    const cards = [...document.querySelectorAll('${selector}')];
                    return {
                        overflow: document.documentElement.scrollWidth > innerWidth,
                        cards: cards.map(card => {
                            const image = card.querySelector('img');
                            const imageBounds = image.getBoundingClientRect();
                            const footer = card.querySelector('[data-slot="card-footer"]');
                            const action = footer.querySelector('a');
                            const address = card.querySelector('a[href*="google.com/maps"]');
                            const call = card.querySelector('a[href^="tel:"]');
                            const title = card.querySelector('[data-slot="card-title"]').getBoundingClientRect();
                            const badge = card.querySelector('[data-slot="badge"]').getBoundingClientRect();
                            return {
                                title: card.querySelector('[data-slot="card-title"]').textContent,
                                ratio: imageBounds.width / imageBounds.height,
                                imageFit: getComputedStyle(image).objectFit,
                                imageSource: new URL(image.src).pathname,
                                imageAlt: image.alt,
                                imageLoaded: image.complete && image.naturalWidth > 0,
                                imageOverlay: image.nextElementSibling?.getAttribute('aria-hidden') === 'true'
                                    && getComputedStyle(image.nextElementSibling).backgroundImage.includes('linear-gradient')
                                    && getComputedStyle(image.nextElementSibling).pointerEvents === 'none',
                                hours: card.textContent.includes('hours today') || card.textContent.includes('Hours not listed'),
                                directions: !!address && address.target === '_blank' && address.getAttribute('aria-label').startsWith('Get directions') && getComputedStyle(address).color === getComputedStyle(card).color,
                                callPresent: !!call,
                                callOk: !call || (call.getAttribute('aria-label').startsWith('Call ') && getComputedStyle(call).color === getComputedStyle(card).color),
                                phoneHonest: card.textContent.includes('Phone not listed'),
                                action: action.textContent.trim(),
                                fullWidth: Math.abs(action.getBoundingClientRect().width - (footer.clientWidth - parseFloat(getComputedStyle(footer).paddingLeft) - parseFloat(getComputedStyle(footer).paddingRight))) < 1,
                                noOverflow: card.scrollWidth <= card.clientWidth + 1,
                                nameBeforeBadge: title.right <= badge.left && Math.abs(title.top - badge.top) < 4,
                            };
                        }),
                    };
                })()`);
                assert.equal(state.overflow, false, `${path}: no page overflow at ${width}px`);
                for (const card of state.cards) {
                    assert.ok(Math.abs(card.ratio - 2.5) < 0.02, `${card.title}: 5:2 image area`);
                    if (card.imageSource.startsWith('/images/facilities/')) {
                        assert.equal(card.imageFit, 'cover', 'Facility photos fill the image area');
                        assert.equal(card.imageAlt, `${card.title} exterior`);
                        assert.ok(card.imageOverlay, `${card.title}: the photo has a decorative gradient overlay`);
                    } else {
                        assert.equal(card.imageSource, '/images/landing/blood-bank-placeholder.svg');
                        assert.equal(card.imageFit, 'contain', 'The illustration fallback fits the image area');
                        assert.equal(card.imageAlt, '', 'The illustration is not described as the facility exterior');
                    }
                    assert.ok(card.imageLoaded, `${card.title}: the image loads successfully`);
                    assert.ok(card.hours && card.directions && card.fullWidth && card.noOverflow, JSON.stringify(card));
                    if (card.callPresent) {
                        assert.ok(card.callOk, `${card.title}: the call link identifies and dials the listed number`);
                    } else {
                        assert.ok(card.phoneHonest, `${card.title}: a missing phone is stated honestly`);
                    }
                    assert.ok(card.nameBeforeBadge, `${card.title}: facility name on the left and badge on the right of the same row`);
                    assert.equal(card.action, 'View facility');
                }

                if (!dark && width !== 768) {
                    const clip = await evaluate(`(() => {
                        const card = document.querySelector('${selector}');
                        const rect = (${width} === 1440 ? card.parentElement : card).getBoundingClientRect();
                        return { x: rect.x + scrollX, y: rect.y + scrollY, width: rect.width, height: rect.height, scale: 1 };
                    })()`);
                    const capture = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true, clip });
                    const filename = join(tmpdir(), `facility-cards-${path === '/' ? 'home' : 'directory'}-${width}.png`);
                    writeFileSync(filename, Buffer.from(capture.result.data, 'base64'));
                    console.log(filename);
                }
            }
        }

        if (path === '/facilities') {
            // The no-match empty state and its reset are covered by facilities.browser.mjs.
            await evaluate(`[...document.querySelectorAll('button')].find(button => button.textContent === 'Blood Stations').click()`);
            await waitFor(`document.querySelectorAll('${selector}').length > 0 && [...document.querySelectorAll('${selector}')].every(card => card.textContent.includes('Does not collect donations') && !card.textContent.includes('Donation hours today'))`);
        }
    }
    // Controlled fixtures: known photo, missing photo, missing phone and a
    // station without a photo. The illustration fallback must stay honest.
    const { cards: fixtureHtml } = createRequire(import.meta.url)('./facility-cards.fixture.cjs');
    await send('Page.navigate', { url: baseUrl });
    await waitFor('!!document.querySelector("main")');
    await evaluate(`document.body.innerHTML = ${JSON.stringify(fixtureHtml)}`);
    await waitFor('document.querySelectorAll("[data-slot=\\"card\\"]").length === 4');
    await evaluate(`Promise.all([...document.querySelectorAll('[data-slot="card"] img')].map((image) => {
        image.loading = 'eager';
        return image.decode().catch(() => {});
    })).then(() => true)`);
    const fixture = await evaluate(`(() => [...document.querySelectorAll('[data-slot="card"]')].map(card => {
        const img = card.querySelector('img');
        return {
            title: card.querySelector('[data-slot="card-title"]').textContent,
            src: new URL(img.src).pathname,
            alt: img.alt,
            fit: getComputedStyle(img).objectFit,
            loaded: img.complete && img.naturalWidth > 0,
            phoneHonest: card.textContent.includes('Phone not listed'),
            hoursHonest: card.textContent.includes('Hours not listed'),
            stationHonest: card.textContent.includes('Does not collect donations') && !card.textContent.includes('Donation hours today'),
        };
    }))()`);
    const byTitle = Object.fromEntries(fixture.map((card) => [card.title, card]));
    assert.deepEqual(
        byTitle['PRC Ormoc City'],
        { title: 'PRC Ormoc City', src: '/images/facilities/prc-ormoc-city.png', alt: 'PRC Ormoc City exterior', fit: 'cover', loaded: true, phoneHonest: false, hoursHonest: false, stationHonest: false },
        'A supplied photo renders as the facility exterior',
    );
    assert.deepEqual(
        { src: byTitle['No Photo Bank'].src, alt: byTitle['No Photo Bank'].alt, fit: byTitle['No Photo Bank'].fit, loaded: byTitle['No Photo Bank'].loaded, phoneHonest: byTitle['No Photo Bank'].phoneHonest, hoursHonest: byTitle['No Photo Bank'].hoursHonest },
        { src: '/images/landing/blood-bank-placeholder.svg', alt: '', fit: 'contain', loaded: true, phoneHonest: true, hoursHonest: true },
        'A facility without a supplied photo keeps the honest illustration and missing-data states',
    );
    assert.equal(byTitle['Gatchalian Medical Center'].src, '/images/facilities/gatchalian-medical-center.png', 'A second supplied photo renders');
    assert.ok(byTitle['Gatchalian Medical Center'].phoneHonest && byTitle['Gatchalian Medical Center'].hoursHonest, 'A supplied photo coexists with honest missing phone and hours');
    assert.ok(byTitle['Station Without Photo'].stationHonest && byTitle['Station Without Photo'].src === '/images/landing/blood-bank-placeholder.svg', 'A station without a photo keeps the illustration and does not claim donations');
    console.log('facility cards: known/missing photo and missing phone fixtures verified');

    console.log('facility cards: homepage and directory, mobile/tablet/desktop, both themes, fixtures and filters passed');
} finally {
    socket.close();
    await fetch(`${debugUrl}/json/close/${target.id}`);
}
