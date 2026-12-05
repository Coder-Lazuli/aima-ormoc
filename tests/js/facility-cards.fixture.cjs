// Server-rendered FacilityCard fixtures covering the supported missing-data
// states (owner rule: the illustration fallback stays for facilities without a
// supplied photo). Invoked by facility-cards.browser.mjs via createRequire; not
// a test in itself.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const Module = require('node:module');
const React = require('react');
const { renderToStaticMarkup } = require('react-dom/server');
const ts = require('typescript');

const originalLoad = Module._load;
Module._load = function (name, parent, isMain) {
    if (name === 'lucide-react')
        return new Proxy({}, { get: (_, icon) => (props) => React.createElement('svg', { ...props, 'data-icon': icon }) });
    if (name === '@inertiajs/react')
        return { Link: ({ children, ...props }) => React.createElement('a', props, children) };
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
global.route = (name, params) =>
    name === 'facilities.show' ? `/facilities/${params.slug}` : `/${name}`;

const FacilityCard = require('../../resources/js/components/landing/FacilityCard.tsx').default;

const fixtureFacilities = [
    { slug: 'prc-ormoc-city', name: 'PRC Ormoc City', kind: 'Blood Bank', address: 'Rizal Street', maps_query: '11.1,124.6', hours_today: '8:00 AM – 5:00 PM', phone_number: '+639171234567' },
    { slug: 'gatchalian-medical-center', name: 'Gatchalian Medical Center', kind: 'Blood Bank', address: 'Mabini Street', maps_query: '11.2,124.7', hours_today: null, phone_number: null },
    { slug: 'no-photo-bank', name: 'No Photo Bank', kind: 'Blood Bank', address: null, maps_query: '', hours_today: null, phone_number: null },
    { slug: 'station-no-photo', name: 'Station Without Photo', kind: 'Blood Station', address: null, maps_query: 'Station Street', hours_today: null, phone_number: null },
];

const cards = renderToStaticMarkup(
    React.createElement('div', { className: 'grid gap-6' },
        fixtureFacilities.map((facility) => React.createElement(FacilityCard, { key: facility.slug, facility }))),
);
assert.ok(cards.includes('data-slot="card"'), 'The fixture renders cards');
module.exports = { cards };
