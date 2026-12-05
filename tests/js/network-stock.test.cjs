const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { test } = require('node:test');
const { runInNewContext } = require('node:vm');

let networkStock;
runInNewContext(readFileSync('public/js/app/network-stock.js', 'utf8'), {
    document: {
        addEventListener(event, register) {
            assert.equal(event, 'alpine:init');
            register();
        },
    },
    window: {
        Alpine: {
            data(name, factory) {
                assert.equal(name, 'networkStock');
                networkStock = factory;
            },
        },
    },
});

const byType = {
    'A|POSITIVE': { PLATELETS: 1 },
    'A|NEGATIVE': { PLATELETS: 2 },
    'B|POSITIVE': { PLATELETS: 3 },
    'AB|POSITIVE': { PLATELETS: 0 },
};
const stock = () =>
    networkStock({
        type: '',
        highlight: ['PLATELETS'],
        facilities: { 1: { name: 'Blood bank', byType, contacts: [] } },
    });

test('filters totals and clears highlights without a server request', () => {
    const state = stock();
    assert.equal(state.total(byType, 'PLATELETS'), 6);
    assert.equal(state.marked(byType, 'PLATELETS'), true);
    assert.match(state.totalClasses(byType, 'PLATELETS'), /(?:^|\s)(?:bg|text|ring)-primary-/);
    state.type = 'A|NEGATIVE';
    assert.equal(state.total(byType, 'PLATELETS'), 2);
    assert.equal(state.anyMarked(byType), true);
    state.highlight = [];
    assert.equal(state.anyMarked(byType), false);
    assert.equal(state.marked(byType, 'PLATELETS'), false);
    assert.doesNotMatch(state.totalClasses(byType, 'PLATELETS'), /(?:^|\s)(?:bg|text|ring)-primary-/);
    state.type = 'AB|POSITIVE';
    assert.equal(state.total(byType, 'PLATELETS'), 0);
    assert.equal(state.marked(byType, 'PLATELETS'), false);
    state.type = '';
    assert.equal(state.total(byType, 'PLATELETS'), 6);
});

test('opens the selected facility in the native modal', () => {
    const state = stock();
    let dispatched;
    state.$dispatch = (event, options) => {
        dispatched = { event, options };
    };
    state.open(1);
    assert.equal(dispatched.event, 'open-modal');
    assert.equal(dispatched.options.id, 'network-stock-details');
    assert.equal(state.current, state.facilities[1]);
});

test('marks only the highlighted component of the filtered blood type, when it holds stock', () => {
    const state = stock();
    state.current = state.facilities[1];
    assert.equal(state.cellMarked('A|POSITIVE', 'PLATELETS'), false);
    state.type = 'A|POSITIVE';
    assert.equal(state.cellMarked('A|POSITIVE', 'PLATELETS'), true);
    assert.equal(state.cellMarked('A|NEGATIVE', 'PLATELETS'), false);
    assert.equal(state.cellMarked('A|POSITIVE', 'PACKED_RBC'), false);
    state.type = 'AB|POSITIVE';
    assert.equal(state.cellMarked('AB|POSITIVE', 'PLATELETS'), false);
    state.type = 'A|POSITIVE';
    state.highlight = [];
    assert.equal(state.cellMarked('A|POSITIVE', 'PLATELETS'), false);
});

test('unfiltered page initialization clears totals filtering and highlights', () => {
    const state = networkStock({ type: '', highlight: [], facilities: stock().facilities });
    state.current = state.facilities[1];
    assert.equal(state.total(byType, 'PLATELETS'), 6);
    assert.equal(state.anyMarked(byType), false);
    assert.equal(state.cellMarked('A|POSITIVE', 'PLATELETS'), false);
});
