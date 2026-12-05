const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const input = JSON.parse(fs.readFileSync(0, 'utf8'));
class Clock extends Date {
    constructor(...args) { super(...(args.length ? args : [input.now])); }
}
const field = vm.runInNewContext(`(${input.data})`, {
    $wire: { $entangle: () => null },
    Date: Clock,
});
field.$watch = () => {};
field.init();
assert.equal(field.earliest, input.earliest);
field.date = input.earliest.slice(0, 10);
field.time = '';
field.commit();
assert.equal(field.state, input.earliest, 'A date without a time starts at its earliest allowed time.');
field.date = '1900-01-01';
field.time = '00:00';
field.commit();
assert.equal(field.state, input.earliest, 'An earlier moment is clamped to the preceding event.');
field.date = '2999-12-31';
field.time = '23:59';
field.commit();
assert.equal(field.state, field.latest(), 'A future moment is clamped to now.');
field.date = '';
field.commit();
assert.equal(field.state, null, 'Clearing the date clears the value submitted.');
