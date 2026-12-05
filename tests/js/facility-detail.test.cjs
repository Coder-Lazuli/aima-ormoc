const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const Module = require('node:module');
const React = require('react');
const { renderToStaticMarkup } = require('react-dom/server');
const ts = require('typescript');

const originalLoad = Module._load;
Module._load = function (name, parent, isMain) {
    if (name === 'lucide-react') return new Proxy({}, { get: () => (props) => React.createElement('svg', props) });
    if (name === '@inertiajs/react') return {
        Head: () => null,
        Link: ({ children, ...props }) => React.createElement('a', props, children),
        usePage: () => ({ url: '/facilities/prc-ormoc-city', props: {} }),
    };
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
global.route = (name) => ({ 'facilities.index': '/facilities', 'donation-guide': '/donation-guide' }[name] ?? `/${name}`);

const FacilityDetail = require('../../resources/js/pages/facility-detail.tsx').default;
/** One component of a blood type's card, as the server sends it (B188). */
const line = (component, text, critical, units = Number(text.match(/\d+/)?.[0] ?? 0)) => ({ component, units, text, critical, alert: critical });
const facility = {
    slug: 'prc-ormoc-city', name: 'Philippine Red Cross Ormoc', kind: 'Blood Bank', address: 'Rizal Street, Ormoc City',
    maps_query: '11.0059,124.6075',
    work_days_and_hrs: [{ day: 'Monday', is_24h: true, open: null, close: null }],
    donation_days_and_hrs: [{ day: 'Monday', is_24h: false, open: '08:00:00', close: '17:30:00' }],
    contacts: [{ kind: 'PHONE_NUMBER', value: '+63 912 345 6789' }, { kind: 'EMAIL', value: 'donate@example.test' }],
    scarcity_groups: [
        { blood_type: 'AB-', critical: false, components: [line('Plasma', '12 units available', false)] },
        { blood_type: 'O+', critical: true, components: [line('Whole blood', 'Critical low supply — 0 units left', true), line('Platelets', '3 units available', false)] },
    ],
};
const render = (overrides = {}) => renderToStaticMarkup(React.createElement(FacilityDetail, { facility: { ...facility, ...overrides } }));
const html = render();
const main = html.match(/<main\b[^>]*>([\s\S]*?)<\/main>/)[1];
assert.doesNotMatch(main, /<iframe[\s>]/, 'The facility page embeds no map');
assert.doesNotMatch(main, /google\.com\/maps\/embed/, 'The facility page links out to maps instead of embedding one');

assert.match(main, /src="\/images\/facilities\/prc-ormoc-city.png"[^>]*alt="Philippine Red Cross Ormoc exterior"/);
assert.match(main, /<h1[^>]*>Philippine Red Cross Ormoc<\/h1>/);
const banner = main.match(/<section\b[^>]*aria-labelledby="facility-name"[^>]*>([\s\S]*?)<\/section>/)?.[1];
assert.ok(banner?.includes('Philippine Red Cross Ormoc') && banner.includes('/images/facilities/prc-ormoc-city.png'), 'Combine the facility identity and photo in one banner');
assert.match(banner, /aria-hidden="true"[^>]*class="[^"]*bg-linear-to-r/, 'Use the reference banner’s horizontal contrast overlay');
assert.ok(banner.indexOf('data-slot="badge"') < banner.indexOf('<h1'), 'The facility kind badge leads the banner identity');
assert.match(banner, /data-slot="badge"[^>]*data-variant="info"[^>]*>Blood Bank<\/span>/, 'Facility identity uses the shared info variant');
assert.ok(banner.indexOf('<h1') < banner.indexOf('Rizal Street, Ormoc City'), 'The address follows the facility name');
assert.ok(
    banner.includes('href="tel:+63 912 345 6789"') && banner.includes('href="mailto:donate@example.test"'),
    'Phone and email are reachable from the banner',
);
assert.ok(!banner.includes('All facilities') && !banner.includes('Plan your visit'), 'The banner holds only the requested identity details');
assert.match(
    banner,
    /<a[^>]*href="https:\/\/www\.google\.com\/maps\/search\/\?api=1&amp;query=11\.0059%2C124\.6075"[^>]*>Rizal Street, Ormoc City/,
    'The banner address links to directions',
);
assert.ok(!main.includes('Location and contact'), 'The location and contact section is removed');
assert.ok(main.indexOf('Donation needs') < main.indexOf('Plan your visit'), 'Needs precede visit guidance');
assert.ok(main.indexOf('Whole blood') < main.indexOf('Plasma'), 'Critical blood types are shown first');
const needs = main.match(/<section\b[^>]*aria-labelledby="donation-needs-title"[^>]*>([\s\S]*?)<\/section>/)[1];
assert.match(needs, /<h3[^>]*>O\+<\/h3>/, 'Blood type leads the card hierarchy');
assert.ok(needs.includes('Whole blood') && needs.includes('Platelets') && needs.includes('Plasma'), 'Component names remain visible');
assert.equal((needs.match(/<h3/g) ?? []).length, 2, 'A blood type is one card, however many components it has');
assert.ok(needs.indexOf('Whole blood') < needs.indexOf('Platelets'), 'A card lists its critical component before its stock');
assert.ok(needs.includes('2 blood types') && needs.includes('1 critical'), 'Summarize the blood types and the critical ones separately');
assert.ok(!needs.includes('View all blood types'), 'Short lists show every card without a disclosure');
// B188: a component is one compact row, "[icon] Whole blood — 0 units": a critical one starts with an icon-only red badge.
assert.match(needs, /<span[^>]*data-slot="badge"[^>]*data-variant="destructive"[^>]*aria-hidden="true"[^>]*><svg[^>]*><\/svg><\/span><span[^>]*>(?:<!-- -->)?Whole blood<\/span><span[^>]*class="[^"]*font-semibold[^"]*"[^>]*>— 0 units<\/span>/, 'A critical component is an icon-only badge, its name and its strong units on one row');
assert.match(needs, /Platelets<\/span><span[^>]*class="[^"]*text-muted-foreground[^"]*"[^>]*>— 3 units<\/span>/, 'Stock is the muted units, with no badge');
const rows = needs.split('<li class="flex min-w-0 flex-wrap').slice(1).map((row) => row.slice(0, row.indexOf('</li>')));
const rowFor = (name) => rows.find((row) => row.includes(`>${name}</span>`));
assert.equal(rows.length, 3, 'Every component is one row');
assert.ok(!rowFor('Platelets').includes('data-slot="badge"') && !rowFor('Platelets').includes('<svg'), 'A stock line has no badge or icon');
assert.ok(rowFor('Whole blood').includes('data-slot="badge"') && rowFor('Whole blood').includes('<svg'), 'A critical line has the icon badge');
assert.ok(!rowFor('Whole blood').includes('data-icon="inline-start"') && /data-slot="badge"[^>]*class="[^"]*\bp-0\b/.test(rowFor('Whole blood')), 'A lone icon takes no leading-icon padding, so it sits centred in its badge');
assert.ok(!/>Critical<\/span><\/li>/.test(rowFor('Whole blood') + '</li>'), 'The line badge carries no text: the icon stands for Critical');
assert.ok(rowFor('Whole blood').indexOf('data-slot="badge"') < rowFor('Whole blood').indexOf('Whole blood</span>'), 'The icon comes before the component');
assert.ok(rowFor('Platelets').includes('aria-hidden="true" class="size-5') || rowFor('Platelets').includes('size-5'), 'A stock row keeps the icon\'s place, so the names line up');
assert.ok(needs.includes('Whole blood: Critical low supply — 0 units left') && needs.includes('Plasma: 12 units available'), 'A screen reader hears each component with the server\'s full wording');
assert.ok(!/aria-hidden="true"[^>]*>[^<]*Critical low supply/.test(needs), 'The visible row does not repeat the sentence');
assert.ok(!needs.includes('Supply can change') && !needs.includes('This is not a reservation'), 'Omit the removed footer');

