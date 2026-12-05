// Run by tests/Feature/Frontend/VitalsValidateTest.php with node. R4.1: the check a measurement
// box makes when staff leave it.
import assert from 'node:assert/strict';
await import('../../public/js/app/vitals-validate.js');
const { check, bounds, parseRanges } = globalThis.aimaVitals;

const temperature = { min: 34, max: 37.5 };

// inside, and exactly at each limit
assert.equal(check({ ...temperature, value: '36.5' }), true);
assert.equal(check({ ...temperature, value: '34' }), true);
assert.equal(check({ ...temperature, value: '37.5' }), true);

// outside
assert.equal(check({ ...temperature, value: '37.6' }), false);
assert.equal(check({ ...temperature, value: '33.9' }), false);

// a comma as the decimal mark, and spaces, are read as typed
assert.equal(check({ ...temperature, value: ' 36,5 ' }), true);

// not a number
assert.equal(check({ ...temperature, value: 'abc' }), false);

// a blank box says nothing; "required" speaks for it when the form is sent
assert.equal(check({ ...temperature, value: '' }), null);
assert.equal(check({ ...temperature, value: '   ' }), null);

// whole numbers only where asked
assert.equal(check({ min: 60, max: 100, integer: true, value: '72' }), true);
assert.equal(check({ min: 60, max: 100, integer: true, value: '72.5' }), false);
assert.equal(check({ min: 60, max: 100, integer: true, value: '59' }), false);

// diastolic must stay under systolic, once the systolic is a number
assert.equal(check({ min: 60, max: 100, integer: true, value: '80', other: '120' }), true);
assert.equal(check({ min: 60, max: 100, integer: true, value: '95', other: '90' }), false);
assert.equal(check({ min: 60, max: 100, integer: true, value: '90', other: '90' }), false);
assert.equal(check({ min: 60, max: 100, integer: true, value: '95', other: '' }), true);
assert.equal(check({ min: 60, max: 100, integer: true, value: '95', other: 'x' }), true);

// a minimum must not be above the maximum, and a maximum not below the minimum, once the other is a number
assert.equal(check({ min: 1, max: 6, integer: true, value: '3', atMost: '4' }), true);
assert.equal(check({ min: 1, max: 6, integer: true, value: '4', atMost: '4' }), true);
assert.equal(check({ min: 1, max: 6, integer: true, value: '5', atMost: '4' }), false);
assert.equal(check({ min: 1, max: 6, integer: true, value: '5', atMost: '' }), true);
assert.equal(check({ min: 1, max: 6, integer: true, value: '3', atLeast: '2' }), true);
assert.equal(check({ min: 1, max: 6, integer: true, value: '2', atLeast: '3' }), false);

// a freezer range with negative numbers
assert.equal(check({ min: -30, max: -18, integer: true, value: '-25' }), true);
assert.equal(check({ min: -30, max: -18, integer: true, value: '-17' }), false);
assert.equal(check({ min: -30, max: -18, integer: true, value: '-31' }), false);

// the minimum's highest follows the maximum down; the maximum's lowest follows the minimum up
assert.deepEqual(bounds({ min: 1, max: 6, kind: 'atMost', partner: '6' }), { min: 1, max: 6 });
assert.deepEqual(bounds({ min: 1, max: 6, kind: 'atMost', partner: '4' }), { min: 1, max: 4 });
assert.deepEqual(bounds({ min: 1, max: 6, kind: 'atLeast', partner: '3' }), { min: 3, max: 6 });
assert.deepEqual(bounds({ min: 1, max: 6, kind: 'atLeast', partner: '1' }), { min: 1, max: 6 });
// a blank, unreadable or out-of-range other box changes nothing beyond the box's own limits
assert.deepEqual(bounds({ min: 1, max: 6, kind: 'atMost', partner: '' }), { min: 1, max: 6 });
assert.deepEqual(bounds({ min: 1, max: 6, kind: 'atMost', partner: 'x' }), { min: 1, max: 6 });
assert.deepEqual(bounds({ min: 1, max: 6, kind: 'atMost', partner: '9' }), { min: 1, max: 6 });
assert.deepEqual(bounds({ min: 1, max: 6, kind: 'atMost', partner: '0' }), { min: 1, max: 1 });
assert.deepEqual(bounds({ min: -30, max: -18, kind: 'atLeast', partner: '-25' }), { min: -25, max: -18 });

// the limits per component, as the page writes them (no quotes: a quote would end the attribute)
assert.deepEqual(parseRanges('WHOLE_BLOOD:1:6,PLATELETS:20:24,FRESH_FROZEN_PLASMA:-30:-18'), {
    WHOLE_BLOOD: [1, 6], PLATELETS: [20, 24], FRESH_FROZEN_PLASMA: [-30, -18],
});
assert.deepEqual(parseRanges(''), {});

console.log('vitals-validate: ok');
