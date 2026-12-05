const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { test } = require('node:test');
const { runInNewContext } = require('node:vm');

let universalSearch;
const calls = [];
const context = {
    document: {
        addEventListener(event, register) {
            assert.equal(event, 'alpine:init');
            register();
        },
        querySelector: () => ({ content: 'token' }),
    },
    window: {
        Alpine: {
            data(name, factory) {
                assert.equal(name, 'universalSearch');
                universalSearch = factory;
            },
        },
        location: { assign: (url) => calls.push(['assign', url]) },
    },
    fetch: async () => {
        throw new Error('not set');
    },
};
runInNewContext(readFileSync('public/js/app/universal-search.js', 'utf8'), context);

// Arrays made inside the script's own context are not this realm's, so they are compared as plain data.
const plain = (value) => JSON.parse(JSON.stringify(value));
const search = () => ({ ...universalSearch({ url: '/search' }), $refs: {}, $nextTick: (callback) => callback() });
const withBox = (state) => {
    const box = { focused: false, selected: false, focus() { this.focused = true; }, select() { this.selected = true; } };
    state.$refs.box = box;
    return box;
};
const key = (props = {}, target = null) => ({ key: '/', ctrlKey: false, altKey: false, metaKey: false, isComposing: false, target, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; }, ...props });
const answer = (groups) => async () => ({ ok: true, json: async () => ({ groups }) });
const groups = [
    { key: 'requests', label: 'Blood requests', results: [{ title: 'Request A', subtitle: 'x', url: '/r/a' }, { title: 'Request B', subtitle: 'y', url: '/r/b' }], see_all: '/requests?search=ab' },
    { key: 'units', label: 'Blood units', results: [{ title: 'Unit C', subtitle: 'z', url: '/u/c' }], see_all: null },
];

test('the slash key focuses the box from a page with no field focused, and leaves a field, a window and a modifier alone', () => {
    const state = search();
    const box = withBox(state);
    const field = { closest: (selector) => (selector.includes('input') ? {} : null) };
    const page = { closest: () => null };

    const typing = key({}, field);
    state.shortcut(typing);
    assert.equal(typing.defaultPrevented, false);
    assert.equal(box.focused, false);

    for (const props of [{ ctrlKey: true }, { altKey: true }, { metaKey: true }, { isComposing: true }, { key: ',' }, { key: 'a' }]) {
        const other = key(props, page);
        state.shortcut(other);
        assert.equal(other.defaultPrevented, false);
    }

    const open = key({}, page);
    state.shortcut(open);
    assert.equal(open.defaultPrevented, true);
    assert.equal(box.focused, true);
    assert.equal(box.selected, true);
});

test('a search under three characters is not asked for and closes the dropdown', async () => {
    const state = search();
    let asked = 0;
    context.fetch = async () => { asked++; return answer(groups)(); };
    state.open = true;
    state.groups = [{ key: 'requests', results: [] }];

    state.q = 'ab';
    await state.ask();

    assert.equal(asked, 0);
    assert.equal(state.open, false);
    assert.deepEqual(plain(state.groups), []);
});

test('an answer keeps its groups and Show more links, and numbers the results across them for the arrow keys', async () => {
    const state = search();
    context.fetch = answer(groups);
    state.q = 'request';
    await state.ask();

    assert.deepEqual(plain(state.groups.map((group) => group.key)), ['requests', 'units']);
    assert.deepEqual(plain(state.navigable().map((result) => result.index)), [0, 1, 2]);
    assert.equal(state.groups[0].see_all, '/requests?search=ab');
    assert.equal(state.groups[1].see_all, null);
    assert.equal(state.current, 'requests');
    assert.equal(state.open, true);
    assert.equal(state.message, '');
});

test('the first result is marked as soon as results show, so Enter or an arrow key works at once, and the arrow keys then move and wrap', async () => {
    const state = search();
    context.fetch = answer(groups);
    state.q = 'request';
    await state.ask();

    assert.equal(state.active, 0);

    state.move(1);
    assert.equal(state.active, 1);
    state.move(-1);
    state.move(-1);
    assert.equal(state.active, 2);
    state.move(1);
    assert.equal(state.active, 0);
    state.move(1);
    state.move(1);
    assert.equal(state.active, 2);
    state.enter();
    assert.deepEqual(calls.pop(), ['assign', '/u/c']);
});

test('Enter opens the first result at once, and the box is emptied of what was searched for', async () => {
    const state = search();
    context.fetch = answer(groups);
    state.q = 'request';
    await state.ask();

    state.enter();

    assert.deepEqual(calls.pop(), ['assign', '/r/a']);
    assert.equal(state.q, '');
    assert.equal(state.open, false);
    assert.deepEqual(plain(state.groups), []);

    // The same words searched again are asked again.
    state.q = 'request';
    await state.ask();
    assert.equal(state.groups.length, 2);
});

