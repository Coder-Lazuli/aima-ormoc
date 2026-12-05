const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const Module = require('node:module');
const React = require('react');
const { renderToStaticMarkup } = require('react-dom/server');
const ts = require('typescript');
const { test } = require('node:test');

const originalLoad = Module._load;
Module._load = function (name, parent, isMain) {
    if (name === 'react') return { ...React, useState: (initial) => React.useState(initial === '' ? 'no-match' : initial) };
    if (name === '@/components/landing/PublicLayout') return ({ children }) => React.createElement('main', null, children);
    if (name === '@/components/landing/DirectoryHero') return () => null;
    if (name === 'lucide-react') return new Proxy({}, { get: (_, icon) => (props) => React.createElement('svg', { ...props, 'data-test-icon': icon }) });
    if (name === '@inertiajs/react') return { Link: ({ children, ...props }) => React.createElement('a', props, children) };
    if (name.startsWith('@/')) name = path.resolve(__dirname, '../../resources/js', name.slice(2));
    return originalLoad.call(this, name, parent, isMain);
};
for (const extension of ['.ts', '.tsx']) {
    require.extensions[extension] = (module, filename) => {
        const compiled = ts.transpileModule(fs.readFileSync(filename, 'utf8'), {
            compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.ReactJSX, esModuleInterop: true },
        });
        module._compile(compiled.outputText, filename);
    };
}
global.route = (name) => ({ 'facilities.index': '/facilities' }[name] ?? '/' + name);
const page = { data: [], total: 0, from: null, to: null, current_page: 1, last_page: 1, links: [] };
const cases = [
    ['facilities', { facilities: [] }, false],
    ['blood-drives', { drives: page, filters: { search: 'no-match', date: 'all', sort: 'soonest' } }, true],
    ['open-requests', { requests: page, facilities: [], filters: { search: 'no-match', type: 'all', facility: 'all', emergency: false, sort: 'oldest' } }, true],
];

for (const [name, props, hasAlternative] of cases) {
    test(`${name} presents a titled explanation with discoverable recovery actions`, () => {
        const Page = require(`../../resources/js/pages/${name}.tsx`).default;
        const html = renderToStaticMarkup(React.createElement(Page, props));
        const start = html.indexOf('data-slot="empty"');
        assert.notEqual(start, -1, 'renders the empty state');
        const empty = html.slice(start);

        const title = empty.match(/data-slot="empty-title"[^>]*>([^<]+)</);
        const description = empty.match(/data-slot="empty-description"[^>]*>([^<]+)</);
        assert.ok(title?.[1]?.trim(), 'empty state carries a title');
        assert.ok(description?.[1]?.trim(), 'empty state carries an explanation');
        assert.ok(
            empty.indexOf('data-slot="empty-title"') < empty.indexOf('data-slot="empty-description"'),
            'title precedes the explanation in the same header',
        );
        assert.match(empty, /data-slot="empty-icon"[^>]*>[\s\S]*?aria-hidden="true"/, 'decorative icon is hidden from assistive technology');

        const contentStart = empty.indexOf('data-slot="empty-content"');
        assert.notEqual(contentStart, -1, 'empty state carries recovery actions');
        const content = empty.slice(contentStart);
        const clear = content.match(/<button[^>]*>(?:(?!<\/button>)[\s\S])*Clear filters<\/button>/)?.[0];
        assert.ok(clear, 'offers a Clear filters recovery action');
        assert.match(clear, /type="button"/);
        assert.match(clear, /data-variant="secondary"/, 'reset action keeps secondary emphasis');
        if (hasAlternative) {
            const link = content.match(/<a[^>]*href="\/facilities"[^>]*>[\s\S]*?<\/a>/)?.[0];
            assert.ok(link, 'offers a link to discover blood banks');
            assert.match(link, /data-variant="outline"/, 'discovery link keeps outline emphasis');
            assert.match(link, /Find a blood bank/);
        }
    });
}
