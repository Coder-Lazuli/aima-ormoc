const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const test = require('node:test');

function picker(name) {
    const source = fs.readFileSync(path.join(__dirname, '../../resources/views/filament/forms', `${name}.blade.php`), 'utf8');
    const data = source.match(/x-data="([\s\S]*?)"/)[1].replace(/@js\(((?:[^()]|\([^()]*\))*)\)/g, (_, value) => ({
        '$cards': '[{id: 1}]', '$drives': '[{id: 1}]', '$total': '2', '$selected': 'null',
        'isset($isLive) && $isLive()': 'false',
        '$initial ?? []': '[]', '$compatible ?? []': '[]', '$total ?? 0': '0', '$slots ?? null': 'null', 'isset($compatible)': 'true', '$saved ?? []': '[]', '$managing ?? false': 'false', '$title ?? null': 'null', "$only ?? 'ours'": "'ours'",
        '$groups': '{ours: {cards: [{id: 1}], total: 2}, network: {cards: [], total: 0}}',
    })[value] ?? 'null');
    let pending;
    let fail = true;
    const request = async () => {
        if (fail) throw new Error('offline');
        return { cards: [{ id: 2 }], drives: [{ id: 2 }], total: 2 };
    };
    const wire = { $entangle: () => null, openUnits: request, searchDrives: request, openRequests: request };
    const state = vm.runInNewContext(`(${data})`, {
        $wire: wire, setTimeout: (callback) => { pending = callback; return 1; }, clearTimeout() {},
    });
    return { state, wire, search: () => pending(), succeed: () => { fail = false; } };
}

for (const name of ['drive-picker', 'request-picker']) {
    test(`${name} recovers from failed searches and accepts a retry`, async () => {
        const instance = picker(name);
        instance.state.search();
        assert.equal(instance.state.searching, true);
        await instance.search();
        assert.equal(instance.state.searching, false);
        assert.match(instance.state.error, /Search failed/);
        instance.succeed();
        instance.state.search();
        await instance.search();
        assert.equal(instance.state.error, '');
        assert.equal(instance.state.searching, false);
        const rows = instance.state.cards ?? instance.state.drives ?? instance.state.groups.ours.cards;
        assert.equal(rows[0].id, 2);
    });

    if (name !== 'drive-picker') {
        test(`${name} releases View more after failure and preserves existing rows`, async () => {
            const instance = picker(name);
            await instance.state.more('ours');
            assert.equal(name === 'request-picker' ? instance.state.loading.ours : instance.state.loading, false);
            assert.match(instance.state.error, /Could not load more/);
            const rows = instance.state.cards ?? instance.state.groups.ours.cards;
            assert.equal(rows.length, 1);
            instance.succeed();
            await instance.state.more('ours');
            assert.equal(instance.state.error, '');
            assert.equal(rows.length, 2);
        });
    }
}

for (const name of ['request-picker']) {
    test(`${name} keeps a request chosen again, and the X takes it back`, () => {
        const { state } = picker(name);
        state.choose({ id: 7 });
        state.choose({ id: 7 });
        assert.equal(state.state, 7);
        state.choose({ id: 8 });
        assert.equal(state.state, 8);
        state.unchoose();
        assert.equal(state.state, null);
        assert.equal(state.chosen, null);
    });
}

test('typing a new query prevents the previous search from replacing the listed units during debounce', async () => {
    const instance = picker('unit-scanner');
    let resolve;
    instance.state.compatible = [{ serial: 'KEPT' }];
    instance.wire.openUnits = () => new Promise((done) => { resolve = done; });
    instance.state.search();
    const oldSearch = instance.search();
    instance.state.query = 'new query';
    instance.state.search();
    resolve({ cards: [{ serial: 'stale' }], total: 1 });
    await oldSearch;
    assert.equal(instance.state.compatible[0].serial, 'KEPT');
    assert.equal(instance.state.searching, true);
});

// The picker runs in its own vm context, so its arrays are copied before they are compared.
const serials = (list) => Array.from(list, (item) => item.serial);
const unit = (serial, component = 'Packed red cells', more = {}) => ({ serial, short: serial, type: 'O+', component, expires: 'Dec 1, 2026', waiting: false, din: '', product: '', blocked: null, ...more });

