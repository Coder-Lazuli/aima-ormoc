const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const Module = require('node:module');
const React = require('react');
const { renderToStaticMarkup } = require('react-dom/server');
const ts = require('typescript');

const originalLoad = Module._load;
Module._load = function (name, parent, isMain) {
    if (name === 'lucide-react') {
        return new Proxy({}, { get: () => (props) => React.createElement('svg', props) });
    }
    if (name === '@inertiajs/react') {
        return {
            Head: () => null,
            Link: ({ children, ...props }) => React.createElement('a', props, children),
            usePage: () => ({ url: '/facilities', props: {} }),
        };
    }
    if (name.startsWith('@/')) name = path.resolve(__dirname, '../../resources/js', name.slice(2));
    return originalLoad.call(this, name, parent, isMain);
};
for (const extension of ['.ts', '.tsx']) {
    require.extensions[extension] = (module, filename) => {
        const { outputText } = ts.transpileModule(fs.readFileSync(filename, 'utf8'), {
            compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.ReactJSX, esModuleInterop: true },
        });
        module._compile(outputText, filename);
    };
}
global.route = (name, params) => name === 'facilities.show' ? `/facilities/${params.slug}` : `/${name}`;

const { default: FacilitiesPage, filterFacilities } = require('../../resources/js/pages/facilities.tsx');
const facilities = [
    { slug: 'bank', name: 'Ormoc Blood Bank', kind: 'Blood Bank', address: 'Rizal Street' },
    { slug: 'station', name: 'Medical Center', kind: 'Blood Station', address: 'Mabini Street' },
    { slug: 'missing', name: 'Another Blood Bank', kind: 'Blood Bank', address: null },
];

assert.equal(filterFacilities(facilities, '', 'ALL').length, 3);
assert.deepEqual(filterFacilities(facilities, 'ORMOC', 'Blood Bank').map(({ slug }) => slug), ['bank']);
assert.deepEqual(filterFacilities(facilities, 'mabini', 'ALL').map(({ slug }) => slug), ['station']);
assert.equal(filterFacilities(facilities, 'ormoc', 'Blood Station').length, 0);
assert.equal(filterFacilities(facilities, 'missing address', 'ALL').length, 0);

const html = renderToStaticMarkup(React.createElement(FacilitiesPage, { facilities }));
assert.match(html, /<h1[^>]*>Blood service facilities<\/h1>/);
assert.ok(html.includes('src="/images/landing/lab-storage.png"'));
assert.ok(html.includes('role="search"') && html.includes('aria-label="Search blood donation facilities"'));
assert.match(html, /<button[^>]*type="submit"[^>]*>Search<\/button>/);
assert.ok(html.includes('aria-label="Filter by facility type"'));
for (const label of ['All Facilities', 'Blood Banks', 'Blood Stations']) assert.ok(html.includes(`>${label}</button>`));
assert.ok(html.includes('aria-checked="true"'));
assert.ok(!html.includes('data-slot="popover-trigger"'), 'Facility filters are directly available');
assert.match(html, /role="status"[^>]*>Showing 3 of 3 active facilities in Ormoc/);
assert.equal((html.match(/data-slot="card"/g) ?? []).length, 3);
assert.ok(html.includes('Does not collect donations') && html.includes('Donation hours today'));
for (const { slug } of facilities) assert.ok(html.includes(`href="/facilities/${slug}"`));
assert.ok(html.includes('role="note"') && html.includes('How to get a Donor Account'));

const empty = renderToStaticMarkup(React.createElement(FacilitiesPage, { facilities: [] }));
assert.ok(empty.includes('data-slot="empty"') && empty.includes('No facilities found'));
assert.ok(empty.includes('when available') && !empty.includes('Try adjusting your search'));
assert.match(empty, /role="status"[^>]*>Showing 0 of 0 active facilities in Ormoc/);
console.log('Facility directory: shared hero, accessible toolbar, search/type filtering, cards and empty state pass');