const many = render({ scarcity_groups: [
    { blood_type: 'AB-', critical: false, components: [line('Plasma', '12 units available', false)] },
    { blood_type: 'O+', critical: true, components: [line('Whole blood', 'Critical low supply — 0 units left', true)] },
    { blood_type: 'A+', critical: true, components: [line('Red blood cells', 'Critical low supply — 1 unit left', true)] },
    { blood_type: 'B-', critical: true, components: [line('Platelets', 'Critical low supply — 2 units left', true)] },
    { blood_type: 'AB+', critical: true, components: [line('Whole blood', 'Critical low supply — 0 units left', true)] },
    { blood_type: 'O-', critical: false, components: [line('Plasma', '7 units available', false)] },
] });
const manyNeeds = many.match(/<section\b[^>]*aria-labelledby="donation-needs-title"[^>]*>([\s\S]*?)<\/section>/)[1];
assert.equal((manyNeeds.match(/role="listitem"/g) ?? []).length, 3, 'Cap the preview at three even when more blood types are critical');
assert.ok(manyNeeds.includes('6 blood types') && manyNeeds.includes('4 critical'), 'Counts include blood types hidden by the preview limit');
assert.match(manyNeeds, /<button[^>]*aria-expanded="false"[^>]*>[\s\S]*?View all blood types/, 'The view-all button starts collapsed');
assert.ok(manyNeeds.indexOf('View all blood types') < manyNeeds.indexOf('role="listitem"'), 'Place view all above the supply cards alongside the counts');
assert.ok(manyNeeds.includes('Whole blood') && manyNeeds.includes('Red blood cells') && manyNeeds.includes('Platelets'));
assert.ok(!manyNeeds.includes('Plasma') && !manyNeeds.includes('AB-'), 'Remaining blood types wait for expansion');
assert.equal((needs.match(/data-variant="destructive"/g) ?? []).length, 3, 'The critical total, the critical card and its critical row use semantic red badges');
assert.match(needs, /data-slot="card"[^>]*class="[^"]*shadow-2xs/, 'Use the subtle shadow on the donation-needs container');
assert.equal((needs.match(/<article[^>]*class="[^"]*shadow-2xs/g) ?? []).length, 2, 'Use the subtle shadow on each supply card');
assert.ok(main.includes('8:00 AM') && main.includes('5:30 PM') && main.includes('Open 24 hours'));
for (const [title, hours] of [['Donation hours', '8:00 AM–5:30 PM'], ['Operating hours', 'Open 24 hours']]) {
    const table = main.match(new RegExp(`<table[^>]*aria-label="${title}"[^>]*>([\\s\\S]*?)</table>`))?.[1];

    assert.ok(table, `${title} uses a semantic table`);
    assert.match(table, /<thead[\s\S]*scope="col"[^>]*>Day<\/th>[\s\S]*scope="col"[^>]*>Hours<\/th>/);
    assert.ok(table.includes('Monday') && table.includes(hours), `${title} preserves the published day and hours`);
    assert.match(table, /<td[^>]*class="[^"]*text-right/, 'Hours align to the right');
}
const guideBanner = main.match(/<section\b[^>]*aria-labelledby="facility-guide-title"[^>]*>([\s\S]*?)<\/section>/)?.[1];
assert.ok(guideBanner, 'The donation guide has a separate banner');
assert.match(guideBanner, /<img[^>]*src="\/images\/landing\/community-story-banner.jpg"[^>]*alt=""[^>]*loading="lazy"/);
assert.match(guideBanner, /id="facility-guide-title"/);
assert.match(guideBanner, /href="\/donation-guide"[^>]*>View donation guide/);
assert.ok(main.includes('href="tel:+63 912 345 6789"') && main.includes('href="mailto:donate@example.test"'));
assert.ok(main.includes('https://www.google.com/maps/search/?api=1&amp;query=11.0059%2C124.6075'));
assert.ok(main.includes('href="/donation-guide"'));
assert.ok(!main.includes('Updated live'), 'Do not imply the static payload polls for updates');
assert.equal((main.match(/Rizal Street, Ormoc City/g) ?? []).length, 1, 'Show the address once, in the banner');