test('a listed unit moves to the added ones when clicked and back when the added one is clicked, without asking the server', () => {
    const { state } = picker('unit-scanner');
    state.compatible = [unit('A1'), unit('A2')];
    state.total = 2;

    assert.equal(state.add(state.compatible[0]), true);
    assert.deepEqual(serials(state.items), ['A1']);
    assert.deepEqual(serials(state.compatible), ['A2']);
    assert.deepEqual(Array.from(state.state), ['A1']);
    assert.equal(state.total, 1);

    state.release(0);
    assert.deepEqual(serials(state.items), []);
    assert.deepEqual(serials(state.compatible).sort(), ['A1', 'A2']);
    assert.equal(state.total, 2);
});

test('in single mode a unit chosen puts the one chosen before back in the list, so only one is ever chosen (a scan too)', async () => {
    const { state, wire } = picker('unit-scanner');
    state.single = true;
    state.compatible = [unit('A1'), unit('A2')];
    state.total = 2;

    state.add(state.compatible[0]);
    assert.deepEqual(serials(state.items), ['A1']);

    state.add(state.compatible.find((card) => card.serial === 'A2'));
    assert.deepEqual(serials(state.items), ['A2']);
    assert.deepEqual(serials(state.compatible), ['A1']);
    assert.deepEqual(Array.from(state.state), ['A2']);

    // A unit found by the server (scanned) replaces the chosen one the same way.
    wire.checkScan = async () => ({ ok: true, unit: unit('S1') });
    state.serial = 'S1';
    await state.scan();

    assert.deepEqual(serials(state.items), ['S1']);
    assert.deepEqual(serials(state.compatible).sort(), ['A1', 'A2']);
    assert.deepEqual(Array.from(state.state), ['S1']);
});

test('in single mode the list is hidden while a unit is chosen and shown again when it is taken out', () => {
    const { state } = picker('unit-scanner');
    state.single = true;
    state.compatible = [unit('A1'), unit('A2')];
    state.total = 2;

    assert.equal(state.listShown(), true);
    state.add(state.compatible[0]);
    assert.equal(state.listShown(), false);
    state.release(0);
    assert.equal(state.listShown(), true);

    // Where several units can be chosen the list stays after the first.
    state.single = false;
    state.add(state.compatible[0]);
    assert.equal(state.listShown(), true);
});

test('a component whose open slots are taken cannot be added again, and a unit that failed is blocked with its reason', () => {
    const { state } = picker('unit-scanner');
    state.slots = { 'Packed red cells': 1, Platelets: 1 };
    state.compatible = [unit('A1'), unit('A2'), unit('P1', 'Platelets'), unit('F1', 'Platelets', { blocked: 'Failed crossmatching against this request' })];

    assert.equal(state.add(state.compatible[0]), true);
    assert.equal(state.blockedFor(state.compatible[0]), 'No open slot left for this component.');
    assert.equal(state.add(state.compatible[0]), false);
    assert.equal(state.message, 'No open slot left for this component.');
    assert.equal(state.blockedFor(state.compatible[1]), null);
    assert.equal(state.blockedFor(state.compatible[2]), 'Failed crossmatching against this request');
});

test('the list is gone once a blood request has every slot filled, and back when a unit is taken out', () => {
    const { state } = picker('unit-scanner');
    state.slots = { 'Packed red cells': 1, Platelets: 1 };
    state.compatible = [unit('A1'), unit('P1', 'Platelets')];

    assert.equal(state.slotsFull(), false);
    state.add(state.compatible[0]);
    assert.equal(state.slotsFull(), false);
    state.add(state.compatible[0]);
    assert.equal(state.slotsFull(), true);
    state.release(0);
    assert.equal(state.slotsFull(), false);

    state.slots = null;
    assert.equal(state.slotsFull(), false, 'A list without slots (stock, a paper request) stays.');
});

test('the list is gone too when the slots left cannot be filled from it, but not while a search is typed', () => {
    const { state } = picker('unit-scanner');
    // A request that needs a whole blood and a platelet unit; the stock has only whole blood.
    state.slots = { 'Whole blood': 1, Platelets: 1 };
    state.compatible = [unit('W1', 'Whole blood'), unit('W2', 'Whole blood')];
    state.total = 2;

    assert.equal(state.exhausted(), false, 'Nothing added yet: the list stays.');
    state.add(state.compatible[0]);
    assert.equal(state.slotsFull(), false);
    assert.equal(state.exhausted(), true);

    state.query = 'W';
    assert.equal(state.exhausted(), false, 'A search in the box keeps the list.');
    state.query = '';

    state.release(0);
    assert.equal(state.exhausted(), false, 'A unit put back can be added again.');

    // More to load: the list stays.
    state.add(state.compatible[0]);
    state.total = 5;
    assert.equal(state.exhausted(), false);
});

