const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { test } = require('node:test');

const view = (name) => fs.readFileSync(path.resolve(__dirname, `../../resources/views/account-link/${name}.blade.php`), 'utf8');
const script = [...view('layout').matchAll(/<script>([\s\S]*?)<\/script>/g)].at(-1)[1];

function accountLinkForm(pendingLabel = 'Sending link…') {
    const handlers = {};
    const timers = new Map();
    const attributes = {};
    const status = { textContent: '' };
    const button = {
        textContent: 'Send me a link', dataset: {}, style: {},
        setAttribute: (key, value) => { attributes[key] = value; },
        removeAttribute: (key) => { delete attributes[key]; },
    };
    const form = {
        dataset: { pendingLabel },
        querySelectorAll: () => [button],
        querySelector: () => status,
        setAttribute: (key, value) => { attributes[key] = value; },
        removeAttribute: (key) => { delete attributes[key]; },
        addEventListener: (name, handler) => { handlers[name] = handler; },
    };
    const navigator = { onLine: true };
    const window = {
        addEventListener: (name, handler) => { handlers[name] = handler; },
        setTimeout: (callback, delay) => { timers.set(delay, callback); return delay; },
        clearTimeout: (id) => timers.delete(id),
    };
    vm.runInNewContext(script, { document: { querySelectorAll: () => [form] }, window, navigator });
    return {
        form, button, status, attributes, navigator, timers,
        submit() {
            let prevented = false;
            handlers.submit({ preventDefault: () => { prevented = true; } });
            return prevented;
        },
        dispatch: (name, event = {}) => handlers[name](event),
    };
}

test('native POST proceeds once with an accessible operation-specific pending state', () => {
    for (const pendingLabel of ['Sending link…', 'Setting password…', 'Changing password…']) {
        const ui = accountLinkForm(pendingLabel);

        assert.equal(ui.submit(), false);

        assert.equal(ui.button.textContent, pendingLabel);
        assert.equal(ui.button.disabled, true);
        assert.equal(ui.attributes['aria-disabled'], 'true');
        assert.equal(ui.attributes['aria-busy'], 'true');
        assert.equal(ui.status.textContent, pendingLabel);
        assert.equal(ui.submit(), true, 'A second click must not send a second POST');
        assert.equal(ui.timers.size, 1);
    }
});

test('a slow POST gives guidance without unlocking or resending an uncertain operation', () => {
    const ui = accountLinkForm();
    ui.submit();

    assert.equal(ui.timers.size, 1, 'A long-wait guidance timer is scheduled');
    const [longWaitDelay] = ui.timers.keys();
    ui.timers.get(longWaitDelay)();

    assert.match(ui.status.textContent, /taking longer/i);
    assert.match(ui.status.textContent, /avoid submitting again/i);
    assert.equal(ui.submit(), true);
});

test('offline submission keeps the form available and reconnecting asks for an explicit retry', () => {
    const ui = accountLinkForm();
    ui.navigator.onLine = false;

    assert.equal(ui.submit(), true);

    assert.match(ui.status.textContent, /offline/i);
    assert.equal(ui.attributes['aria-disabled'], undefined);
    assert.equal(ui.timers.size, 0);
    ui.navigator.onLine = true;
    ui.dispatch('online');
    assert.match(ui.status.textContent, /submit again/i);
    assert.equal(ui.form.dataset.sending, undefined, 'Reconnecting must never automatically submit');
    assert.equal(ui.submit(), false);
});

test('offline notifications during an in-flight POST preserve its uncertain pending state', () => {
    const ui = accountLinkForm();
    ui.submit();

    ui.navigator.onLine = false;
    ui.dispatch('offline');

    assert.match(ui.status.textContent, /connection/i);
    assert.match(ui.status.textContent, /avoid submitting again/i);
    ui.navigator.onLine = true;
    ui.dispatch('online');
    assert.equal(ui.submit(), true);
    assert.equal(ui.button.disabled, true);
});

test('returning through browser history clears pending UI and its old timer', () => {
    const ui = accountLinkForm();
    ui.submit();

    ui.dispatch('pageshow', { persisted: true });

    assert.equal(ui.button.textContent, 'Send me a link');
    assert.equal(ui.button.disabled, false);
    assert.equal(ui.attributes['aria-disabled'], undefined);
    assert.equal(ui.attributes['aria-busy'], undefined);
    assert.equal(ui.status.textContent, '');
    assert.equal(ui.timers.size, 0);
    assert.equal(ui.submit(), false);
});

test('a non-restored pageshow does not unlock an active POST', () => {
    const ui = accountLinkForm();
    ui.submit();

    ui.dispatch('pageshow', { persisted: false });

    assert.equal(ui.submit(), true);
    assert.equal(ui.button.disabled, true);
    assert.equal(ui.timers.size, 1);
});

test('both native forms expose a live status and request confirmation offers delivery recovery', () => {
    for (const name of ['request', 'set-password']) {
        const markup = view(name);
        assert.match(markup, /<form method="POST"/);
        assert.match(markup, /data-pending-label=/);
        assert.match(markup, /role="status"[^>]*aria-live="polite"/);
    }
    // A mobile number goes on to the code page (R1.9), so this confirmation is for an email address only.
    assert.match(view('request'), /Check your email inbox and spam folder/);
    assert.match(view('request'), /If this email belongs to an account that can use a link/);
});
