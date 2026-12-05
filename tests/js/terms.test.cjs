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
    if (name === '@inertiajs/react')
        return {
            Head: () => null,
            Link: ({ children, ...props }) => React.createElement('a', props, children),
            usePage: () => ({ url: '/terms', props: {} }),
        };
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
global.route = (name) =>
    ({
        home: '/',
        'facilities.index': '/facilities',
        contact: '/contact',
        'install-app': '/install-app',
        'donation-guide': '/donation-guide',
        'filament.donor.auth.login': '/donor/login',
        'account-link.request': '/account-link',
    })[name] ?? `/${name}`;

// Captured from the running server before migration, using TermsDocument's real output.
const baseline = require('./fixtures/terms-server-output.json');
const TermsPage = require('../../resources/js/pages/terms.tsx').default;

const html = renderToStaticMarkup(React.createElement(TermsPage, baseline));

const document = html.match(/<article\b[^>]*aria-label="Terms document"[^>]*>([\s\S]*?)<\/article>/);
assert.ok(document, 'Render the legal document as an identified reading region');
assert.equal(document[1], baseline.termsHtml, 'Inject the complete server document byte for byte');
const canonical = fs.readFileSync(path.resolve(__dirname, '../../docs/official/terms-and-conditions.md'), 'utf8');
const effective = canonical.match(/\*\*Effective date:\*\*\s*([A-Za-z]+ \d{1,2}, \d{4})/)?.[1];
const version = canonical.match(/\*\*Version:\*\*\s*([\d.]+)/)?.[1];
assert.ok(effective && version, 'The canonical terms document declares its effective date and version');
assert.ok(html.includes(effective), 'The published page carries the canonical effective date');
assert.ok(html.includes(`Version ${version}`), 'The published page carries the canonical version');
assert.ok(html.includes('Operated by Aima Ormoc'), 'The published page carries the canonical operator');
for (const section of baseline.sections) {
    assert.ok(html.includes(`href="#${section.slug}"`), `Keep the shortcut to ${section.title}`);
}
console.log('terms on Tailwind: ok; server document byte-identical');