test('Reset goes back to the saved units: what was added returns to the list and what was taken out leaves it again', () => {
    const { state } = picker('unit-scanner');
    const saved = [unit('S1'), unit('S2')];
    state.saved = saved.map((card) => ({ ...card }));
    state.items = saved.map((card) => ({ ...card }));
    state.state = ['S1', 'S2'];
    state.compatible = [unit('N1'), unit('N2')];
    state.total = 2;

    assert.equal(state.changed(), false);

    // Take S1 out (it goes back to the list) and add N1.
    state.release(0);
    state.add(state.compatible.find((card) => card.serial === 'N1'));

    assert.equal(state.changed(), true);
    assert.deepEqual(serials(state.items).sort(), ['N1', 'S2']);

    state.reset();

    assert.equal(state.changed(), false);
    assert.deepEqual(serials(state.items), ['S1', 'S2']);
    assert.deepEqual(serials(state.compatible).sort(), ['N1', 'N2']);
    assert.equal(state.total, 2);
    assert.deepEqual(Array.from(state.state), ['S1', 'S2']);
});

test('what a request still needs follows the units added, and a locked unit does not count', () => {
    const { state } = picker('unit-scanner');

    assert.deepEqual(Array.from(state.needs()), [], 'No request, no line.');

    state.slots = { 'Whole blood': 2, Platelets: 1 };
    state.items = [unit('L1', 'Whole blood', { locked: true })];
    state.compatible = [unit('W1', 'Whole blood'), unit('W2', 'Whole blood'), unit('P1', 'Platelets')];

    const needs = () => Array.from(state.needs()).map((need) => need.count + ' ' + need.component);

    assert.deepEqual(needs(), ['2 Whole blood', '1 Platelets']);

    state.add(state.compatible.find((card) => card.serial === 'W1'));
    assert.deepEqual(needs(), ['1 Whole blood', '1 Platelets']);

    state.add(state.compatible.find((card) => card.serial === 'W2'));
    state.add(state.compatible.find((card) => card.serial === 'P1'));
    assert.deepEqual(needs(), []);

    state.release(state.items.findIndex((card) => card.serial === 'W1'));
    assert.deepEqual(needs(), ['1 Whole blood']);
});

test('a locked unit has no way out and does not count against the slots', () => {
    const { state } = picker('unit-scanner');
    state.slots = { 'Whole blood': 1 };
    state.items = [unit('L1', 'Whole blood', { locked: true, lockedReason: 'Held by another facility.' })];
    state.state = ['L1'];
    state.compatible = [unit('W1', 'Whole blood')];

    state.release(0);

    assert.equal(state.items.length, 1, 'A locked unit stays.');
    assert.equal(state.message, 'Held by another facility.');
    // The locked unit holds a slot of its own, so the one open slot is still free.
    assert.equal(state.blockedFor(state.compatible[0]), null);
    assert.equal(state.slotsFull(), false);

    state.add(state.compatible[0]);

    assert.equal(state.slotsFull(), true);
});

test('another facility\'s unit taken out is declined, not offered in the list, and a click or Reset puts it back', () => {
    const { state } = picker('unit-scanner');
    state.hasList = true;
    state.managing = true;
    state.slots = { 'Whole blood': 1 };
    state.saved = [unit('O1', 'Whole blood', { other: true })];
    state.items = state.saved.map((card) => ({ ...card }));
    state.state = ['O1'];
    state.compatible = [];

    state.release(0);

    assert.deepEqual(Array.from(state.items), []);
    assert.deepEqual(Array.from(state.declined.map((card) => card.serial)), ['O1']);
    assert.deepEqual(Array.from(state.compatible), [], 'It is never offered in the list.');
    assert.equal(state.changed(), true);
    // Its slot reopens.
    assert.deepEqual(Array.from(state.state), []);

    state.restore(0);

    assert.deepEqual(Array.from(state.items.map((card) => card.serial)), ['O1']);
    assert.deepEqual(Array.from(state.declined), []);
    assert.equal(state.changed(), false);

    state.release(0);
    state.reset();

    assert.deepEqual(Array.from(state.items.map((card) => card.serial)), ['O1']);
    assert.deepEqual(Array.from(state.declined), []);
});