test('a result the person marked is kept when more results arrive, and one they did not is replaced by the new first', async () => {
    const state = withCatalog();
    context.fetch = answer(groups);

    state.q = 'requests';
    state.typed();
    assert.equal(state.active, 0);

    state.move(1);
    const marked = state.navigable()[state.active].title;
    await state.ask();
    assert.equal(state.navigable()[state.active].title, marked);

    const untouched = withCatalog();
    untouched.q = 'requests';
    untouched.typed();
    await untouched.ask();
    assert.equal(untouched.active, 0);
});

test('nothing found and a failed search are said, and a slower answer to an earlier search is not shown over a newer one', async () => {
    const state = search();
    context.fetch = answer([]);
    state.q = 'nothing here';
    await state.ask();
    assert.equal(state.message, 'Nothing found.');

    context.fetch = async () => ({ ok: false });
    state.q = 'nothing there';
    await state.ask();
    assert.equal(state.message, 'The search could not be run. Try again.');

    let release;
    context.fetch = () => new Promise((resolve) => { release = () => resolve({ ok: true, json: async () => ({ groups }) }); });
    state.q = 'first';
    const slow = state.ask();
    const slowRelease = release;
    context.fetch = answer([{ key: 'units', label: 'Blood units', results: [{ title: 'Newer', subtitle: '', url: '/n' }], see_all: null }]);
    state.q = 'second';
    await state.ask();
    slowRelease();
    await slow;

    assert.equal(state.groups[0].results[0].title, 'Newer');
});

test('a blood type is asked for from two characters, and a letter or a sign alone is not', async () => {
    const state = search();
    let asked = 0;
    context.fetch = async () => { asked++; return answer(groups)(); };

    for (const typed of ['A+', 'ab-', 'O +']) {
        state.q = typed;
        await state.ask();
    }

    assert.equal(asked, 3);

    for (const typed of ['A', '+', 'ab']) {
        state.q = typed;
        await state.ask();
    }

    assert.equal(asked, 3);
});

test('Escape closes the dropdown and takes the focus out of the box', () => {
    const state = search();
    const box = { blurred: false, blur() { this.blurred = true; } };
    state.$refs.box = box;
    state.open = true;
    state.active = 2;

    state.leave();

    assert.equal(state.open, false);
    assert.equal(state.active, -1);
    assert.equal(box.blurred, true);
});

test('a group is shown with the sidebar icon the page drew for its key, and with none when the page drew none', () => {
    const state = search();
    state.$refs.icons = { children: [{ dataset: { icon: 'units' }, innerHTML: '<svg>drop</svg>' }, { dataset: { icon: 'requests' }, innerHTML: '<svg>list</svg>' }] };

    assert.equal(state.icon('units'), '<svg>drop</svg>');
    assert.equal(state.icon('batches'), '');
});

test('Enter before the answer has arrived shows placeholders at once, asking without the pause, and the answer replaces them', async () => {
    const state = search();
    let asked = 0;
    let release;
    context.fetch = () => { asked++; return new Promise((resolve) => { release = () => resolve({ ok: true, json: async () => ({ groups }) }); }); };

    state.q = 'request';
    state.enter();

    assert.equal(state.open, true);
    assert.equal(state.waiting, true);
    assert.equal(asked, 1);

    // The pause after typing ends later: the same search is not asked twice.
    state.ask();
    assert.equal(asked, 1);

    release();
    await new Promise((resolve) => setTimeout(resolve, 0));

    assert.equal(state.waiting, false);
    assert.equal(state.groups.length, 2);
    assert.equal(calls.length, 0);
});

test('Enter with the results already in shows them without asking again, and a short search is ignored', async () => {
    const state = search();
    let asked = 0;
    context.fetch = async () => { asked++; return answer(groups)(); };
    state.q = 'request';
    await state.ask();
    state.close();

    state.enter();

    assert.equal(state.open, true);
    assert.equal(state.active, 0);
    assert.equal(state.waiting, false);
    assert.equal(asked, 1);
    assert.equal(calls.length, 0);

    const short = search();
    short.q = 'ab';
    short.enter();

    assert.equal(short.open, false);
    assert.equal(short.waiting, false);
});

