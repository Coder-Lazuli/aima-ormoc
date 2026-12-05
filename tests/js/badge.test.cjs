const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const Module = require('node:module');
const { test } = require('node:test');
const React = require('react');
const { renderToStaticMarkup } = require('react-dom/server');
const ts = require('typescript');

const originalLoad = Module._load;
Module._load = function (name, parent, isMain) {
    if (name.startsWith('@/')) name = path.resolve(__dirname, '../../resources/js', name.slice(2));
    return originalLoad.call(this, name, parent, isMain);
};
for (const extension of ['.ts', '.tsx']) {
    require.extensions[extension] = (module, filename) => {
        const { outputText } = ts.transpileModule(fs.readFileSync(filename, 'utf8'), {
            compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.ReactJSX },
        });
        module._compile(outputText, filename);
    };
}

const { Badge } = require('../../resources/js/components/ui/badge.tsx');

for (const variant of ['success', 'info', 'warning']) {
    test(`renders ${variant} badges with semantic background, foreground and focus colors`, () => {
        const html = renderToStaticMarkup(React.createElement(Badge, { variant }, 'Status'));
        const classes = html.match(/class="([^"]+)"/)[1].split(' ');

        assert.match(html, new RegExp(`data-variant="${variant}"`));
        for (const expected of [`bg-${variant}`, `text-${variant}-foreground`, `focus-visible:ring-${variant}-foreground/20`]) {
            assert.ok(classes.includes(expected), `${variant} includes ${expected}`);
        }
        assert.ok(!classes.includes('bg-primary'));
    });
}

test('renders a translucent surface without fading its text', () => {
    const html = renderToStaticMarkup(React.createElement(Badge, { variant: 'translucent' }, 'Status'));
    const classes = html.match(/class="([^"]+)"/)[1].split(' ');

    for (const expected of ['bg-background/70', 'text-foreground', 'backdrop-blur-sm']) {
        assert.ok(classes.includes(expected), `translucent includes ${expected}`);
    }
    assert.ok(!classes.some((name) => name.startsWith('opacity-')));
});

test('the project variants render on slotted links', () => {
    for (const variant of ['success', 'info', 'warning', 'translucent']) {
        const html = renderToStaticMarkup(
            React.createElement(Badge, { variant, asChild: true },
                React.createElement('a', { href: '/status' }, 'Status')),
        );

        assert.match(html, /^<a /);
        assert.match(html, new RegExp(`data-variant="${variant}"`), `${variant} works on a slotted link`);
    }
});
