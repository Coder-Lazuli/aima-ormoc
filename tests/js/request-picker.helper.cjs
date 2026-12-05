const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

async function main() {
    const input = JSON.parse(fs.readFileSync(0, 'utf8'));
    let pendingSearch;
    const calls = [];
    const wire = {
        $entangle: () => null,
        async openRequests(group, offset, query) {
            calls.push({ group, offset, query });
            return { cards: [{ id: `${group}-${offset}-${query}` }], total: offset + 1 };
        },
    };
    const create = () => vm.runInNewContext(`(${input.data})`, {
        $wire: wire,
        setTimeout: (callback) => { pendingSearch = callback; return 1; },
        clearTimeout: () => { pendingSearch = null; },
    });
    const picker = create();
    for (const key of Object.keys(picker)) {
        if (typeof picker[key] === 'function') picker[key] = picker[key].bind(picker);
    }
    picker.init();
    assert.equal(picker.tab, 'ours');
    for (const [index, handler] of input.tabs.entries()) {
        vm.runInNewContext(handler, picker);
        assert.equal(picker.tab, ['ours', 'network'][index]);
    }
    picker.card = picker.groups.network.cards[0];
    assert.equal(vm.runInNewContext(input.disabled, picker), true);
    vm.runInNewContext(input.choose, picker);
    assert.equal(picker.state, null, 'The existing target cannot be chosen again.');
    picker.card = picker.groups.ours.cards[0];
    assert.equal(vm.runInNewContext(input.disabled, picker), false);
    vm.runInNewContext(input.choose, picker);
    assert.equal(picker.state, 'own-request');
    assert.equal(vm.runInNewContext(input.pressed, picker), true);
    assert.equal(calls.length, 0, 'Choosing a request stays in the browser.');
    assert.equal(vm.runInNewContext(input.hasMore, picker), true);
    await vm.runInNewContext(input.more, picker);
    assert.equal(calls[0].offset, 1);
    assert.equal(picker.groups.ours.cards.length, 2);
    assert.equal(vm.runInNewContext(input.hasMore, picker), false);
    picker.query = 'old search';
    picker.search();
    picker.query = '  latest search  ';
    picker.search();
    assert.equal(calls.length, 1, 'Search is deferred until typing stops.');
    await pendingSearch();
    assert.deepEqual(calls.slice(1), [
        { group: 'ours', offset: 0, query: 'latest search' },
        { group: 'network', offset: 0, query: 'latest search' },
    ]);
    assert.equal(picker.groups.ours.cards[0].id, 'ours-0-latest search');
    assert.equal(picker.groups.network.cards[0].id, 'network-0-latest search');
    const emptyOwn = create();
    emptyOwn.groups.ours = { cards: [], total: 0 };
    emptyOwn.init();
    assert.equal(emptyOwn.tab, 'network', 'Open the group that contains requests.');
}

main().catch((error) => { console.error(error); process.exitCode = 1; });
