const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const Module = require('node:module');
const React = require('react');
const ts = require('typescript');
const { test } = require('node:test');

let state;
let cursor;
const states = new WeakMap();
const originalLoad = Module._load;
Module._load = function (name, parent, isMain) {
    if (name === 'react') return {
        ...React,
        useState(initial) {
            const index = cursor++;
            if (!(index in state)) state[index] = typeof initial === 'function' ? initial() : initial;
            const current = state;
            return [current[index], (next) => { current[index] = next; }];
        },
        useEffect() {},
    };
    if (name === '@inertiajs/react') return { Link: 'a' };
    if (name === 'lucide-react') return new Proxy({}, { get: () => () => null });
    if (name.startsWith('@/')) name = path.resolve(__dirname, '../../resources/js', name.slice(2));
    return originalLoad.call(this, name, parent, isMain);
};
for (const extension of ['.ts', '.tsx']) {
    require.extensions[extension] = (module, filename) => {
        const compiled = ts.transpileModule(fs.readFileSync(filename, 'utf8'), {
            compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.ReactJSX, esModuleInterop: true },
        });
        module._compile(compiled.outputText, filename);
    };
}
global.route = (name) => '/' + name;
function render(component, props) {
    if (!states.has(component)) states.set(component, []);
    state = states.get(component);
    cursor = 0;
    return component(props);
}
function find(element, match) {
    if (!element) return undefined;
    if (Array.isArray(element)) return element.map((item) => find(item, match)).find(Boolean);
    if (typeof element !== 'object') return undefined;
    return match(element) ? element : find(element.props?.children, match);
}

test('a failed facility photograph falls back honestly and a different source can load', () => {
    const FacilityCard = require('../../resources/js/components/landing/FacilityCard.tsx').default;
    const facility = { slug: 'prc-ormoc-city', name: 'Test blood bank', kind: 'Blood Bank', maps_query: '', address: null, phone_number: null, hours_today: null };
    const image = () => find(render(FacilityCard, { facility }), (node) => node.type === 'img');
    const original = image();
    assert.equal(original.props.alt, 'Test blood bank exterior');
    assert.equal(original.props.loading, 'lazy');
    assert.equal(original.props.width / original.props.height, 2.5);
    assert.equal(typeof original.props.onError, 'function', 'A failed request needs a fallback, even when a photo was configured');
    original.props.onError();
    const fallback = image();
    assert.equal(fallback.props.src, '/images/landing/blood-bank-placeholder.svg');
    assert.equal(fallback.props.alt, '', 'Do not describe an illustration as the real facility exterior');
    facility.slug = 'gatchalian-medical-center';
    const next = image();
    assert.notEqual(next.props.src, fallback.props.src, 'A failure for one source does not disable other facility photos');
});

test('a failed host logo falls back to the server initials and a replacement logo can load', () => {
    const { BloodDriveGrid } = require('../../resources/js/components/landing/BloodDrives.tsx');
    const drive = { id: 1, venue_name: 'Test venue', host_name: 'Test host', host_slug: 'unknown', host_logo_url: '/missing-logo.png', host_initials: 'TH', starts_at: '2027-01-01T08:00:00+08:00', ends_at: '2027-01-01T12:00:00+08:00', complete_address: 'Test street', phase: 'Upcoming', maps_query: '' };
    const grid = () => render(BloodDriveGrid, { drives: [drive] });
    const hostMark = () => find(grid(), (node) => typeof node.type === 'function' && node.props?.initials === drive.host_initials);
    assert.ok(hostMark(), 'The drive card renders a host mark');
    const mark = () => render(hostMark().type, hostMark().props);
    assert.equal(mark().type, 'img', 'The uploaded logo is rendered first');
    assert.equal(mark().props.src, '/missing-logo.png');
    assert.equal(mark().props.alt, '', 'The decorative logo is hidden from assistive technology');
    assert.equal(typeof mark().props.onError, 'function', 'A failed request needs a fallback, even when a logo was uploaded');
    mark().props.onError();
    const fallback = mark();
    assert.equal(fallback.type, 'span', 'The failed logo is replaced by the initials tile');
    assert.equal(fallback.props.children, 'TH', 'The server initials render after a failure');
    drive.host_logo_url = '/replacement-logo.png';
    assert.equal(mark().props.src, '/replacement-logo.png', 'A replacement logo can load after a failure');
});

test('a facility card draws the facility\'s own mark, with the initials when it has no logo (B99)', () => {
    const FacilityCard = require('../../resources/js/components/landing/FacilityCard.tsx').default;
    const facility = { slug: 'new-facility', name: 'New blood bank', logo_url: '/storage/bsf/logos/new.png', initials: 'NB', kind: 'Blood Bank', maps_query: '', address: null, phone_number: null, hours_today: null };
    const mark = find(render(FacilityCard, { facility }), (node) => typeof node.type === 'function' && node.props?.initials === 'NB');
    assert.ok(mark, 'The card renders the facility mark, also for a facility with no exterior photo');
    assert.equal(mark.props.logoUrl, '/storage/bsf/logos/new.png');
    const FacilityMark = mark.type;
    const drawn = () => render(FacilityMark, mark.props);
    assert.equal(drawn().type, 'img');
    drawn().props.onError();
    assert.equal(drawn().type, 'span', 'A logo that will not load leaves the initials, not a broken image');
    assert.equal(drawn().props.children, 'NB');
    assert.equal(render(FacilityMark, { logoUrl: null, initials: 'NB' }).type, 'span');
    assert.equal(render(FacilityMark, { logoUrl: '', initials: 'NB' }).type, 'span', 'An empty logo URL is no logo');
});
