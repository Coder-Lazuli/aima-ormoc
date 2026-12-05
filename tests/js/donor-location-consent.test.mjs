import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

const source = fs.readFileSync(new URL('../../public/js/app/donor-location-consent.js', import.meta.url), 'utf8');
const position = { coords: { latitude: 11.004237, longitude: 124.61129, accuracy: 20 } };

function component(geolocation, wire, secure = true) {
    const context = { window: { isSecureContext: secure }, navigator: { geolocation } };
    vm.runInNewContext(source, context);
    return context.window.donorLocationConsent({ wire });
}

let calls = 0;
let requests = 0;
const geo = { getCurrentPosition(success, error, options) {
    requests++;
    assert.equal(options.maximumAge, 0);
    assert.ok(options.timeout > 0);
    success(position);
} };
const wire = { async reportLocation(id, coordinates) {
    calls++;
    assert.equal(id, 7);
    assert.equal(coordinates.latitude, position.coords.latitude);
    assert.equal(coordinates.longitude, position.coords.longitude);
    assert.equal(Object.keys(coordinates).length, 2);
    return true;
} };
const ready = component(geo, wire);
assert.equal(requests, 0);
await ready.request(7);
assert.equal(calls, 1);
assert.equal(ready.message, '');

for (const [code, message] of [[1, /permission/i], [2, /unavailable/i], [3, /timed out/i]]) {
    const denied = component({ getCurrentPosition(success, error) { error({ code }); } }, wire);
    await denied.request(7);
    assert.match(denied.message, message);
    assert.equal(calls, 1);
}

const unsupported = component(undefined, wire);
await unsupported.request(7);
assert.match(unsupported.message, /not support/i);
const insecure = component(geo, wire, false);
await insecure.request(7);
assert.match(insecure.message, /secure|HTTPS/i);
assert.equal(requests, 1);

const failed = component(geo, { async reportLocation() { throw new Error('offline'); } });
await failed.request(7);
assert.match(failed.message, /not saved|try again/i);

const changed = component(geo, { async reportLocation() { return false; } });
await changed.request(7);
assert.match(changed.message, /consent.*changed/i);

const invalid = component(geo, { async reportLocation() { return undefined; } });
await invalid.request(7);
assert.match(invalid.message, /error message/i);

let receive;
const pending = component({ getCurrentPosition(success) { receive = success; } }, wire);
const request = pending.request(7);
pending.cancel();
receive(position);
await request;
assert.equal(calls, 1);
assert.equal(pending.message, '');

console.log('donor-location-consent: ok');
