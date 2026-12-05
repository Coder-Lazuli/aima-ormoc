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
        return new Proxy({}, { get: (_, icon) => (icon === 'Share2' ? (props) => React.createElement('svg', props) : () => null) });
    }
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
global.route = (name, params) =>
    name === 'requests.progress'
        ? `/requests/${params.reference}`
        : name === 'facilities.show'
          ? `/facilities/${params.slug}`
        : ({
              home: '/',
              'requests.index': '/requests',
              'facilities.index': '/facilities',
              contact: '/contact',
              'install-app': '/install-app',
              'donation-guide': '/donation-guide',
              'filament.donor.auth.login': '/donor/login',
              'account-link.request': '/account-link',
          }[name] ?? `/${name}`);

const RequestProgressPage = require('../../resources/js/pages/request-progress.tsx').default;
const reference = 'd42b7d44-6f22-434d-b611-131d1fe30efe';
const qr = '<svg aria-label="Request QR code"><path d="M0 0h10v10H0z"/></svg>';

for (const [status, variant] of [
    ['Pending', 'warning'], ['Units assigned', 'info'], ['Units on site', 'success'],
    ['Done', 'success'], ['Cancelled', 'destructive'], ['Unknown', 'secondary'],
]) {
    const html = renderToStaticMarkup(React.createElement(RequestProgressPage, {
        request: { reference, status, donations_needed: 0, donations_ongoing: 0, units_ready: 0 },
        qr, details: null, donationSites: [],
    }));

    assert.match(html, new RegExp(`data-slot="badge"[^>]*data-variant="${variant}"[^>]*>${status}</span>`), `${status} uses ${variant}`);
}

for (const [needed, status, ongoing, summary] of [
    [3, 'Pending', 2, 'This request still needs 3 more donations.'],
    [1, 'Pending', 2, 'This request still needs 1 more donation.'],
    [0, 'Pending', 2, 'Ongoing donations currently cover the remaining need. This number can change.'],
    [0, 'Pending', 0, 'No further donations are currently needed for this request.'],
    [0, 'Done', 2, 'This request is no longer open for donations.'],
    [3, 'Cancelled', 2, 'This request is no longer open for donations.'],
]) {
    const html = renderToStaticMarkup(
        React.createElement(RequestProgressPage, {
            request: { reference, status, donations_needed: needed, donations_ongoing: ongoing, units_ready: 4, donations_total: 7 },
            qr,
            details: null,
            donationSites: [],
        }),
    );

    for (const text of [
        reference,
        status,
        summary,
        'Donations still needed',
        'Donations in progress',
        'Units ready on site',
        'At the blood bank',
        'How donating works',
    ]) {
        assert.ok(html.includes(text), `Keep aggregate information: ${text}`);
    }
    const tally = Object.fromEntries(
        [...html.matchAll(/<dt[^>]*>([\s\S]*?)<\/dt>\s*<dd[^>]*>([\s\S]*?)<\/dd>/g)].map((match) => [match[1].trim(), match[2].replace(/<[^>]+>/g, '').trim()]),
    );
    assert.equal(tally['Donations still needed'], String(needed), 'The needed total is understandable next to its label');
    assert.equal(tally['Donations in progress'], String(ongoing), 'The ongoing total is understandable next to its label');
    assert.equal(tally['Units ready on site'], '4', 'The units-ready total is understandable next to its label');
    assert.equal(tally['Total donations needed'], '7', 'The total the request asks for is understandable next to its label (B136)');
    assert.ok(html.includes(needed > 0 && status === 'Pending' ? 'Suggested donation locations' : 'General donation opportunities'), 'Only open requests needing help suggest request-specific donations');
    assert.ok(html.includes('No donation locations listed'), 'Missing locations have an honest empty state');
    assert.ok(html.includes('aria-label="Request reference QR code"'), 'The functional QR code has an accessible name');
    const main = html.match(/<main\b[^>]*>([\s\S]*?)<\/main>/)[1];
    for (const step of ['Prepare for your visit', 'Show the request reference', 'Complete staff screening']) {
        assert.ok(main.includes(step), `Keep the donation guidance step: ${step}`);
    }
    assert.match(main, /href="\/donation-guide"/, 'Link to the full donation guide');
    assert.match(main, /<button[^>]*aria-label="About these numbers"[^>]*aria-expanded="false"/, 'Keep count definitions behind a named info button');
    assert.ok(!main.includes('A visit may end without a donation.'), 'Supporting count definitions start hidden');
    assert.ok(!main.includes('Matching donor blood type'), 'Do not guess a matching type when request details are unavailable');
}

