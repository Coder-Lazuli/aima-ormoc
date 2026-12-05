const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const ts = require('typescript');
const { test } = require('node:test');

function navigation() {
    const handlers = new Map();
    const browserHandlers = new Map();
    const timers = new Map();
    const requests = [];
    let timerId = 0;
    let state;
    const emit = (type, detail = {}) => {
        const event = { detail, prevented: false, preventDefault() { this.prevented = true; } };
        for (const handler of handlers.get(type) ?? []) handler(event);
        return event;
    };
    const router = {
        on(type, handler) {
            const listeners = handlers.get(type) ?? new Set();
            listeners.add(handler);
            handlers.set(type, listeners);
            return () => listeners.delete(handler);
        },
        get: (...args) => requests.push(args),
        cancel: () => {},
    };
    const navigator = { onLine: true };
    const window = {
        addEventListener: (type, handler) => browserHandlers.set(type, handler),
        removeEventListener: (type) => browserHandlers.delete(type),
    };
    const module = { exports: {} };
    const filename = path.resolve(__dirname, '../../resources/js/lib/public-navigation-feedback.ts');
    const compiled = ts.transpileModule(fs.readFileSync(filename, 'utf8'), {
        compilerOptions: { module: ts.ModuleKind.CommonJS },
    }).outputText;
    vm.runInNewContext(compiled, {
        module, exports: module.exports,
        require: (name) => { assert.equal(name, '@inertiajs/react'); return { router }; },
        window, navigator,
        setTimeout: (callback, ms) => { const id = ++timerId; timers.set(id, { callback, ms }); return id; },
        clearTimeout: (id) => timers.delete(id),
    });
    const controller = module.exports.watchPublicNavigation((next) => { state = next; });
    return {
        controller, emit, requests, timers, handlers, browserHandlers,
        state: () => state,
        wait: () => { for (const [id, { callback }] of [...timers]) { timers.delete(id); callback(); } },
        connection: (online) => { navigator.onLine = online; browserHandlers.get(online ? 'online' : 'offline')?.(); },
    };
}

const visit = (pathname = '/requests?page=2', method = 'get') => ({
    url: new URL(pathname, 'https://example.test'), method, data: {}, prefetch: false,
});

test('a read shows pending then prolonged-wait feedback and settles cleanly', () => {
    const n = navigation();
    const current = visit();
    n.emit('start', { visit: current });
    assert.equal(n.state().pending, true);
    assert.equal(n.state().slow, false);
    assert.ok([...n.timers.values()].some((timer) => timer.ms > 0), 'A delayed-feedback timer is scheduled');
    n.wait();
    assert.equal(n.state().slow, true);
    n.emit('finish', { visit: current });
    assert.equal(n.state().pending, false);
    assert.equal(n.state().slow, false);
    assert.equal(n.timers.size, 0);
});

test('an interrupted visit cannot finish the newer visit or leave a wait timer behind', () => {
    const n = navigation();
    const old = visit('/requests?page=2');
    const current = visit('/requests?page=3');
    n.emit('start', { visit: old });
    n.emit('start', { visit: current });
    n.emit('finish', { visit: old });
    assert.equal(n.state().pending, true);
    assert.equal(n.timers.size, 1);
    n.emit('finish', { visit: current });
    assert.equal(n.state().pending, false);
    n.wait();
    assert.equal(n.state().slow, false);
});

test('a network exception keeps a retryable read with its exact query', () => {
    const n = navigation();
    const current = visit('/requests?search=Ormoc&type=O%2B&page=2');
    n.emit('start', { visit: current });
    assert.equal(n.emit('exception', { exception: new Error('private diagnostic') }).prevented, true);
    n.emit('finish', { visit: current });
    assert.equal(n.state().pending, false);
    assert.equal(n.state().notice.canRetry, true);
    assert.doesNotMatch(n.state().notice.description, /private diagnostic/);
    n.controller.retry();
    assert.equal(n.requests.length, 1);
    assert.equal(n.requests[0][0].href, current.url.href);
    assert.equal(n.requests[0][2].preserveState, true);
    assert.equal(n.requests[0][2].preserveScroll, true);
});

test('HTTP errors explain their cause without exposing the server response', () => {
    for (const [status, text, retry] of [
        [404, /unavailable|find|found/i, false],
        [403, /access|open/i, false],
        [429, /many|wait|requests/i, true],
        [500, /server|side|load/i, true],
        [503, /unavailable|service/i, true],
        [200, /response|load/i, true],
    ]) {
        const n = navigation();
        const current = visit();
        n.emit('start', { visit: current });
        const event = n.emit('invalid', { response: { status, data: '<html>private stack trace</html>' } });
        assert.equal(event.prevented, true);
        n.emit('finish', { visit: current });
        assert.match(n.state().notice.title + n.state().notice.description, text);
        assert.equal(n.state().notice.canRetry, retry);
        assert.doesNotMatch(n.state().notice.description, /private stack trace/);
        n.controller.retry();
        assert.equal(n.requests.length, Number(retry));
        if (!retry) {
            n.connection(false);
            n.connection(true);
            n.controller.retry();
            assert.equal(n.requests.length, 0, `Reconnection cannot retry a ${status} response`);
        }
    }
});

test('validation errors guide corrections instead of repeating the invalid request', () => {
    const n = navigation();
    const current = visit('/blood-drives?search=invalid');
    n.emit('start', { visit: current });
    n.emit('navigate', { page: { props: { errors: { search: 'The search field must not be greater than 120 characters.' } } } });
    n.emit('error', { errors: { search: 'The search field must not be greater than 120 characters.' } });
    n.emit('finish', { visit: current });
    assert.match(n.state().notice.description, /120 characters/);
    assert.equal(n.state().notice.canRetry, false);
    n.controller.retry();
    assert.equal(n.requests.length, 0);
    n.connection(false);
    n.connection(true);
    n.controller.retry();
    assert.equal(n.requests.length, 0, 'Reconnection must not make an invalid search retryable');
});

test('offline feedback preserves a failed read and reconnection requires explicit retry', () => {
    const n = navigation();
    const current = visit();
    n.emit('start', { visit: current });
    n.connection(false);
    assert.match(n.state().notice.title, /offline/i);
    n.controller.retry();
    assert.equal(n.requests.length, 0);
    n.connection(true);
    assert.equal(n.requests.length, 0);
    assert.equal(n.state().notice.canRetry, true);
    assert.equal(n.state().notice.isError, false, 'Restored connectivity is informational, not a failure');
    n.controller.retry();
    assert.equal(n.requests.length, 1);
});

test('writes and prefetch failures are left to their own forms and handlers', () => {
    const n = navigation();
    n.emit('start', { visit: visit('/account-link', 'post') });
    assert.equal(n.emit('exception').prevented, false);
    assert.equal(n.emit('invalid', { response: { status: 500 } }).prevented, false);
    n.controller.retry();
    assert.equal(n.requests.length, 0);
    n.emit('start', { visit: { ...visit(), prefetch: true } });
    assert.equal(n.emit('exception').prevented, false);
    assert.equal(n.timers.size, 0);
});

test('leaving the shell removes all listeners and timers', () => {
    const n = navigation();
    n.emit('start', { visit: visit() });
    n.controller.dispose();
    assert.equal(n.timers.size, 0);
    assert.equal(n.browserHandlers.size, 0);
    assert.equal([...n.handlers.values()].every((listeners) => listeners.size === 0), true);
});