const missing = render({ slug: 'unknown', address: null, maps_query: '', contacts: [], scarcity_groups: [], work_days_and_hrs: [], donation_days_and_hrs: [] });
assert.ok(missing.includes('Public contact details unavailable'), 'Explain missing verified contact details');
assert.ok(missing.includes('Check another facility'), 'Offer another donation location when contact details are missing');
for (const label of ['No supply updates listed', 'Address not listed', 'Operating hours not listed', 'Donation hours not listed']) {
    assert.ok(missing.includes(label), `Honest missing-data state: ${label}`);
}
assert.match(missing, /src="\/images\/landing\/blood-bank-placeholder.svg"[^>]*alt=""/);
assert.ok(!missing.includes('google.com/maps'), 'No directions link without a map query');
assert.ok(!missing.includes('not reporting a shortage') && !missing.includes('You can still donate here'), 'Absent reports do not establish stock or collection availability');
assert.ok(!missing.includes('View all blood types'), 'An empty update list has no disclosure');

const station = render({ kind: 'Blood Station', donation_days_and_hrs: [], scarcity_groups: [] });
assert.ok(station.includes('This facility does not collect blood donations.'));
assert.ok(!station.includes('Donation hours not listed'), 'Do not imply blood stations have missing donation schedules');
assert.ok(station.includes('Operating hours') && station.includes('View donation guide'));
const stationNote = station.match(/<div[^>]*data-slot="alert"[^>]*role="note"[^>]*>[\s\S]*?This facility does not collect blood donations\./)?.[0];
assert.ok(stationNote?.includes('bg-info') && stationNote.includes('text-info-foreground') && stationNote.includes('border-info-border'), 'Blood station guidance uses semantic info colors');

