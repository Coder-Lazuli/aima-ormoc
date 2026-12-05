const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const Module = require('node:module');
const React = require('react');
const { renderToStaticMarkup } = require('react-dom/server');
const ts = require('typescript');

const originalLoad = Module._load;
Module._load = function (name, parent, isMain) {
    if (name === 'lucide-react') return new Proxy({}, { get: () => () => null });
    if (name === '@inertiajs/react') {
        return {
            Head: () => null,
            Link: ({ children, ...props }) => React.createElement('a', props, children),
            usePage: () => ({ url: '/about-us', props: {} }),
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
global.route = (name) => `/${name}`;

const AboutUsPage = require('../../resources/js/pages/about-us.tsx').default;
const html = renderToStaticMarkup(React.createElement(AboutUsPage));

// Required attribution: the capstone team and the platform are identified, but
// incidental editorial wording and headings are not frozen.
for (const text of [
    'About Aima Ormoc',
    'civic blood management and donor tracking platform',
    'The research team',
    'Casera, Bernard Glenn',
    'Morallos, Clyde Emmanuel',
    'Tupaz, Wendel',
]) {
    assert.ok(html.includes(text), `About page content is missing: ${text}`);
}

console.log('about-us: ok');