test('a failed search is asked again on Enter, and the placeholders do not stay', async () => {
    const state = search();
    context.fetch = async () => ({ ok: false });
    state.q = 'request';
    state.enter();
    await new Promise((resolve) => setTimeout(resolve, 0));

    assert.equal(state.waiting, false);
    assert.equal(state.message, 'The search could not be run. Try again.');

    let asked = 0;
    context.fetch = async () => { asked++; return answer(groups)(); };
    state.enter();
    await new Promise((resolve) => setTimeout(resolve, 0));

    assert.equal(asked, 1);
    assert.equal(state.groups.length, 2);
});

const catalog = [
    { group: 'actions', title: 'Add external units', subtitle: 'Blood Units', url: '/units/create', icon: 'actions-0' },
    { group: 'actions', title: 'Record blood request', subtitle: 'Blood Requests', url: '/requests/create', icon: 'actions-1' },
    { group: 'actions', title: 'Create new batch', subtitle: 'Blood Units', url: '/batches/create', icon: 'actions-2' },
    { group: 'actions', title: 'Add a patient', subtitle: 'Other People', url: '/patients?action=add', icon: 'actions-3' },
    { group: 'pages', title: 'Our Requests', subtitle: 'Blood Requests', url: '/requests', icon: 'pages-4' },
    { group: 'pages', title: 'Network Requests', subtitle: 'Blood Requests', url: '/requests/network', icon: 'pages-5' },
    { group: 'pages', title: 'Facility profile', subtitle: '', url: '/profile', icon: 'pages-6' },
    { group: 'pages', title: 'Scarcity thresholds', subtitle: '', url: '/scarcity', icon: 'pages-7' },
    { group: 'pages', title: 'Patients', subtitle: 'Other People', url: '/patients', icon: 'pages-8' },
];
const withCatalog = () => ({ ...universalSearch({ url: '/search', catalog }), $refs: {}, $nextTick: (callback) => callback() });
const titles = (groups, key) => plain(groups.find((group) => group.key === key)?.results.map((result) => result.title) ?? []);

test('add, create, record, register and new are one word, plurals are alike, and a word may be of the title or the group', () => {
    const state = withCatalog();

    assert.deepEqual(titles(state.match('record unit'), 'actions'), ['Add external units']);
    assert.deepEqual(titles(state.match('create unit'), 'actions'), ['Add external units']);
    assert.deepEqual(titles(state.match('new patient'), 'actions'), ['Add a patient']);
    assert.deepEqual(titles(state.match('add'), 'actions'), ['Add external units', 'Record blood request', 'Create new batch', 'Add a patient']);
    assert.deepEqual(titles(state.match('patients'), 'pages'), ['Patients']);
    // The sidebar's group is searched with the item, those with every word in the title first.
    assert.deepEqual(titles(state.match('blood requests'), 'pages'), ['Our Requests', 'Network Requests']);
    assert.deepEqual(titles(state.match('scarcity'), 'pages'), ['Scarcity thresholds']);
    assert.deepEqual(plain(state.match('nothing like this')), []);
    // A blood type is for the server's units and requests.
    assert.deepEqual(plain(state.match('A+')), []);
});

test('typing shows the pages and actions at once, and the server\'s answer is added below them, the marked result kept', async () => {
    const state = withCatalog();
    context.fetch = answer(groups);

    state.q = 'requests';
    state.typed();

    assert.equal(state.open, true);
    assert.deepEqual(plain(state.groups.map((group) => group.key)), ['actions', 'pages']);

    state.move(1);
    const marked = state.navigable()[state.active].title;

    await state.ask();

    assert.deepEqual(plain(state.groups.map((group) => group.key)), ['actions', 'pages', 'requests', 'units']);
    assert.equal(state.navigable()[state.active].title, marked);
});

test('Enter before the answer keeps what the browser found and holds placeholders for the server\'s groups only', async () => {
    const state = withCatalog();
    let release;
    context.fetch = () => new Promise((resolve) => { release = () => resolve({ ok: true, json: async () => ({ groups }) }); });

    state.q = 'requests';
    state.typed();
    state.close();
    state.enter();

    assert.equal(state.waiting, true);
    assert.deepEqual(plain(state.groups.map((group) => group.key)), ['actions', 'pages']);

    release();
    await new Promise((resolve) => setTimeout(resolve, 0));

    assert.equal(state.waiting, false);
    assert.deepEqual(plain(state.groups.map((group) => group.key)), ['actions', 'pages', 'requests', 'units']);
});

test('a search too short for the browser clears what it found, and the page is Nothing found only when the server has nothing either', async () => {
    const state = withCatalog();
    context.fetch = answer([]);

    state.q = 'ab';
    state.typed();
    assert.deepEqual(plain(state.groups), []);
    assert.equal(state.open, false);

    state.q = 'zzzzz';
    state.typed();
    await state.ask();
    assert.equal(state.message, 'Nothing found.');
});
