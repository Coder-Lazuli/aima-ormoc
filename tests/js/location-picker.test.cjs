const assert = require('node:assert/strict');
const fs = require('node:fs');
const test = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(require('node:path').join(__dirname, '../../public/js/app/location-picker.js'), 'utf8');

// The picker as Alpine builds it: the script registers a factory on `alpine:init`, which the page then calls with a config.
function picker(state, extra = {}) {
    let factory = null;
    const handlers = [];
    const context = {
        document: { addEventListener: (name, handler) => handlers.push([name, handler]) },
        window: { Alpine: { data: (name, make) => { factory = make; } } },
    };

    vm.runInNewContext(source, context);
    handlers.filter(([name]) => name === 'alpine:init').forEach(([, handler]) => handler());

    return factory({
        wire: { $get: (path) => state[path], $set: (path, value) => { state[path] = value; } },
        addrPath: 'complete_address',
        ...extra,
    });
}

test('fills the venue name with the address up to its first comma', () => {
    const state = {};
    const component = picker(state, { namePath: 'venue_name' });

    component.setAddress('Ormoc City Hall, Rizal Street, Cogon, Ormoc, Leyte');

    assert.equal(state.complete_address, 'Ormoc City Hall, Rizal Street, Cogon, Ormoc, Leyte');
    assert.equal(state.venue_name, 'Ormoc City Hall');
});

test('replaces a name it filled itself when the address is prefilled again', () => {
    const state = {};
    const component = picker(state, { namePath: 'venue_name' });

    component.setAddress('Ormoc City Hall, Rizal Street, Ormoc');
    component.setAddress('Ormoc District Hospital, Real Street, Ormoc');

    assert.equal(state.venue_name, 'Ormoc District Hospital');
});

test('never overwrites a venue name staff typed', () => {
    const state = { venue_name: 'Our own name' };
    const component = picker(state, { namePath: 'venue_name' });

    component.setAddress('Ormoc City Hall, Rizal Street, Ormoc');

    assert.equal(state.venue_name, 'Our own name');
    assert.equal(state.complete_address, 'Ormoc City Hall, Rizal Street, Ormoc');
});

test('stops replacing the name once staff have edited what it filled', () => {
    const state = {};
    const component = picker(state, { namePath: 'venue_name' });

    component.setAddress('Ormoc City Hall, Rizal Street, Ormoc');
    state.venue_name = 'City Hall (north wing)';
    component.setAddress('Somewhere Else, Another Street, Ormoc');

    assert.equal(state.venue_name, 'City Hall (north wing)');
});

test('uses the whole address when it has no comma, and fills nothing from an empty one', () => {
    const state = {};
    const component = picker(state, { namePath: 'venue_name' });

    component.setAddress('Ormoc City Hall');
    assert.equal(state.venue_name, 'Ormoc City Hall');

    const empty = {};
    picker(empty, { namePath: 'venue_name' }).setAddress(', Rizal Street');
    assert.equal(empty.venue_name, undefined);
});

test('leaves every name alone on a picker with no name field', () => {
    const state = { venue_name: '' };
    const component = picker(state);

    component.setAddress('Ormoc City Hall, Rizal Street, Ormoc');

    assert.equal(state.complete_address, 'Ormoc City Hall, Rizal Street, Ormoc');
    assert.equal(state.venue_name, '');
});