const partialHours = render({ donation_days_and_hrs: [{ day: 'Tuesday', is_24h: false, open: null, close: null }] });
assert.ok(partialHours.includes('Hours not listed'), 'An incomplete schedule does not invent midnight opening hours');

const flags = render({ scarcity_groups: [{ blood_type: 'A+', critical: true, components: [line('Red blood cells', 'Server-supplied wording', true)] }] });
assert.ok(flags.includes('Critical') && flags.includes('Server-supplied wording'), 'Preserve the server-owned flag and wording independently');
assert.ok(flags.includes('1 critical'), 'Critical status follows the flag without parsing supply wording');
assert.ok(flags.includes('1 blood type') && !flags.includes('1 blood types'), 'Use singular wording for one blood type');

const noncritical = render({ scarcity_groups: [{ blood_type: 'AB-', critical: false, components: [line('Plasma', '12 units available', false)] }] });
assert.ok(noncritical.includes('1 blood type'));
assert.ok(!noncritical.includes('critical') && !noncritical.includes('>Critical<'), 'Omit zero critical counts without inventing a healthy-supply claim');

const exactlyThree = render({ scarcity_groups: [
    { blood_type: 'A+', critical: false, components: [line('Plasma', '3 units available', false)] },
    { blood_type: 'B+', critical: false, components: [line('Plasma', '4 units available', false)] },
    { blood_type: 'O+', critical: false, components: [line('Plasma', '5 units available', false)] },
] });
assert.ok(!exactlyThree.includes('View all blood types'), 'Exactly three blood types need no expansion');
for (const text of ['3 units available', '4 units available', '5 units available']) {
    assert.ok(exactlyThree.includes(text), 'All three cards include their quantities');
}

const unseparated = render({ scarcity_groups: [{ blood_type: 'Published type', critical: false, components: [line('Published component', 'Server-supplied wording', false)] }] });
assert.ok(unseparated.includes('Published type') && unseparated.includes('Published component'), 'Server-supplied names are shown as they come');
console.log('Facility detail: donor flow, supply flags, schedules, links and missing-data states pass');
