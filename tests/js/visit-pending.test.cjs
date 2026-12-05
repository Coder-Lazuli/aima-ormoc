const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const ts = require('typescript');
const { test } = require('node:test');

test('directory pending includes pagination and retries, ignores interrupted reads, and cleans up', () => {
    const handlers = new Map();
    const changes = [];
    let dispose;
    const module = { exports: {} };
    const compiled = ts.transpileModule(fs.readFileSync(path.resolve(__dirname, '../../resources/js/hooks/use-visit-pending.ts'), 'utf8'), {
        compilerOptions: { module: ts.ModuleKind.CommonJS },
    }).outputText;
    vm.runInNewContext(compiled, {
        module, exports: module.exports,
        require: (name) => name === 'react' ? {
            useState: (initial) => [initial, (value) => changes.push(value)],
            useEffect: (effect) => { dispose = effect(); },
        } : {
            router: { on: (event, handler) => { handlers.set(event, handler); return () => handlers.delete(event); } },
        },
    });
    assert.equal(module.exports.useVisitPending(), false);
    const pagination = { method: 'get', url: '/requests?page=2', prefetch: false };
    const retry = { method: 'get', url: '/requests?page=2', prefetch: false };
    handlers.get('start')({ detail: { visit: pagination } });
    assert.equal(changes.at(-1), true);
    handlers.get('start')({ detail: { visit: retry } });
    handlers.get('finish')({ detail: { visit: pagination } });
    assert.equal(changes.at(-1), true, 'An interrupted read cannot unlock the controls of its replacement');
    handlers.get('finish')({ detail: { visit: retry } });
    assert.equal(changes.at(-1), false);
    const before = changes.length;
    handlers.get('start')({ detail: { visit: { method: 'post' } } });
    handlers.get('start')({ detail: { visit: { method: 'get', prefetch: true } } });
    assert.equal(changes.length, before);
    dispose();
    assert.equal(handlers.size, 0);
});
