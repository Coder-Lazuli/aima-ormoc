const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const ts = require('typescript');
const { pathToFileURL } = require('node:url');

function checkPublicLinks(directory) {
    for (const entry of fs.readdirSync(directory, { withFileTypes: true })) {
        const filename = path.join(directory, entry.name);
        if (entry.isDirectory()) {
            checkPublicLinks(filename);
        } else if (filename.endsWith('.tsx')) {
            const source = ts.createSourceFile(filename, fs.readFileSync(filename, 'utf8'), ts.ScriptTarget.Latest, true, ts.ScriptKind.TSX);
            function visit(node) {
                if (ts.isJsxOpeningElement(node) || ts.isJsxSelfClosingElement(node)) {
                    assert.notEqual(node.tagName.getText(source), 'a', `${filename}: public JSX links use Inertia Link`);
                }
                ts.forEachChild(node, visit);
            }
            visit(source);
        }
    }
}

checkPublicLinks(path.resolve(__dirname, '../../resources/js/components/landing'));
checkPublicLinks(path.resolve(__dirname, '../../resources/js/pages'));

const calls = [];
class BrowserAnchor {
    constructor(href) { this.href = href; }
    getAttribute(name) { return name === 'href' ? this.href : null; }
    setAttribute(name, value) { if (name === 'href') this.href = value; }
}
const compiled = ts.transpileModule(fs.readFileSync(path.resolve(__dirname, '../../resources/js/lib/browser-links.ts'), 'utf8'), {
    compilerOptions: { module: ts.ModuleKind.CommonJS },
}).outputText;
const helperModule = { exports: {} };
vm.runInNewContext(compiled, {
    exports: helperModule.exports,
    module: helperModule,
    HTMLAnchorElement: BrowserAnchor,
    window: {
        open: (...args) => calls.push(['open', ...args]),
        location: { assign: (href) => calls.push(['assign', href]) },
    },
});
const { followBrowserLink, preserveBrowserHref } = helperModule.exports;

const React = require('react');
const { renderToStaticMarkup } = require('react-dom/server');
async function verifyInertiaContactLinks() {
    const { Link: InertiaLink } = await import(pathToFileURL(path.resolve(__dirname, '../../node_modules/@inertiajs/react/dist/index.esm.js')).href);
    for (const href of ['tel:+639171234567', 'mailto:bank@example.org']) {
        const rendered = renderToStaticMarkup(React.createElement(InertiaLink, { href }, 'Contact'));
        const anchor = new BrowserAnchor(rendered.match(/href="([^"]*)"/)[1]);
        const ref = preserveBrowserHref(href);
        ref(anchor);
        assert.equal(anchor.href, href, 'Original contact URI survives the installed Inertia Link transformation');
        ref(null);
    }
}

function click(href, target = null, extra = {}) {
    const event = {
        button: 0, defaultPrevented: false, altKey: false, ctrlKey: false, metaKey: false, shiftKey: false,
        currentTarget: { getAttribute: (name) => ({ href, target })[name] ?? null },
        preventDefault() { this.defaultPrevented = true; },
        ...extra,
    };
    followBrowserLink(event);
    return event;
}

for (const href of ['tel:+639171234567', 'mailto:bank@example.org', '/donor/login', '/account-link', '#part-a']) {
    calls.length = 0;
    assert.equal(click(href).defaultPrevented, true, `${href}: do not submit an Inertia request`);
    assert.deepEqual(calls, [['assign', href]], `${href}: preserve browser navigation`);
}
calls.length = 0;
assert.equal(click('https://www.google.com/maps/search/?api=1&query=Ormoc', '_blank').defaultPrevented, true);
assert.deepEqual(calls, [['open', 'https://www.google.com/maps/search/?api=1&query=Ormoc', '_blank', 'noopener,noreferrer']]);

for (const extra of [{ ctrlKey: true }, { metaKey: true }, { shiftKey: true }, { altKey: true }, { button: 1 }, { defaultPrevented: true }]) {
    calls.length = 0;
    const event = click('/donor/login', null, extra);
    assert.deepEqual(calls, [], 'Modified and already handled clicks retain their browser behavior');
    assert.equal(event.defaultPrevented, extra.defaultPrevented ?? false);
}
verifyInertiaContactLinks().then(() => console.log('public Link components and browser navigation: ok')).catch((error) => {
    console.error(error);
    process.exitCode = 1;
});
