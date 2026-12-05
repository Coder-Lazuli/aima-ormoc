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
const waitFor = async (expression) => {
    for (let attempt = 0; attempt < 150; attempt++) {
        if (await evaluate(expression)) return;
        await new Promise((resolve) => setTimeout(resolve, 100));
    }
    assert.fail(
        `Timed out: ${expression}; page: ${await evaluate('JSON.stringify({ url: location.href, text: document.body?.innerText.slice(0, 500) })')}`,
    );
};
const press = async (key, windowsVirtualKeyCode) => {
    const event = { key: key === 'Space' ? ' ' : key, code: key, windowsVirtualKeyCode, text: key === 'Enter' ? '\r' : undefined };
    await send('Input.dispatchKeyEvent', { type: 'keyDown', ...event });
    await send('Input.dispatchKeyEvent', { type: 'keyUp', ...event });
};

try {
    await send('Page.enable');
    await send('Emulation.setFocusEmulationEnabled', { enabled: true });
    for (const [path, controls] of [
        ['/requests?type=AB%2B&sort=newest', ['request-blood-type', 'request-facility', 'request-sort']],
        ['/blood-drives?sort=latest', ['drive-sort']],
    ]) {
        await send('Page.navigate', { url: `${baseUrl}${path}` });
        await waitFor(`!!document.getElementById('${path.startsWith('/requests') ? 'request-filters' : controls[0]}')`);
        for (const dark of [false, true]) {
            await evaluate(`document.documentElement.classList.toggle('dark', ${dark})`);
            for (const width of [375, 768, 1024, 1440]) {
                await send('Emulation.setDeviceMetricsOverride', { width, height: 1000, deviceScaleFactor: 1, mobile: false });
                assert.equal(await evaluate('document.documentElement.scrollWidth > innerWidth'), false, `${path} fits ${width}px`);
                if (path.startsWith('/blood-drives')) {
                    const layout = await evaluate(`(() => {
                        const input = document.getElementById('drive-search');
                        const form = input.closest('form').getBoundingClientRect();
                        const group = input.closest('[data-slot="input-group"]').getBoundingClientRect();
                        const search = input.closest('form').querySelector('button[type="submit"]').getBoundingClientRect();
                        const sort = document.getElementById('drive-sort').getBoundingClientRect();
                        const dates = document.querySelector('[aria-label="Filter by date"]');
                        const dateBox = dates.getBoundingClientRect();
                        return {
                            searchAtEnd: Math.abs(search.right - form.right) < 2,
                            separateSearch: search.left > group.right && Math.abs(search.top - group.top) < 2,
                            noVisibleLabels: !document.querySelector('label[for="drive-search"], label[for="drive-sort"]'),
                            datesBelowSearch: dateBox.top >= search.bottom,
                            datesVisible: dates.querySelectorAll('button').length === 4 && !dates.closest('[data-slot="popover-content"]'),
                            sortAtEnd: Math.abs(sort.right - form.right) < 2,
                            sameRow: Math.abs(dateBox.bottom - sort.bottom) < 2,
                        };
                    })()`);
                    assert.ok(layout.searchAtEnd && layout.separateSearch && layout.noVisibleLabels, 'Drive search matches the compact right-aligned request search');
                    assert.ok(layout.datesBelowSearch && layout.datesVisible && layout.sortAtEnd, 'Date shortcuts stay visible below search, with sorting at the right');
                    if (width >= 768) assert.ok(layout.sameRow, 'Date shortcuts and sorting share a toolbar row');
                }
                if (path.startsWith('/requests')) {
                    const toolbar = await evaluate(`(() => {
                        const input = document.getElementById('request-search');
                        const search = input.closest('form').querySelector('button[type="submit"]').getBoundingClientRect();
                        const form = input.closest('form').getBoundingClientRect();
                        const filters = document.getElementById('request-filters');
                        const sort = document.getElementById('request-sort');
                        const filterBox = filters.getBoundingClientRect();
                        const sortBox = sort.getBoundingClientRect();
                        return {
                            searchAtEnd: Math.abs(search.right - form.right) < 2,
                            searchName: input.getAttribute('aria-label'),
                            visibleSearchLabel: !!document.querySelector('label[for="request-search"]'),
                            grouped: filters.parentElement.contains(sort),
                            separateControls: filterBox.right <= sortBox.left || sortBox.right <= filterBox.left,
                            iconOnlyFilter: filters.textContent.trim() === '' && !!filters.querySelector('svg'),
                            filterName: filters.getAttribute('aria-label'),
                            hiddenSortLabel: !document.querySelector('label[for="request-sort"]') && sort.getAttribute('aria-label') === 'Sort requests',
                            sameRow: Math.abs((filterBox.top + filterBox.bottom) / 2 - (sortBox.top + sortBox.bottom) / 2) < 2,
                            actionsAtEnd: Math.abs(Math.max(sortBox.right, filterBox.right) - form.right) < 2,
                        };
                    })()`);
                    assert.ok(toolbar.searchAtEnd && toolbar.actionsAtEnd, 'Search and toolbar actions align to the right edge');
                    assert.equal(toolbar.searchName, 'Search requests', 'Search keeps an accessible name');
                    assert.equal(toolbar.visibleSearchLabel, false, 'Search has no visible label');
                    assert.ok(toolbar.grouped && toolbar.separateControls && toolbar.sameRow, 'Filters sit beside sorting');
                    assert.ok(toolbar.iconOnlyFilter && toolbar.filterName === 'Filters (1 active)', 'Filters use a named icon button');
                    assert.ok(toolbar.hiddenSortLabel, 'Sorting has no visible label');
                    assert.equal(await evaluate(`!!document.getElementById('request-blood-type')`), false, 'Filters start collapsed');
                    await evaluate(
                        `document.getElementById('request-filters').scrollIntoView({ block: 'center' }); document.getElementById('request-filters').focus()`,
                    );
                    await press('Enter', 13);
                    await waitFor(`!!document.querySelector('[data-slot="popover-content"]')`);
                    await waitFor(
                        `document.querySelector('[data-slot="popover-content"]').getAnimations().every(animation => animation.playState === 'finished')`,
                    );
                    assert.equal(
                        await evaluate(`(() => {
                            const dialog = document.querySelector('[role="dialog"]');
                            const ref = dialog?.getAttribute('aria-labelledby');
                            return (ref && document.getElementById(ref)?.textContent?.trim()) || dialog?.getAttribute('aria-label') || '';
                        })()`),
                        'Filters',
                        'The filters dialog exposes its title as the accessible name',
                    );
                    for (const control of ['request-blood-type', 'request-facility', 'request-emergency']) {
                        assert.ok(
                            await evaluate(`!!document.getElementById('${control}').closest('[data-slot="popover-content"]')`),
                            `${control} belongs to the popup`,
                        );
                    }
                    const searchLayout = await evaluate(`(() => {
                        const input = document.getElementById('request-search');
                        const group = input.closest('[data-slot="input-group"]');
                        const button = input.closest('form').querySelector('button[type="submit"]');
                        const inputBox = group.getBoundingClientRect();
                        const buttonBox = button.getBoundingClientRect();
                        return {
                            gap: buttonBox.left - inputBox.right,
                            aligned: Math.abs(buttonBox.top - inputBox.top) < 3,
                            separate: !group.contains(button),
                            popupLeft: document.querySelector('[data-slot="popover-content"]').getBoundingClientRect().left,
                            popupRight: document.querySelector('[data-slot="popover-content"]').getBoundingClientRect().right,
                        };
                    })()`);
                    assert.ok(
                        searchLayout.gap > 0 && searchLayout.gap <= 12 && searchLayout.aligned && searchLayout.separate,
                        'Search sits outside and beside its input',
                    );
                    assert.ok(searchLayout.popupLeft >= 0 && searchLayout.popupRight <= width, 'Filter popup fits the viewport');
                    await press('Escape', 27);
                    await waitFor(`!document.querySelector('[data-slot="popover-content"]') && document.activeElement.id === 'request-filters'`);
                    await press('Enter', 13);
                    await waitFor(`!!document.getElementById('request-blood-type')`);
                    await waitFor(
                        `document.querySelector('[data-slot="popover-content"]').getAnimations().every(animation => animation.playState === 'finished')`,
                    );
                }
                if ([375, 1440].includes(width)) {
                    await evaluate(`document.querySelector('form[role="search"]').scrollIntoView({ block: 'center' })`);
                    const screenshot = await send('Page.captureScreenshot', { format: 'png' });
                    writeFileSync(
                        join(tmpdir(), `aima-luma-${controls[0]}-${width}-${dark ? 'dark' : 'light'}.png`),
                        Buffer.from(screenshot.result.data, 'base64'),
                    );
                }
                for (const control of controls) {
                    if (control === 'request-sort') {
                        await press('Escape', 27);
                        await waitFor(`!document.querySelector('[data-slot="popover-content"]')`);
                    }
                    await waitFor(`(() => {
                        const trigger = document.getElementById('${control}');
                        const name = trigger.id === 'request-sort' ? 'Sort requests' : trigger.id === 'drive-sort' ? 'Sort blood drives' : null;
                        return (name ? trigger.getAttribute('aria-label') === name : trigger.labels.length === 1) && !trigger.closest('label');
                    })()`);
                    await evaluate(
                        `if (!document.getElementById('${control}').closest('[data-slot="popover-content"]')) document.getElementById('${control}').scrollIntoView({ block: 'center' }); document.getElementById('${control}').focus()`,
                    );
                    await press('ArrowDown', 40);
                    await waitFor(`!!document.querySelector('[role="listbox"]')`);
                    assert.equal(
                        await evaluate(`[...document.querySelectorAll('[role="option"]')].every((option) => option.textContent.trim().length > 0)`),
                        true,
                        'Every option exposes an accessible name',
                    );
                    await waitFor(`(() => {
                        const trigger = document.getElementById('${control}').getBoundingClientRect();
                        const menu = document.querySelector('[role="listbox"]').getBoundingClientRect();
                        return menu.top >= trigger.bottom || menu.bottom <= trigger.top;
                    })()`);
                    const position = await evaluate(`(() => {
                        const trigger = document.getElementById('${control}').getBoundingClientRect();
                        const menu = document.querySelector('[role="listbox"]').getBoundingClientRect();
                        return { triggerTop: trigger.top, triggerBottom: trigger.bottom, menuTop: menu.top, menuBottom: menu.bottom, left: menu.left, right: menu.right };
                    })()`);
                    assert.ok(
                        position.menuTop >= position.triggerBottom || position.menuBottom <= position.triggerTop,
                        `${control} opens beside its trigger without overlap at ${width}px, dark=${dark}: ${JSON.stringify(position)}`,
                    );
                    assert.ok(position.left >= 0 && position.right <= width, `${control} menu fits the viewport`);
                    await press('Escape', 27);
                    await waitFor(`!document.querySelector('[role="listbox"]')`);
                    await waitFor(`document.activeElement.id === '${control}'`);
                }
            }
        }
        const sortControl = controls.at(-1);
        await evaluate(`document.getElementById('${sortControl}').focus()`);
        await press('ArrowDown', 40);
        await waitFor(`!!document.querySelector('[role="listbox"]')`);
        await waitFor(`document.activeElement.getAttribute('role') === 'option'`);
        await press('Home', 36);
        await waitFor(`document.activeElement === document.querySelector('[role="listbox"] [role="option"]')`);
        await press('Enter', 13);
        const expectedSort = sortControl === 'drive-sort' ? 'soonest' : 'oldest';
        await waitFor(
            `new URL(location.href).searchParams.get('sort') === '${expectedSort}' && document.getElementById('${sortControl}')?.disabled === false`,
        );
        if (sortControl === 'request-sort') {
            assert.equal(await evaluate(`new URL(location.href).searchParams.get('type')`), 'AB+', 'Sorting preserves the blood type filter');
            await evaluate(`document.getElementById('request-filters').click()`);
            await waitFor(`!!document.getElementById('request-emergency')`);
            await evaluate(`document.getElementById('request-emergency').focus()`);
            await press('Space', 32);
            await waitFor(
                `new URL(location.href).searchParams.get('emergency') === '1' && document.getElementById('request-emergency')?.disabled === false`,
            );
            assert.equal(await evaluate(`document.getElementById('request-emergency').getAttribute('aria-checked')`), 'true');
            assert.equal(await evaluate(`document.getElementById('request-filters').getAttribute('aria-label')`), 'Filters (2 active)');
            assert.equal(await evaluate(`new URL(location.href).searchParams.get('sort')`), 'oldest');
            await evaluate(`document.getElementById('request-emergency').focus()`);
            await press('Space', 32);
            await waitFor(
                `new URL(location.href).searchParams.get('emergency') === '0' && document.getElementById('request-emergency')?.disabled === false`,
            );
            await press('Escape', 27);
            await waitFor(`!document.querySelector('[data-slot="popover-content"]')`);
            await evaluate(`document.getElementById('request-search').focus()`);
            await send('Input.insertText', { text: 'PRC' });
            await evaluate(`document.querySelector('form[role="search"] button[type="submit"]').click()`);
            await waitFor(
                `new URL(location.href).searchParams.get('search') === 'PRC' && !document.querySelector('form[role="search"] button[type="submit"]').disabled`,
            );
            assert.equal(await evaluate(`new URL(location.href).searchParams.get('type')`), 'AB+', 'Search preserves the selected blood type');
            assert.equal(await evaluate(`new URL(location.href).searchParams.get('sort')`), 'oldest', 'Search preserves sorting');
            await evaluate(`document.getElementById('request-search').focus(); document.getElementById('request-search').select()`);
            await send('Input.insertText', { text: 'OSPA' });
            await press('Enter', 13);
            await waitFor(
                `new URL(location.href).searchParams.get('search') === 'OSPA' && !document.querySelector('form[role="search"] button[type="submit"]').disabled`,
            );
            await evaluate(`document.getElementById('request-filters').click()`);
            await waitFor(`!!document.getElementById('request-blood-type')`);
            await evaluate(`document.getElementById('request-blood-type').focus()`);
            await press('ArrowDown', 40);
            await waitFor(`!!document.querySelector('[role="listbox"]')`);
            await press('Home', 36);
            await waitFor(`document.activeElement === document.querySelector('[role="listbox"] [role="option"]')`);
            await press('ArrowDown', 40);
            await waitFor(`document.activeElement.textContent === 'O+'`);
            await press('Enter', 13);
            await waitFor(
                `new URL(location.href).searchParams.get('type') === 'O+' && document.getElementById('request-blood-type')?.disabled === false`,
            );
            await evaluate(`document.getElementById('request-facility').focus()`);
            await press('ArrowDown', 40);
            await waitFor(`!!document.querySelector('[role="listbox"]')`);
            await evaluate(`document.querySelectorAll('[role="listbox"] [role="option"]')[1].click()`);
            await waitFor(
                `new URL(location.href).searchParams.get('facility') !== 'all' && document.getElementById('request-facility')?.disabled === false`,
            );
            assert.equal(await evaluate(`new URL(location.href).searchParams.get('type')`), 'O+', 'Facility filtering preserves blood type');
            assert.equal(await evaluate(`document.getElementById('request-filters').getAttribute('aria-label')`), 'Filters (2 active)');
            await evaluate(`document.getElementById('request-emergency').click()`);
            await waitFor(`new URL(location.href).searchParams.get('emergency') === '1' && !document.getElementById('request-emergency').disabled`);
            assert.equal(await evaluate(`document.getElementById('request-filters').getAttribute('aria-label')`), 'Filters (3 active)');
            await evaluate(
                `Array.from(document.querySelectorAll('[data-slot="popover-content"] button')).find(button => button.textContent.includes('Clear filters')).click()`,
            );
            await waitFor(`new URL(location.href).searchParams.get('type') === 'all' && !document.getElementById('request-filters').disabled`);
            assert.equal(await evaluate(`new URL(location.href).searchParams.get('facility')`), 'all');
            assert.equal(await evaluate(`new URL(location.href).searchParams.get('emergency')`), '0');
            assert.equal(await evaluate(`new URL(location.href).searchParams.get('search')`), '');
            assert.equal(await evaluate(`new URL(location.href).searchParams.get('sort')`), 'oldest');
            assert.equal(await evaluate(`document.getElementById('request-filters').getAttribute('aria-label')`), 'Filters');
            await press('Escape', 27);
        } else {
            await evaluate(`document.querySelectorAll('[data-slot="toggle-group-item"]')[0].focus()`);
            await press('ArrowRight', 39);
            await waitFor(`document.activeElement.textContent === 'Today'`);
            await press('Space', 32);
            await waitFor(`new URL(location.href).searchParams.get('date') === 'today' && document.getElementById('drive-sort')?.disabled === false`);
            assert.equal(await evaluate(`new URL(location.href).searchParams.get('sort')`), 'soonest', 'Date filtering preserves sorting');
            await evaluate(`document.querySelectorAll('[data-slot="toggle-group-item"]')[1].click()`);
            assert.equal(
                await evaluate(`document.querySelectorAll('[data-slot="toggle-group-item"]')[1].getAttribute('data-state')`),
                'on',
                'Clicking the selected date keeps a valid date filter',
            );
        }
    }
    console.log(
        'Directory filters: accessible names, keyboard selection, focus return, emergency and date filters work in both themes at all viewports',
    );
} finally {
    socket.close();
    await fetch(`${debugUrl}/json/close/${target.id}`);
}
