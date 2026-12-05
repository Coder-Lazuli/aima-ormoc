import assert from 'node:assert/strict';
import { Buffer } from 'node:buffer';
import { writeFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import process from 'node:process';

const debugUrl = process.env.CDP_URL ?? 'http://127.0.0.1:9233';
const targets = await (await fetch(`${debugUrl}/json`)).json();
const baseUrl = process.env.PUBLIC_BASE_URL ?? new URL('/', targets.find((target) => target.type === 'page').url).href;
const created = await (await fetch(`${debugUrl}/json/new?about:blank`, { method: 'PUT' })).json();
const socket = new WebSocket(created.webSocketDebuggerUrl);
await new Promise((resolve) => socket.addEventListener('open', resolve, { once: true }));
let id = 0;
const pending = new Map();
const errors = [];
socket.addEventListener('message', ({ data }) => {
    const message = JSON.parse(data);
    if (message.id) {
        pending.get(message.id)?.(message);
        pending.delete(message.id);
    }
    if (message.method === 'Runtime.exceptionThrown') errors.push(message.params.exceptionDetails);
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
const settle = () => new Promise((resolve) => setTimeout(resolve, 400));

try {
    await send('Runtime.enable');
    await send('Page.enable');
    await send('Page.navigate', { url: baseUrl });
    for (let attempt = 0; attempt < 30; attempt++) {
        await settle();
        if (await evaluate(`!!document.querySelector('#blood-drives [data-slot="card"]')`)) break;
    }
    assert.equal(
        await evaluate(`document.querySelectorAll('#blood-drives [data-slot="card"]').length`),
        3,
        'Seed at least three active drives to exercise the preview',
    );
    await evaluate(`Promise.all([...document.querySelectorAll('#blood-drives [data-slot="card-header"] img')].map(image => {
        image.loading = 'eager';
        return image.decode();
    }))`);
    for (const dark of [false, true]) {
        await evaluate(`document.documentElement.classList.toggle('dark', ${dark})`);
        for (const width of [375, 768, 1024, 1440]) {
            await send('Emulation.setDeviceMetricsOverride', { width, height: 1000, deviceScaleFactor: 1, mobile: false });
            await evaluate(`document.querySelector('#blood-drives').scrollIntoView({ block: 'start' })`);
            await settle();
            const state = await evaluate(`(() => {
                const grid = document.querySelector('#blood-drives ul');
                const cards = [...grid.querySelectorAll('[data-slot="card"]')];
                const action = document.querySelector('#blood-drives a[href$="/blood-drives"]');
                action.focus();
                const typography = cards.map(card => {
                    const walker = document.createTreeWalker(card, NodeFilter.SHOW_TEXT);
                    const text = [];
                    while (walker.nextNode()) {
                        const node = walker.currentNode;
                        const parent = node.parentElement;
                        if (!node.textContent.trim() || parent.closest('.sr-only, svg, [data-slot="badge"]')) continue;
                        const style = getComputedStyle(parent);
                        text.push({ size: style.fontSize, weight: style.fontWeight });
                    }
                    const initials = card.querySelector('[data-slot="card-header"] span[aria-hidden="true"]');
                    return {
                        text,
                        neutralInitials: !initials || ['bg-muted/40', 'text-foreground', 'border-border/50'].every(token => initials.classList.contains(token)),
                    };
                });
                return {
                    typography,
                    overflow: document.documentElement.scrollWidth > innerWidth,
                    columns: getComputedStyle(grid).gridTemplateColumns.split(' ').length,
                    focused: document.activeElement === action,
                    directions: cards.every(card => card.querySelector('a[target="_blank"]')?.href.includes('google.com/maps')),
                    gradientHeaders: cards.every(card => getComputedStyle(card.querySelector('[data-slot="card-header"] div[aria-hidden="true"]')).backgroundImage.includes('linear-gradient')),
                    grayscalePhotos: cards.every(card => {
                        const image = card.querySelector('[data-slot="card-header"] img[src^="/images/facilities/"]');
                        if (!image) return true; // Unknown hosts keep the semantic gradient without an unrelated photo
                        return image.complete && image.naturalWidth > 0 && image.alt === '' && getComputedStyle(image).filter === 'grayscale(1)';
                    }),

                    fullWidthHeaders: cards.every(card => {
                        const cardBox = card.getBoundingClientRect();
                        const headerBox = card.querySelector('[data-slot="card-header"]').getBoundingClientRect();
                        return Math.abs(headerBox.left - cardBox.left) < 1
                            && Math.abs(headerBox.right - cardBox.right) < 1
                            && Math.abs(headerBox.top - cardBox.top) < 1;
                    }),
                    detailLinks: cards.every(card => card.querySelector('a[aria-label^="View details for"]')?.getAttribute('href').includes('/blood-drives/')),
                    heights: cards.map(card => card.getBoundingClientRect().height),
                    metadata: cards.every(card => {
                        const labels = [...card.querySelectorAll('dt')].map(label => label.textContent);
                        return labels.includes('Date') && labels.includes('Time') && labels.includes('Address')
                            && !card.textContent.includes('Hosted by')
                            && /[0-9]+([.][0-9]+)? hours?/.test(card.textContent)
                            && /to go|Starting soon|Happening now|Ended/.test(card.querySelector('[data-slot="card-header"] p').textContent);
                    }),
                    locationLinks: cards.every(card => {
                        const link = card.querySelector('[data-slot="card-content"] dd a[target="_blank"]');
                        return link?.href.includes('google.com/maps') && !card.querySelector('[data-slot="card-footer"] a[target="_blank"]');
                    }),
                    contained: cards.every(card => {
                        const cardBox = card.getBoundingClientRect();
                        return [...card.querySelectorAll('[data-slot="card-header"] [data-slot="card-title"], [data-slot="card-header"] [data-slot="badge"]')].every(
                            element => element.getBoundingClientRect().right <= cardBox.right + 1,
                        );
                    }),
                    singleLineTitles: cards.every(card => {
                        const title = card.querySelector('[data-slot="card-title"]');
                        const style = getComputedStyle(title);
                        return style.whiteSpace === 'nowrap' && style.textOverflow === 'ellipsis' && title.title === title.textContent.trim();
                    }),
                    fullWidthDetails: cards.every(card => {
                        const action = card.querySelector('[data-slot="card-footer"] a[aria-label^="View details for"]');
                        const footer = card.querySelector('[data-slot="card-footer"]');
                        const style = getComputedStyle(footer);
                        return action?.textContent.trim() === 'View details'
                            && Math.abs(action.getBoundingClientRect().width - footer.clientWidth + parseFloat(style.paddingLeft) + parseFloat(style.paddingRight)) < 1;
                    }),
                    themedBackground: cards.every(card => {
                        const color = getComputedStyle(card).backgroundColor;
                        return color !== 'rgba(0, 0, 0, 0)';
                    }),
                };
            })()`);
            assert.equal(state.overflow, false, `No overflow at ${width}px, dark=${dark}`);
            for (const { text, neutralInitials } of state.typography) {
                assert.deepEqual([...new Set(text.map(item => item.size))].sort(), ['14px', '16px'], 'Drive card copy uses two text sizes, preserving badge defaults');
                assert.ok(text.every(item => ['400', '500', '600'].includes(item.weight)), 'Drive card copy preserves normal, registry medium and semibold weights');
                assert.ok(neutralInitials, 'Initials tiles use neutral theme colors');
            }
            assert.equal(state.columns >= (width < 768 ? 1 : 2), true, `Grid uses the available width at ${width}px`);
            assert.ok(state.focused && state.directions, 'The directory action is focusable and all map links work');
            assert.ok(state.gradientHeaders && state.detailLinks, 'Each card has a gradient header and accessible detail link');
            assert.ok(state.fullWidthHeaders, 'Header gradients reach the top and both card edges');
            assert.ok(state.grayscalePhotos, 'Hosted photos render grayscale beneath the gradient; unknown hosts keep the gradient');
            assert.ok(state.metadata, 'Listings show the countdown and duration without Hosted by');
            assert.ok(state.locationLinks, 'The address opens directions and the footer has no location button');
            assert.ok(state.contained, 'Titles and badges stay inside the card');
            assert.ok(state.singleLineTitles && state.themedBackground, 'Titles stay on one line and cards use the theme surface');
            assert.ok(state.fullWidthDetails, 'The footer is a single full-width details action');
            if (width >= 1024) assert.ok(Math.max(...state.heights) - Math.min(...state.heights) < 1, 'Cards align in height');
            if ([375, 1440].includes(width)) {
                const screenshot = await send('Page.captureScreenshot', { format: 'png' });
                writeFileSync(
                    join(tmpdir(), `aima-blood-drives-${width}-${dark ? 'dark' : 'light'}.png`),
                    Buffer.from(screenshot.result.data, 'base64'),
                );
            }
        }
    }
    await evaluate(`document.querySelector('#blood-drives a[href$="/blood-drives"]').click()`);
    for (let attempt = 0; attempt < 30; attempt++) {
        await settle();
        if (await evaluate(`location.pathname === '/blood-drives' && !!document.querySelector('h1')`)) break;
    }
    assert.equal(await evaluate(`location.pathname`), '/blood-drives', 'View all opens the public directory');
    assert.ok(await evaluate(`document.querySelectorAll('main [data-slot="card"]').length >= 3`), 'The directory shows active drives');
    // The /blood-drives discovery toolbar (fit, accessible names, keyboard
    // selection, focus return) is covered by directory-selects.browser.mjs.
    await evaluate(`(() => {
        const input = document.querySelector('input[name="search"]');
        Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(input, 'NO_MATCH_DISCOVERY_SENTINEL');
        input.dispatchEvent(new Event('input', { bubbles: true }));
    })()`);
    await settle();
    await evaluate(`document.querySelector('form[role="search"]').requestSubmit()`);
    for (let attempt = 0; attempt < 30; attempt++) {
        await settle();
        if (await evaluate(`document.querySelector('main').textContent.includes('No matching blood drives')`)) break;
    }
    assert.ok(
        await evaluate(
            `location.search.includes('NO_MATCH_DISCOVERY_SENTINEL') && document.querySelector('main').textContent.includes('No matching blood drives')`,
        ),
        'Search updates the URL and provides an empty state',
    );
    assert.ok(await evaluate(`!!document.querySelector('main a[href$="/facilities"]')`), 'Empty searches offer a donation-location fallback');
    await evaluate(`[...document.querySelectorAll('main button')].find(button => button.textContent.trim() === 'Clear filters').click()`);
    for (let attempt = 0; attempt < 30; attempt++) {
        await settle();
        if (
            await evaluate(
                `!!document.querySelector('main a[aria-label^="View details for"]') && !document.querySelector('input[name="search"]').value`,
            )
        )
            break;
    }
    await evaluate(
        `[...document.querySelectorAll('[aria-label="Filter by date"] button')].find(button => button.textContent === 'Next 7 days').click()`,
    );
    for (let attempt = 0; attempt < 30; attempt++) {
        await settle();
        if (await evaluate(`new URLSearchParams(location.search).get('date') === 'next7' && !document.querySelector('fieldset').disabled`)) break;
    }
    assert.ok(
        await evaluate(
            `!![...document.querySelectorAll('[aria-label="Filter by date"] button')].find(button => button.textContent === 'Next 7 days' && button.getAttribute('aria-checked') === 'true')`,
        ),
        'The selected date filter is announced',
    );
    await send('Page.reload');
    for (let attempt = 0; attempt < 30; attempt++) {
        await settle();
        if (await evaluate(`!!document.querySelector('form[role="search"]')`)) break;
    }
    assert.ok(
        await evaluate(
            `!![...document.querySelectorAll('[aria-label="Filter by date"] button')].find(button => button.textContent === 'Next 7 days' && button.getAttribute('aria-checked') === 'true')`,
        ),
        'Date filters survive a reload',
    );
    await evaluate(`(() => {
        const input = document.querySelector('input[name="search"]');
        Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(input, 'UNSUBMITTED_SEARCH');
        input.dispatchEvent(new Event('input', { bubbles: true }));
    })()`);
    await settle();
    await evaluate(`[...document.querySelectorAll('main button')].find(button => button.textContent.trim() === 'Clear filters').click()`);
    for (let attempt = 0; attempt < 30; attempt++) {
        await settle();
        if (
            await evaluate(
                `new URLSearchParams(location.search).get('date') === 'all' && !!document.querySelector('main a[aria-label^="View details for"]')`,
            )
        )
            break;
    }
    assert.equal(await evaluate(`document.querySelector('input[name="search"]').value`), '', 'Clear filters also discards an unsubmitted search');
    if (await evaluate(`!!document.querySelector('[aria-label="Blood drive pages"] a')`)) {
        await evaluate(
            `[...document.querySelectorAll('[aria-label="Blood drive pages"] a')].find(link => link.textContent.trim() === 'Next').click()`,
        );
        for (let attempt = 0; attempt < 30; attempt++) {
            await settle();
            if (
                await evaluate(
                    `new URLSearchParams(location.search).get('page') === '2' && document.querySelector('[aria-label="Blood drive pages"] [aria-current="page"]')?.textContent.trim() === '2'`,
                )
            )
                break;
        }
        assert.ok(
            await evaluate(`document.querySelector('[aria-label="Blood drive pages"] [aria-current="page"]').textContent.trim() === '2'`),
            'Pagination loads the next page',
        );
    }
    const listingQuery = await evaluate(`new URLSearchParams(location.search).toString()`);
    const detailUrl = await evaluate(`document.querySelector('main a[aria-label^="View details for"]').pathname`);
    await evaluate(`document.querySelector('main a[aria-label^="View details for"]').click()`);
    for (let attempt = 0; attempt < 30; attempt++) {
        await settle();
        if (await evaluate(`location.pathname === ${JSON.stringify(detailUrl)} && !!document.querySelector('main dl')`)) break;
    }
    assert.equal(await evaluate(`location.pathname`), detailUrl, 'The chevron opens a shareable event detail page');
    for (const dark of [false, true]) {
        await evaluate(`document.documentElement.classList.toggle('dark', ${dark})`);
        for (const width of [375, 768, 1024, 1440]) {
            await send('Emulation.setDeviceMetricsOverride', { width, height: 1000, deviceScaleFactor: 1, mobile: false });
            await settle();
            const detail = await evaluate(`(() => {
                const maps = [...document.querySelectorAll('main a[target="_blank"][href*="google.com/maps"]')];
                const share = document.querySelector('main [data-slot="dialog-trigger"]');
                return {
                    overflow: document.documentElement.scrollWidth > innerWidth,
                    title: !!document.querySelector('h1')?.textContent.trim(),
                    locationBeforeShare: maps.length === 2 && share?.previousElementSibling === maps[0],
                    linkedAddress: maps[1]?.closest('dd') && getComputedStyle(maps[1]).textDecorationLine.includes('underline'),
                    embeddedMap: !!document.querySelector('main iframe, main .leaflet-container'),
                    preparation: !!document.querySelector('main a[href$="/donation-guide"]'),
                };
            })()`);
            assert.ok(
                !detail.overflow && detail.title && detail.locationBeforeShare && detail.linkedAddress && detail.preparation && !detail.embeddedMap,
                `Details fit at ${width}px, dark=${dark}`,
            );
        }
    }
    assert.ok(
        await evaluate(`[...document.querySelectorAll('main a')].every(link => link.textContent.trim() !== 'All blood drives')`),
        'The detail header omits the back button',
    );
    const driveModal = '[data-slot="dialog-content"]';
    await evaluate(`document.querySelector('main [data-slot="dialog-trigger"]').click()`);
    for (const [width, height] of [[375, 500], [1440, 900]]) {
        await send('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: false });
        await settle();
        const share = await evaluate(`(() => {
            const dialog = document.querySelector(${JSON.stringify(driveModal)});
            const [link, reference] = dialog.querySelectorAll('input');
            const bounds = dialog.getBoundingClientRect();
            return {
                title: dialog.querySelector('[data-slot="dialog-title"]').textContent,
                labels: [link.labels[0].textContent, reference.labels[0].textContent],
                readOnly: link.readOnly && reference.readOnly,
                reference: reference.value,
                publicUrl: link.value,
                facebookUrl: dialog.querySelector('a').href,
                fits: bounds.left >= 0 && bounds.right <= innerWidth && bounds.top >= 0 && bounds.bottom <= innerHeight,
            };
        })()`);
        assert.equal(share.title, 'Share this drive');
        assert.deepEqual(share.labels, ['Public drive link', 'Drive reference']);
        assert.ok(share.readOnly && share.fits, `The share dialog and its read-only fields fit at ${width}px`);
        assert.equal(new URL(share.publicUrl).pathname, detailUrl);
        assert.equal(share.reference, detailUrl.split('/').at(-1));
        assert.equal(new URL(share.facebookUrl).searchParams.get('u'), share.publicUrl);
    }
    await evaluate(`document.querySelector('[data-slot="dialog-footer"] button').click()`);
    await settle();
    assert.equal(await evaluate(`document.querySelector(${JSON.stringify(driveModal)}) === null`), true);
    await evaluate('history.back()');
    for (let attempt = 0; attempt < 30; attempt++) {
        await settle();
        if (await evaluate(`location.pathname === '/blood-drives' && !!document.querySelector('form[role="search"]')`)) break;
    }
    assert.equal(
        await evaluate(`new URLSearchParams(location.search).toString()`),
        listingQuery,
        'Browser Back restores the directory query and page',
    );
    const { preview } = createRequire(import.meta.url)('./blood-drives.test.cjs');
    await evaluate(`document.body.innerHTML = ${JSON.stringify(preview)}`);
    await settle();
    for (const width of [375, 768, 1024, 1440]) {
        await send('Emulation.setDeviceMetricsOverride', { width, height: 1000, deviceScaleFactor: 1, mobile: false });
        await evaluate(`document.documentElement.classList.remove('dark'); document.querySelector('#blood-drives').scrollIntoView()`);
        await settle();
        const fixture = await evaluate(`(() => {
            const section = document.querySelector('#blood-drives');
            return {
                overflow: document.documentElement.scrollWidth > innerWidth,
                overnight: section.textContent.includes('Oct 19, 2026') && section.textContent.includes('11:00 PM'),
                wrapped: [...section.querySelectorAll('dd')].every(element => element.scrollWidth <= element.clientWidth),
                longTitleTruncated: (() => {
                    const title = section.querySelector('[data-slot="card-title"]');
                    const style = getComputedStyle(title);
                    return style.whiteSpace === 'nowrap' && title.scrollWidth > title.clientWidth && title.title === title.textContent.trim();
                })(),
            };
        })()`);
        assert.ok(
            !fixture.overflow && fixture.overnight && fixture.wrapped && fixture.longTitleTruncated,
            `Long titles truncate to one line and overnight schedules fit at ${width}px: ${JSON.stringify(fixture)}`,
        );
        if ([375, 1440].includes(width)) {
            const screenshot = await send('Page.captureScreenshot', { format: 'png' });
            writeFileSync(join(tmpdir(), `aima-blood-drives-fixture-${width}.png`), Buffer.from(screenshot.result.data, 'base64'));
        }
    }
    assert.equal(errors.length, 0, JSON.stringify(errors));
    console.log('blood drives browser: responsive grid, light/dark, focus, maps and directory navigation passed');
} finally {
    socket.close();
    await fetch(`${debugUrl}/json/close/${created.id}`);
}