const request = { reference, status: 'Pending', donations_needed: 3, donations_ongoing: 2, units_ready: 4, donations_total: 7 };
const site = {
    slug: 'requesting-bank', name: 'Requesting Blood Bank', address: 'Example Street', maps_query: '11.1,124.6',
    contacts: [{ kind: 'PHONE_NUMBER', value: '+639171234567' }, { kind: 'EMAIL', value: 'public@example.test' }],
    donation_days_and_hrs: [
        { day: 'Monday', is_24h: false, open: '08:00:00', close: '17:00:00' },
        { day: 'Tuesday', is_24h: true, open: null, close: null },
        { day: 'Wednesday', is_24h: false, open: null, close: null },
        { day: 'Thursday', is_24h: false, open: '00:00:00', close: '12:00:00' },
        { day: 'Friday', is_24h: false, open: '09:05:00', close: '23:30:00' },
    ],
};
const details = {
    ...request, blood_type: 'O', rh_factor: 'POSITIVE', is_emergency: true,
    requesting_facility: site.name, requesting_facility_slug: site.slug, requesting_facility_accepts_donations: true,
};
const donationSites = [{ ...site, slug: 'other-bank', name: 'Other Blood Bank', contacts: [], donation_days_and_hrs: [] }, site];
const shareUrl = `https://www.facebook.com/sharer/sharer.php?u=${encodeURIComponent(`https://public.example.test/requests/${reference}`)}`;
const withSites = renderToStaticMarkup(React.createElement(RequestProgressPage, {
    request, qr, details, donationSites, shareUrl,
}));
assert.match(withSites, /<h1[^>]*>O\+ blood request<\/h1>/);
const requestHeader = withSites.match(/<main\b[^>]*>[\s\S]*?(<header\b[\s\S]*?<\/header>)/)[1];
assert.match(requestHeader, /<button[^>]*data-variant="outline"[^>]*><svg[^>]*data-icon="inline-start"[^>]*><\/svg> Share<\/button>/);
assert.match(
    requestHeader,
    /google\.com\/maps\/search\/\?api=1&amp;query=11\.1%2C124\.6[^>]*>View location[\s\S]*?<a[^>]*href="\/facilities\/requesting-bank"[^>]*>Blood bank details<\/a><button[^>]*data-slot="dialog-trigger"/,
    'The requesting blood bank’s location and details appear before Share',
);
const donationLocations = withSites.slice(withSites.indexOf('aria-labelledby="donation-locations-title"'));
assert.doesNotMatch(donationLocations, /href="\/facilities\/requesting-bank"/, 'The moved action does not appear twice');
assert.doesNotMatch(withSites, /Share to Facebook/, 'The Facebook action starts hidden in the Share dialog');
assert.ok(withSites.includes('Requested by') && withSites.includes('Emergency'));
assert.ok(withSites.indexOf('>Requesting Blood Bank</span>') < withSites.indexOf('>Other Blood Bank</span>'), 'The requesting blood bank appears first');
assert.deepEqual(donationSites.map(location => location.slug), ['other-bank', 'requesting-bank'], 'Prioritizing the requesting bank does not reorder the supplied locations');
assert.ok(withSites.includes('href="tel:+639171234567"') && withSites.includes('href="mailto:public@example.test"'), 'Public contacts support calling and email');
assert.match(withSites, /<table[^>]*aria-label="Donation hours for Requesting Blood Bank"/, 'Donation hours have an accessible name');
assert.ok(/<th[^>]*>Day<\/th>/.test(withSites) && /<th[^>]*>Hours<\/th>/.test(withSites), 'Donation hours keep scannable column headers');
assert.match(withSites, /<th[^>]*scope="row"[^>]*>Monday<\/th><td[^>]*>8:00 AM–5:00 PM<\/td>/, 'Show 12-hour opening and closing times with AM and PM');
assert.match(withSites, /<th[^>]*scope="row"[^>]*>Thursday<\/th><td[^>]*>12:00 AM–12:00 PM<\/td>/, 'Distinguish midnight from noon');
assert.match(withSites, /<th[^>]*scope="row"[^>]*>Friday<\/th><td[^>]*>9:05 AM–11:30 PM<\/td>/, 'Keep minutes and late-evening times');
assert.match(withSites, /<th[^>]*scope="row"[^>]*>Tuesday<\/th><td[^>]*>Open 24 hours<\/td>/, 'Keep 24-hour schedules');
assert.match(withSites, /<th[^>]*scope="row"[^>]*>Wednesday<\/th><td[^>]*>Check with the blood bank<\/td>/, 'Do not invent missing opening times');
assert.doesNotMatch(withSites, /Matching donor blood type:/, 'Do not repeat the blood type below the request totals');
assert.ok(withSites.includes('google.com/maps/search/?api=1&amp;query=11.1%2C124.6'), 'Directions use the saved map location');
assert.ok(withSites.includes('Staff may redirect donations'), 'Keep the travel guidance visible');
assert.ok(!withSites.includes('The requesting facility is a blood station.'), 'Banks do not receive station guidance');
const withoutDetails = renderToStaticMarkup(React.createElement(RequestProgressPage, {
    request, qr, details: null, shareUrl: null,
    donationSites: [{ ...site, maps_query: '', contacts: [{ kind: 'OTHER', value: 'Ask reception' }] }],
}));
assert.doesNotMatch(withoutDetails, /> Share<\/button>/, 'Requests without a share URL have no Share button');
assert.ok(withoutDetails.includes('>Requesting Blood Bank</span>'), 'Donation locations remain available without public request details');
assert.match(withoutDetails, /<span>Ask reception<\/span>/, 'Unknown contact kinds remain plain text');
assert.ok(!withoutDetails.includes('google.com/maps/search/'), 'Do not invent directions when a location is unavailable');
assert.ok(withoutDetails.includes('href="/facilities/requesting-bank"'), 'Keep the facility details action without directions');
const station = renderToStaticMarkup(React.createElement(RequestProgressPage, {
    request, qr, details: {
        ...details, requesting_facility: 'Requesting Station', requesting_facility_slug: 'requesting-station', requesting_facility_accepts_donations: false,
    }, donationSites: [site], shareUrl,
}));
assert.ok(station.includes('The requesting facility is a blood station.') && station.includes('role="note"'), 'Stations clearly direct donations to blood banks');
assert.match(station.match(/<div[^>]*role="note"[^>]*>/)[0], /bg-info/, 'Station guidance uses informational blue styling');
const stationHeader = station.match(/<main\b[^>]*>[\s\S]*?(<header\b[\s\S]*?<\/header>)/)[1];
assert.match(stationHeader, /> Share<\/button>/, 'A request from a station can still be shared');
assert.doesNotMatch(stationHeader, /Donation site ·|View location|Blood bank details/, 'The header never picks a substitute donation site');
const stationLocations = station.slice(station.indexOf('aria-labelledby="donation-locations-title"'));
assert.match(stationLocations, /google\.com\/maps\/search[\s\S]*?href="\/facilities\/requesting-bank"/, 'The listed bank keeps its location and details links');
for (const [status, needed, rh] of [
    ['Pending', 3, 'NEGATIVE'],
    ['Pending', 0, 'POSITIVE'],
    ['Done', 3, 'POSITIVE'],
]) {
    const html = renderToStaticMarkup(React.createElement(RequestProgressPage, {
        request: { ...request, status, donations_needed: needed }, qr,
        details: { ...details, rh_factor: rh }, donationSites: [{ ...site, contacts: [], donation_days_and_hrs: [] }],
    }));
    assert.doesNotMatch(html, /Matching donor blood type:/, 'Omit the matching blood-type line in every request state');
    if (rh === 'NEGATIVE') assert.match(html, /<h1[^>]*>O− blood request<\/h1>/, 'Keep the requested blood type in the page heading');
    assert.ok(html.includes('Public contact details unavailable') && html.includes('Donation hours unavailable.'), 'Keep honest missing contact and schedule states');
}
console.log('request progress on Tailwind: ok');
