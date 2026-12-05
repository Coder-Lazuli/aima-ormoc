const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const FONT_HOST = /fonts\.(?:googleapis|gstatic|bunny)\./;

const walk = (dir) =>
    fs.readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
        const full = path.join(dir, entry.name);
        if (entry.isDirectory()) return walk(full);
        return [full];
    });
for (const file of walk(path.resolve(__dirname, '../../resources/js')).filter((f) => f.endsWith('.tsx'))) {
    assert.doesNotMatch(fs.readFileSync(file, 'utf8'), FONT_HOST, `${file} still requests a web font`);
}
for (const file of walk(path.resolve(__dirname, '../../resources/views')).filter((f) => f.endsWith('.blade.php'))) {
    assert.doesNotMatch(fs.readFileSync(file, 'utf8'), FONT_HOST, `${file} still requests a web font`);
}

const appCss = fs.readFileSync(path.resolve(__dirname, '../../resources/css/app.css'), 'utf8');
// Quote style is Prettier's business, not this test's.
assert.match(appCss, /@import ['"]@fontsource-variable\/inter['"]/, 'Inter must load from the public stylesheet entry');
assert.match(appCss, /@import ['"]@fontsource-variable\/instrument-sans['"]/, 'Instrument Sans must load from the public stylesheet entry');

// Section titles and page hero titles share one responsive scale, so the
// hierarchy cannot drift page by page again. Checked on the rendered output,
// order-independently, rather than pinned to one exact class string.
const Module = require('node:module');
Module._load = ((originalLoad) =>
    function (name, parent, isMain) {
        if (name.startsWith('@/')) name = path.resolve(__dirname, '../../resources/js', name.slice(2));
        return originalLoad.call(this, name, parent, isMain);
    })(Module._load);
const React = require('react');
const { renderToStaticMarkup } = require('react-dom/server');
const ts = require('typescript');
for (const extension of ['.ts', '.tsx']) {
    require.extensions[extension] = (module, filename) => {
        const compiled = ts.transpileModule(fs.readFileSync(filename, 'utf8'), {
            compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.ReactJSX, esModuleInterop: true },
        });
        module._compile(compiled.outputText, filename);
    };
}
const { PageTitle, SectionTitle } = require('../../resources/js/components/landing/Section.tsx');
const typographyTokens = (html) =>
    (html.match(/class="([^"]*)"/)?.[1] ?? '')
        .split(/\s+/)
        .filter((token) => /^(font-|text-|leading-|tracking-)/.test(token))
        .sort();
const titleHtml = renderToStaticMarkup(React.createElement(PageTitle, null, 'Title'));
const sectionHtml = renderToStaticMarkup(React.createElement(SectionTitle, null, 'Title'));
assert.match(titleHtml, /<h1[\s>]/, 'The page hero title renders a level-one heading');
assert.match(sectionHtml, /<h2[\s>]/, 'The section title renders a level-two heading');
assert.deepEqual(typographyTokens(titleHtml), typographyTokens(sectionHtml), 'Page and section titles share the responsive title scale');

console.log('public typography: ok');