test('a scan of a unit on the page adds it directly, by serial number, by the number it arrived with or by a DIN with its product code, and a unit already added is refused at once', async () => {
    const { state, wire } = picker('unit-scanner');
    let asked = 0;
    wire.checkScan = async () => { asked++; return { ok: false, reason: 'No unit with that number is held by this facility.' }; };
    state.$refs = { first: { focus() {} }, product: { focus() {} } };
    state.$nextTick = (callback) => callback();
    state.compatible = [unit('A1'), unit('A2', 'Packed red cells', { din: 'W123', product: 'E0001' }), unit('A3', 'Platelets', { external: 'PRC-9' })];
    state.total = 3;

    state.serial = ' a1 ';
    await state.scan();
    state.serial = 'prc-9';
    await state.scan();
    assert.deepEqual(serials(state.items), ['A1', 'A3']);

    // A DIN on the page asks for its product code, in the second box, and adds the unit once it is given.
    state.serial = 'w123';
    await state.scan();
    assert.equal(state.needsProduct, true);
    assert.equal(asked, 0, 'A listed unit is added without a request.');

    state.product = 'e0001';
    await state.scan();
    assert.deepEqual(serials(state.items), ['A1', 'A3', 'A2']);
    assert.equal(state.needsProduct, false, 'The second box goes once the unit is added.');
    assert.equal(asked, 0);

    state.serial = 'A1';
    await state.scan();
    assert.equal(state.message, 'Already scanned.');
    assert.equal(asked, 0, 'A unit already added is refused without a request.');

    state.serial = 'ELSEWHERE';
    await state.scan();
    assert.equal(asked, 1, 'Any other number is checked by the server.');
});

test('the server saying a number is a DIN opens the product code box, and the next scan sends both', async () => {
    const { state, wire } = picker('unit-scanner');
    const calls = [];
    wire.checkScan = async (...args) => {
        calls.push(args);

        return args[0] === 'serial' ? { ok: false, needsProduct: true, reason: '' } : { ok: true, unit: unit('B1') };
    };
    state.$refs = { first: { focus() {} }, product: { focus() {} } };
    state.$nextTick = (callback) => callback();

    state.serial = 'DIN-1';
    await state.scan();
    assert.equal(state.needsProduct, true);
    assert.deepEqual(calls[0].slice(0, 4), ['serial', 'DIN-1', null, null]);

    // The product code is required once asked for.
    await state.scan();
    assert.equal(state.message, 'Enter the product code.');
    assert.equal(calls.length, 1);

    state.product = 'E0001';
    await state.scan();
    assert.deepEqual(calls[1].slice(0, 4), ['label', null, 'DIN-1', 'E0001']);
    assert.deepEqual(serials(state.items), ['B1']);
    assert.equal(state.needsProduct, false);
    assert.equal(state.serial, '');
});
test('custom screen forms use compiled styles instead of embedding CSS', () => {
    for (const name of ['unit-scanner', 'drive-picker', 'request-picker', 'donation-review', 'date-time-fields', 'attempt-window-warning', 'drive-schedule-messages']) {
        const source = fs.readFileSync(path.join(__dirname, '../../resources/views/filament/forms', `${name}.blade.php`), 'utf8');
        assert.doesNotMatch(source, /<style\b|\sstyle\s*=/i, name);
    }
});

test('the unit selection of Issue units tells Next how many units are to be issued, when asked and as they change', () => {
    const { state } = picker('unit-scanner');
    const heard = [];
    state.announcesCount = true;
    state.$dispatch = (name, detail) => heard.push([name, detail]);

    state.announce();
    state.items = [unit('A1')];
    state.announce();

    assert.deepEqual(heard.map((event) => [event[0], event[1]]), [['unit-scanner-count', 0], ['unit-scanner-count', 1]]);

    // A page whose Next does not wait for a unit is told nothing.
    const quiet = picker('unit-scanner').state;
    const none = [];
    quiet.$dispatch = (name) => none.push(name);
    quiet.announce();

    assert.deepEqual(none, []);
});
