const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const Module = require('node:module');
const React = require('react');
const { renderToStaticMarkup } = require('react-dom/server');
const ts = require('typescript');
const links = [];

const originalLoad = Module._load;
Module._load = function (name, parent, isMain) {
    if (name === 'lucide-react') return new Proxy({}, { get: () => () => null });
    if (name === '@inertiajs/react') {
        return {
            Head: () => null,
            Link: ({ children, ...props }) => {
                links.push(props);
                return React.createElement('a', { ...props, 'data-inertia-link': true }, children);
            },
            usePage: () => ({ url: '/install-app', props: {} }),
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
global.route = (name) =>
    ({
        'facilities.index': '/facilities',
        'donation-guide': '/donation-guide',
        'filament.donor.auth.login': '/donor/login',
        'account-link.request': '/account-link',
    })[name] ?? `/${name}`;

const InstallApp = require('../../resources/js/pages/install-app.tsx').default;
const install = renderToStaticMarkup(React.createElement(InstallApp));

for (const text of ['Aima Ormoc Donor App', 'App download unavailable']) {
    assert.ok(install.includes(text), `Page identity is missing: ${text}`);
}
for (const href of ['/facilities', '/donation-guide', '/donor/login', '/account-link']) {
    assert.match(install, new RegExp(`<a\\b[^>]*href="${href}"`), `A link to ${href} is offered as an alternative`);
}
for (const href of ['/donor/login', '/account-link']) {
    const { followBrowserLink } = require('../../resources/js/lib/browser-links.ts');
    assert.ok(links.some((link) => link.href === href && link.onClick === followBrowserLink), 'Non-Inertia pages keep full browser navigation');
}
assert.doesNotMatch(install, /<a[^>]+(?:download=|href="[^"]+\.apk)/, 'Unavailable app does not advertise a download');

console.log('install-app: ok');
