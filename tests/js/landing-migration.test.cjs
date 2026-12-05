const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const Module = require('node:module');
const React = require('react');
const { renderToStaticMarkup } = require('react-dom/server');
const ts = require('typescript');

// Exact class selectors captured from landing.css before its deletion. No prefix
// matching: registry data-slot names and valid Tailwind utilities remain allowed.
const legacy = new Set(require('./fixtures/landing-legacy-tokens.json'));
const project = path.resolve(__dirname, '../..');

function sourceViolations(filename, source) {
    const tree = ts.createSourceFile(filename, source, ts.ScriptTarget.Latest, true, ts.ScriptKind.TSX);
    const declarations = new Map();
    const findings = new Set();
    const walk = (node, visit) => {
        visit(node);
        ts.forEachChild(node, (child) => walk(child, visit));
    };
    walk(tree, (node) => {
        if (ts.isVariableDeclaration(node) && ts.isIdentifier(node.name) && node.initializer) {
            declarations.set(node.name.text, node.initializer);
        }
    });
    const inspect = (expression, seen = new Set()) => {
        if (!expression || seen.has(expression)) return;
        seen.add(expression);
        if (ts.isStringLiteralLike(expression) || ts.isTemplateHead(expression) || ts.isTemplateMiddle(expression) || ts.isTemplateTail(expression)) {
            for (const token of expression.text.split(/\s+/)) {
                if (legacy.has(token)) findings.add(`${filename}: legacy class "${token}"`);
            }
        }
        if (ts.isIdentifier(expression)) inspect(declarations.get(expression.text), seen);
        ts.forEachChild(expression, (child) => inspect(child, seen));
    };
    walk(tree, (node) => {
        if (ts.isJsxAttribute(node) && ['className', 'class'].includes(node.name.text)) inspect(node.initializer);
        if (ts.isPropertyAssignment(node) && node.name.getText(tree) === 'className') inspect(node.initializer);
        if (ts.isCallExpression(node)) {
            const callee = node.expression.getText(tree);
            if (['cn', 'cva', 'clsx', 'classNames'].includes(callee) || /\.classList\.(add|remove|toggle|replace)$/.test(callee)) {
                node.arguments.forEach((argument) => inspect(argument));
            }
        }
        const moduleSpecifier =
            ts.isImportDeclaration(node) || ts.isExportDeclaration(node)
                ? node.moduleSpecifier
                : ts.isCallExpression(node) && (node.expression.kind === ts.SyntaxKind.ImportKeyword || node.expression.getText(tree) === 'require')
                  ? node.arguments[0]
                  : undefined;
        if (moduleSpecifier && ts.isStringLiteralLike(moduleSpecifier) && /(?:^|\/)landing\.css$/.test(moduleSpecifier.text)) {
            findings.add(`${filename}: forbidden stylesheet import "${moduleSpecifier.text}"`);
        }
    });
    return [...findings];
}

// Mutation checks exercise the guard without changing application files.
for (const source of [
    '<div className="page-hero" />',
    '<div className={active ? "hero-clean" : "section-pad"} />',
    'const styles = "terms-doc"; const view = <div className={styles} />;',
    'const view = <div className={`section-title ${active ? "is-active" : ""}`} />;',
    'const styles = cva("button", { variants: { active: { yes: "button--primary" } } });',
    'heading.classList.add("terms-doc__heading");',
    'const props = { className: "page-hero__inner" };',
]) {
    const violations = sourceViolations('regression.tsx', source);
    assert.ok(violations.length, `Guard must reject a legacy class in ${source}`);
    assert.ok(
        violations.every((message) => message.includes('regression.tsx: legacy class "')),
        'Identify the file and exact class',
    );
}
for (const source of ['import "../css/landing.css";', 'import("../css/landing.css");', 'require("../css/landing.css");']) {
    assert.match(sourceViolations('app.tsx', source).join('\n'), /app\.tsx: forbidden stylesheet import/, 'Reject re-importing landing.css');
}
assert.deepEqual(
    sourceViolations(
        'allowed.tsx',
        `
    // The page-hero and landing.css are retired.
    const copy = "button";
    const tag = "button";
    const view = <div className="container bg-card text-primary hover:bg-primary/90" data-slot="button">page-hero</div>;
`,
    ),
    [],
    'Ignore comments, prose, slot attributes and legitimate Tailwind utilities',
);

function tsxFiles(directory) {
    return fs.readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
        const filename = path.join(directory, entry.name);
        return entry.isDirectory() ? tsxFiles(filename) : filename.endsWith('.tsx') ? [filename] : [];
    });
}
const files = tsxFiles(path.join(project, 'resources/js'));
const violations = files.flatMap((filename) => sourceViolations(path.relative(project, filename), fs.readFileSync(filename, 'utf8')));
assert.deepEqual(violations, [], `Legacy landing styles returned:\n${violations.join('\n')}`);
assert.ok(!fs.existsSync(path.join(project, 'resources/css/landing.css')), 'resources/css/landing.css must stay deleted');

const originalLoad = Module._load;
Module._load = function (name, parent, isMain) {
    if (name === 'lucide-react') return new Proxy({}, { get: () => () => null });
    if (name === '@inertiajs/react')
        return {
            Head: () => null,
            Link: ({ children, ...props }) => React.createElement('a', props, children),
            usePage: () => ({ url: '/', props: {} }),
        };
    if (name.startsWith('@/')) name = path.join(project, 'resources/js', name.slice(2));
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
global.route = (name, params) =>
    name === 'facilities.show'
        ? `/facilities/${typeof params === 'string' ? params : params.slug}`
        : ({ home: '/', 'facilities.index': '/facilities', 'install-app': '/install-app', 'donation-guide': '/donation-guide' }[
              name
          ] ?? `/${name}`);

const pages = [
    ['welcome', { facilities: [], drives: [], openRequests: [] }],
    ['facilities', { facilities: [] }],
    [
        'facility-detail',
        {
            facility: {
                slug: 'listed-bank',
                name: 'Listed Bank',
                kind: 'Blood Bank',
                address: null,
                maps_query: 'Ormoc',
                work_days_and_hrs: [],
                donation_days_and_hrs: [],
                contacts: [],
                scarcity_groups: [],
            },
        },
    ],
    ['faq', {}],
    ['terms', require('./fixtures/terms-server-output.json')],
    ['about-us', {}],
    [
        'request-progress',
        {
            request: { reference: 'published-reference', status: 'Pending', donations_needed: 2, donations_ongoing: 1, units_ready: 0 },
            qr: '<svg></svg>',
            details: null,
            donationSites: [],
        },
    ],
    ['donation-guide', {}],
    ['install-app', {}],
];
for (const [page, props] of pages) {
    const Page = require(path.join(project, 'resources/js/pages', `${page}.tsx`)).default;
    const html = renderToStaticMarkup(React.createElement(Page, props));
    const renderedTokens = [...html.matchAll(/\bclass="([^"]*)"/g)].flatMap(([, classes]) => classes.split(/\s+/));
    assert.deepEqual(
        renderedTokens.filter((token) => legacy.has(token)),
        [],
        `${page}: rendered legacy landing classes`,
    );
}
console.log(`landing migration: ${files.length} TSX files and ${pages.length} public pages contain no legacy classes; stylesheet remains deleted`);
