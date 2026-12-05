const assert = require('node:assert/strict');
const path = require('node:path');
const Module = require('node:module');
const React = require('react');
const { renderToStaticMarkup } = require('react-dom/server');
const ts = require('typescript');
const fs = require('node:fs');

const originalLoad = Module._load;
Module._load = function (name, parent, isMain) {
    if (name === 'lucide-react') return new Proxy({}, { get: () => () => null });
    if (name === '@inertiajs/react') {
        return {
            Head: () => null,
            Link: ({ children, ...props }) => React.createElement('a', props, children),
            usePage: () => ({ url: '/donation-guide', props: {} }),
        };
    }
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
global.route = (name) => (name === 'facilities.index' ? '/facilities' : `/${name}`);

const DonationGuidePage = require('../../resources/js/pages/donation-guide.tsx').default;
const html = renderToStaticMarkup(React.createElement(DonationGuidePage));
const text = html
    .replace(/<[^>]+>/g, ' ')
    .replace(/&amp;/g, '&')
    .replace(/\s+/g, ' ');

// Substantive checks only: the journey is grouped by visit phase, stations are
// not presented as donation locations, and the CTA reaches the public directory.
// Medical guidance wording and figures are not frozen.
assert.match(html, /<h1[^>]*>[\s\S]*?<\/h1>/, 'The guide keeps a level-one heading');
for (const phase of ['Before you arrive', 'At the blood bank', 'After your donation']) {
    assert.ok(text.includes(phase), `The journey groups steps by visit phase: ${phase}`);
}
assert.ok(text.includes('do not collect donations'), 'Blood stations are not presented as donation locations');
assert.match(html, /<a[^>]+href="\/facilities"[^>]*>Locate a Facility/, 'The facility CTA reaches the public directory');

console.log('donation-guide: ok');
