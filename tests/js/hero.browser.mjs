import assert from 'node:assert/strict';
import { writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const debugUrl = process.env.CDP_URL ?? 'http://127.0.0.1:9233';
const target = (await (await fetch(`${debugUrl}/json`)).json()).find((item) => item.type === 'page');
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
    const baseUrl = process.env.PUBLIC_BASE_URL ?? new URL('/', target.url).href;
    await send('Page.navigate', { url: baseUrl });
    await evaluate(`new Promise(resolve => {
        const timer = setInterval(() => {
            if (document.querySelector('section[aria-label="Aima Ormoc hero"] h1')) {
                clearInterval(timer);
                document.fonts.ready.then(resolve);
            }
        }, 100);
    })`);
    const results = [];
    for (const [width, height] of [
        [1440, 900],
        [1024, 768],
        [768, 1024],
        [640, 800],
        [390, 844],
        [320, 568],
        [844, 390],
    ]) {
        await send('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: false });
        await evaluate('window.scrollTo(0, 0); new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)))');
        const state = await evaluate(`(() => {
            const hero = document.querySelector('section[aria-label="Aima Ormoc hero"]');
            const heading = hero.querySelector('h1');
            const link = hero.querySelector('a');
            const box = hero.getBoundingClientRect();
            const button = link.getBoundingClientRect();
            const needs = document.querySelector('section[aria-labelledby="blood-needs-title"]');
            const story = document.querySelector('section[aria-labelledby="community-story-title"]');
            return {
                story: story ? {
                    imageAlt: story.querySelector('img')?.getAttribute('alt'),
                } : null,
                prototypeControls: !!document.querySelector('nav[aria-label="Story prototype controls"]'),
                bloodNeeds: needs ? [...needs.querySelectorAll('dd .sr-only')].map(element => element.textContent) : [],
                bloodNeedsContext: needs?.textContent.replace(/\\s+/g, ' '),
                heading: heading.textContent,
                fontSize: parseFloat(getComputedStyle(heading).fontSize),
                destination: new URL(link.href).pathname,
                buttonHeight: button.height,
                clipped: [...hero.querySelectorAll('*')].some(element => {
                    if (element.closest('[aria-hidden="true"]')) return false;
                    const rect = element.getBoundingClientRect();
                    return rect.left < box.left - 1 || rect.right > box.right + 1;
                }),
                buttonVisible: button.bottom <= innerHeight,
            };
        })()`);
        if (process.env.HERO_SCREENSHOTS && [1440, 390].includes(width)) {
            const shot = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: false });
            writeFileSync(join(tmpdir(), `aima-hero-${width}.png`), Buffer.from(shot.result.data, 'base64'));
            await evaluate(`document.getElementById('blood-needs-title').closest('section').scrollIntoView()`);
            const needsShot = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: false });
            writeFileSync(join(tmpdir(), `aima-blood-needs-${width}.png`), Buffer.from(needsShot.result.data, 'base64'));
            await evaluate(`document.getElementById('community-story-title').closest('section').scrollIntoView()`);
            await evaluate(`document.querySelector('section[aria-labelledby="community-story-title"] img').decode()`);
            const storyShot = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: false });
            writeFileSync(join(tmpdir(), `aima-community-story-${width}.png`), Buffer.from(storyShot.result.data, 'base64'));
        }
        results.push({ width, height, ...state });
    }
    console.log(JSON.stringify(results, null, 2));
    for (const state of results) {
        assert.deepEqual(state.bloodNeeds, ['≈239,600', '2,396', '200'], 'The homepage marks the population as an estimate');
        assert.match(state.bloodNeedsContext, /Based on local blood bank reports/);
        assert.match(state.bloodNeedsContext, /blood supply remains low/);
        assert.match(state.bloodNeedsContext, /Blood units needed per month/);
        assert.ok(state.story, 'The community story appears on the regular public homepage');
        assert.ok(state.story.imageAlt, 'The illustrative image has descriptive alternative text');
        assert.equal(state.prototypeControls, false);
        assert.ok(
            await evaluate('document.documentElement.scrollWidth <= document.documentElement.clientWidth'),
            `The page does not scroll horizontally at ${state.width}px`,
        );
        assert.ok(state.heading?.trim(), 'The hero carries a level-one heading');
        assert.equal(state.destination, '/blood-drives', 'The primary action reaches the drive directory');
        assert.ok(state.buttonHeight >= 36, 'The donation action keeps a comfortable target height');
        assert.equal(state.clipped, false, `Hero content must fit at ${state.width}px`);
        if (state.width <= 390) assert.ok(state.fontSize <= 48, 'Phone headings must scale down');
        if (state.height >= 568) assert.ok(state.buttonVisible, 'The donation action fits in the initial viewport');
    }
    await send('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Tab', code: 'Tab', windowsVirtualKeyCode: 9 });
    const focus = await evaluate(`(() => {
        const link = document.querySelector('section[aria-label="Aima Ormoc hero"] a');
        link.focus();
        const style = getComputedStyle(link);
        return { focused: document.activeElement === link, visible: link.matches(':focus-visible'), outline: parseFloat(style.outlineWidth), ring: style.boxShadow };
    })()`);
    assert.ok(focus.focused && focus.visible && (focus.outline > 0 || focus.ring !== 'none'), 'The donation action has visible keyboard focus');
    for (const path of ['?prototype=story&variant=B', 'about-us?prototype=story&variant=B']) {
        await send('Page.navigate', { url: new URL(path, baseUrl).href });
        await new Promise((resolve) => setTimeout(resolve, 1200));
        assert.equal(await evaluate(`!!document.querySelector('nav[aria-label="Story prototype controls"]')`), false);
        assert.ok(await evaluate(`!!document.querySelector('main h1')`), 'Former preview URLs still render a public page');
    }
    console.log('Public story, donor links, responsive layout, hero styling and prototype removal: ok');
} finally {
    await send('Emulation.clearDeviceMetricsOverride');
    socket.close();
}
