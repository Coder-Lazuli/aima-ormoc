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
    if (name === 'lucide-react') {
        return new Proxy(
            {},
            {
                get: (_, name) => name === 'createLucideIcon'
                    ? (iconName) => (props) => React.createElement('svg', { ...props, 'data-icon': iconName })
                    : (props) =>
                    ['TrendingDown', 'CalendarDays', 'Users', 'BriefcaseMedicalIcon', 'Syringe'].includes(name)
                        ? React.createElement('svg', { ...props, 'data-icon': name === 'TrendingDown' ? 'trending-down' : name })
                        : null,
            },
        );
    }
    if (name === '@inertiajs/react') {
        return {
            Head: () => null,
            Link: ({ children, ...props }) => {
                links.push({ children, ...props });
                return React.createElement('a', props, children);
            },
            usePage: () => ({ url: '/', props: {} }),
        };
    }
    if (name.startsWith('@/')) {
        name = path.resolve(__dirname, '../../resources/js', name.slice(2));
    }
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
global.route = (name, params) =>
    name === 'facilities.show'
        ? // Inertia accepts both a positional slug and an object of parameters.
          `/facilities/${typeof params === 'string' ? params : params.slug}`
        : { home: '/', 'facilities.index': '/facilities', 'blood-drives.index': '/blood-drives', 'donation-guide': '/donation-guide' }[name];

const Welcome = require('../../resources/js/pages/welcome.tsx').default;
const html = renderToStaticMarkup(React.createElement(Welcome, { drives: [], facilities: [], openRequests: [] }));
const heroHtml = html.match(/<section[^>]*aria-label="Aima Ormoc hero"[\s\S]*?<\/section>/)?.[0];
assert.ok(heroHtml, 'Homepage includes the hero');
const drivesAction = heroHtml.match(/<a\b[^>]*href="\/blood-drives"[^>]*>[\s\S]*?<\/a>/)?.[0];
assert.ok(drivesAction, 'Hero links to the blood drives directory');
assert.match(drivesAction, /data-variant="default"/, 'Find a blood drive is primary');
assert.match(drivesAction, /data-slot="button"/, 'Hero uses registry buttons');
assert.match(drivesAction, /Find a blood drive/);
assert.match(heroHtml, /<h1[^>]*>[\s\S]*?<\/h1>/, 'The hero carries a level-one heading');
assert.match(heroHtml, /<a[^>]*href="\/facilities"[^>]*data-variant="secondary"[^>]*>View blood banks<\/a>/);
const homeSections = html.match(/<section\b[^>]*>/g) ?? [];
for (const section of homeSections) {
    assert.doesNotMatch(section, /\bborder-(?:t|y)(?:\s|["-])/, 'Homepage sections use whitespace instead of divider borders');

}
assert.ok(html.includes('No upcoming blood drives'), 'Empty drives must not fall back to sample events');
assert.ok(html.includes('No facilities listed'), 'Empty blood banks must not fall back to sample locations');

const bloodNeedsHtml = renderToStaticMarkup(React.createElement(require('../../resources/js/components/landing/BloodNeeds.tsx').default));
assert.match(bloodNeedsHtml, /<h2[^>]*id="blood-needs-title"/, 'The blood needs section retains its accessible heading');
assert.ok(bloodNeedsHtml.includes('Based on local blood bank reports in 2026.'), 'The statistics cite their local source');
for (const [label, value] of [
    ['Ormoc City population', '≈239,600'],
    ['Blood units needed per year', '2,396'],
    ['Blood units needed per month', '200'],
]) {
    assert.ok(bloodNeedsHtml.includes(label), `Missing statistic label: ${label}`);
    assert.ok(bloodNeedsHtml.includes(`<span class="sr-only">${value}</span>`), `Missing accessible value for: ${label}`);
}
for (const dt of bloodNeedsHtml.match(/<dt[\s\S]*?<\/dt>/g) ?? []) {
    if (/<svg/.test(dt)) {
        assert.match(dt, /aria-hidden="true"/, 'Decorative icons are hidden from assistive technology');
    }
}
for (const dd of bloodNeedsHtml.match(/<dd[\s\S]*?<\/dd>/g) ?? []) {
    assert.doesNotMatch(dd, /<svg/, 'Statistic values remain text only');
}

for (const id of ['blood-drives', 'facilities', 'donation-guide', 'mobile-app']) {
    assert.ok(html.includes(`id="${id}"`), `Donation content is missing: ${id}`);
}
const populated = renderToStaticMarkup(
    React.createElement(Welcome, {
        openRequests: [],
        drives: [
            {
                id: 7,
                venue_name: 'Live Venue',
                complete_address: 'Live Street',
                starts_at: '2026-10-18T09:00:00+08:00',
                ends_at: '2026-10-18T15:00:00+08:00',
                posted_at: '2026-10-12T09:00:00+08:00',
                host_name: 'Live Host',
                partners: [],
                organization_partners: [],
                phase: 'Ongoing',
                maps_query: '11.123,124.456',
            },
        ],
        facilities: [
            { slug: 'live-bank', name: 'Live Bank', kind: 'Blood Bank', address: 'Bank Street', maps_query: '11.5,124.5', hours_today: '8:30 AM – 4:00 PM', phone_number: '+639171234567' },
            { slug: 'second-bank', name: 'Second Bank', kind: 'Blood Bank', address: null, maps_query: 'Second Bank Ormoc' },
            { slug: 'live-station', name: 'Live Station', kind: 'Blood station', address: null, maps_query: 'Station Street' },
        ],
    }),
);
for (const text of [
    'Live Venue',
    'Live Street',
    'Live Host',
    'Ongoing',
    'Live Bank',
    'Second Bank',
    'Address not listed',
    'Blood banks are blood service facilities (BSFs)',
]) {
    assert.ok(populated.includes(text), `Live content or guidance missing: ${text}`);
}
assert.ok(populated.includes('/facilities/live-bank'));
assert.ok(populated.includes('Live Station'), 'Show stations after banks');
assert.ok(populated.indexOf('Live Bank') < populated.indexOf('Live Station'));
assert.ok(populated.includes('/images/landing/blood-bank-placeholder.svg'));
const facilitiesSection = populated.match(/<section[^>]*id="facilities"[\s\S]*?<\/section>/)[0];
assert.ok(facilitiesSection.includes('Donation hours today'), 'Banks show their published donation schedule');
assert.ok(facilitiesSection.includes('8:30 AM – 4:00 PM'), 'The card displays the hours provided by the server');
assert.ok(facilitiesSection.includes('href="tel:+639171234567"'), 'Visitors can call the public phone directly');
assert.ok(facilitiesSection.includes('query=11.5%2C124.5'), 'The facility address links to its map pin');
const facilityVisitLinks = (facilitiesSection.match(/<a\b[^>]*>/g) ?? []).filter((link) => /href="(?:tel:|https:\/\/www\.google\.com\/maps\/search\/)/.test(link));
const facilityLinkComponents = links.filter((link) => /^(?:Get directions to |Call )/.test(link['aria-label'] ?? ''));
assert.equal(facilityLinkComponents.length, facilityVisitLinks.length, 'Facility address, directions and call links use the existing Link component');
assert.ok(facilityVisitLinks.length >= 3, 'Cover phone, address and missing-address directions links');
for (const link of facilityVisitLinks) {
    assert.doesNotMatch(link, /\btext-primary\b/, 'Facility visit links do not use the primary color');
}
assert.ok(facilitiesSection.includes('Hours not listed'), 'Missing hours are described honestly');
assert.doesNotMatch(facilitiesSection, /Confirm donation hours|Open now/i, 'Published schedules do not claim live availability');
assert.equal((facilitiesSection.match(/data-slot="card"/g) ?? []).length, 3);
const facilityHeader = facilitiesSection.match(/data-slot="card-header"[\s\S]*?(?=data-slot="card-content")/)[0];
assert.ok(facilityHeader.indexOf('Live Bank') < facilityHeader.indexOf('Blood Bank'), 'The facility name comes before its kind badge');
assert.ok(facilityHeader.includes('data-slot="card-action"'), 'The badge occupies the header action column beside the name');
assert.ok(facilitiesSection.indexOf('View all facilities') < facilitiesSection.indexOf('data-slot="card"'), 'The directory link appears in the section header');

const HomeFacilities = require('../../resources/js/components/landing/Facilities.tsx').default;
const stationOnlyHtml = renderToStaticMarkup(
    React.createElement(HomeFacilities, {
        facilities: [{ slug: 'station', name: 'Station only', kind: 'Blood Station', address: null, maps_query: 'Ormoc' }],
    }),
);
assert.ok(stationOnlyHtml.includes('Station only'), 'A station-only directory still displays its facilities');
assert.ok(stationOnlyHtml.includes('Does not collect donations'), 'Stations are not presented as donation locations');

const banksAfterStations = renderToStaticMarkup(
    React.createElement(HomeFacilities, {
        facilities: [
            ...Array.from({ length: 6 }, (_, index) => ({
                slug: `station-${index}`,
                name: `Station ${index}`,
                kind: 'Blood Station',
                address: null,
                maps_query: 'Ormoc',
            })),
            { slug: 'later-bank', name: 'Later Bank', kind: 'Blood Bank', address: null, maps_query: 'Ormoc' },
        ],
    }),
);
assert.ok(banksAfterStations.includes('Later Bank'), 'Filter blood banks before limiting the preview');
assert.ok(banksAfterStations.indexOf('Later Bank') < banksAfterStations.indexOf('Station 0'), 'Banks appear first even when supplied after stations');
assert.ok(stationOnlyHtml.includes('View all facilities'), 'The empty state still links to the facility directory');
const limitedFacilities = renderToStaticMarkup(React.createElement(HomeFacilities, { facilities: [
    { slug: 's1', name: 'First Station', kind: 'Blood Station', address: null },
    { slug: 'b1', name: 'First Bank', kind: 'Blood Bank', address: null },
    { slug: 'b2', name: 'Second Bank', kind: 'Blood Bank', address: null },
    { slug: 'b3', name: 'Third Bank', kind: 'Blood Bank', address: null },
    { slug: 's2', name: 'Second Station', kind: 'Blood Station', address: null },
] }));
assert.equal((limitedFacilities.match(/data-slot="card"/g) ?? []).length, 3);
assert.ok(limitedFacilities.includes('First Bank') && limitedFacilities.includes('Second Bank') && limitedFacilities.includes('First Station'));
assert.ok(!limitedFacilities.includes('Third Bank') && !limitedFacilities.includes('Second Station'));
assert.ok(!html.includes('First Bank'), 'An empty directory never invents preview facilities');

assert.ok(populated.includes('query=11.123%2C124.456'), 'Directions must use the drive venue');
assert.match(populated, /href="\/blood-drives"[^>]*>[\s\S]*?View all blood drives/, 'The homepage links to the public blood drive directory');
assert.ok(!populated.includes('OPEN NOW'), 'Do not infer current opening status from sample data');

console.log('homepage: ok');

// The whole home page is on Tailwind now, body sections included.

assert.ok(links.some(link => link.href === '/donation-guide'), 'The donation guide stays reachable from the page');
assert.ok(links.some(link => link.href === '/install-app'));
const app = populated.match(/<section[^>]*id="mobile-app"[\s\S]*?<\/section>/)[0];
assert.match(app, /<button[^>]*disabled=""[^>]*>[\s\S]*?Download app<\/button>/, 'The unavailable download action is disabled');
assert.match(app, /<a[^>]*href="\/install-app"/, 'The app section points at the install page');

const story = populated.match(/<section[^>]*aria-labelledby="community-story-title"[\s\S]*?<\/section>/)[0];
assert.match(story, /href="\/blood-drives"[^>]*>Explore blood drives/);
assert.match(story, /href="\/facilities"[^>]*>Visit a blood bank/);
console.log('home body sections on Tailwind: ok');

const textOf = (node) => {
    if (typeof node === 'string') return node;
    if (Array.isArray(node)) return node.map(textOf).join('');
    return node?.props ? textOf(node.props.children) : '';
};
assert.ok(
    links.some((link) => link.href === '/blood-drives' && textOf(link.children).includes('Find a blood drive')),
    'The primary action reaches the drive directory',
);
assert.ok(
    links.some((link) => link.href === '/donation-guide'),
    'The donation guide stays reachable from the page',
);

// The public facility directory: registry search, registry cards, registry empty state.
const { default: FacilitiesPage, filterFacilities } = require('../../resources/js/pages/facilities.tsx');

const directory = [
    { slug: 'bank-one', name: 'Ormoc City Blood Bank', kind: 'Blood Bank', address: 'Rizal Street', maps_query: '11.5,124.5', hours_today: '8:30 AM – 4:00 PM', phone_number: '+639171234567' },
    { slug: 'bank-two', name: 'T Libertad Blood Bank', kind: 'Blood Bank', address: null, maps_query: '11.6,124.6' },
    { slug: 'station-one', name: 'Barangay Station', kind: 'Blood Station', address: 'Mabini Street', maps_query: '11.7,124.7' },
];
links.length = 0;
const directoryHtml = renderToStaticMarkup(React.createElement(FacilitiesPage, { facilities: directory }));
assert.doesNotMatch(directoryHtml, /<iframe[\s>]/, 'The directory embeds no map');
assert.doesNotMatch(directoryHtml, /google\.com\/maps\/embed/, 'The directory links out to maps instead of embedding one');

assert.ok(directoryHtml.includes('aria-label="Search blood donation facilities"'), 'The search input keeps its label');
assert.match(directoryHtml, /<h1[^>]*>Blood service facilities<\/h1>/, 'The shared directory hero retains the page heading');
assert.ok(directoryHtml.includes('src="/images/landing/lab-storage.png"'), 'The facility directory uses a photographic hero like the other directories');
assert.doesNotMatch(directoryHtml, /DIRECTORY.*ORMOC HEALTH NETWORK/, 'The directory uses the shared heading without an eyebrow');
assert.ok(directoryHtml.includes('role="search"'), 'Facility search has a search landmark');
assert.match(directoryHtml, /<button[^>]*type="submit"[^>]*>Search<\/button>/, 'Search has a separate submit action');
assert.ok(directoryHtml.includes('aria-label="Filter by facility type"'), 'Visible facility filters have an accessible name');
for (const label of ['All Facilities', 'Blood Banks', 'Blood Stations']) {
    assert.ok(directoryHtml.includes(`>${label}</button>`), `Facility filter is directly available: ${label}`);
}
assert.match(directoryHtml, /role="status"[^>]*>Showing 3 of 3 active facilities in Ormoc/, 'Result changes are announced');
assert.ok(directoryHtml.includes('data-slot="alert"') && directoryHtml.includes('role="note"'), 'Account guidance uses a noninterrupting registry notice');
for (const slug of ['bank-one', 'bank-two', 'station-one']) {
    assert.ok(
        links.some((link) => link.href === `/facilities/${slug}` && link.children === 'View facility'),
        `Facility card must keep its detail destination: ${slug}`,
    );
}
assert.ok(directoryHtml.includes('href="tel:+639171234567"'), 'The directory uses the same direct call action');
assert.ok(directoryHtml.includes('8:30 AM – 4:00 PM'), 'The directory shows the published hours');
assert.ok(directoryHtml.includes('Operating hours today'), 'Stations show operating hours');
assert.ok(directoryHtml.includes('Does not collect donations'), 'The directory distinguishes stations from donation locations');
assert.equal((directoryHtml.match(/src="\/images\/landing\/blood-bank-placeholder.svg"/g) ?? []).length, 3, 'Every directory card retains the illustration');
assert.equal((directoryHtml.match(/aspect-5\/2/g) ?? []).length, 3, 'Directory images use the shorter approved ratio');
assert.doesNotMatch(directoryHtml, /Each entry shows what that facility is short of|Visit any verified facility listed below/, 'Directory guidance matches facility capabilities');
assert.equal(filterFacilities(directory, '', 'ALL').length, 3, 'An empty search shows every facility');
assert.equal(filterFacilities(directory, 'ormoc city', 'ALL').length, 1, 'Searching by name filters the list');
assert.equal(filterFacilities(directory, 'mabini', 'ALL').length, 1, 'Searching by address filters the list');
assert.equal(filterFacilities(directory, 'street', 'ALL').length, 2, 'A shared word matches both banks and stations');
assert.equal(filterFacilities(directory, 'no-such-facility', 'ALL').length, 0, 'An unmatched search returns nothing');
assert.deepEqual(
    filterFacilities(directory, '', 'Blood Station').map((f) => f.slug),
    ['station-one'],
    'The kind filter changes the visible set',
);
assert.equal(filterFacilities(directory, 'ormoc', 'Blood Station').length, 0, 'Search and filter combine');
const emptyDirectory = renderToStaticMarkup(React.createElement(FacilitiesPage, { facilities: [] }));
assert.ok(emptyDirectory.includes('data-slot="empty"'), 'An empty directory uses the registry empty state');
assert.ok(emptyDirectory.includes('No facilities found'), 'Explain an empty directory');
console.log('facility directory on Tailwind: ok');

// The carousel keeps its controls and its interval wiring; the auto-advance itself
// needs a browser, so it is checked there.
const carouselHtml = renderToStaticMarkup(
    React.createElement(require('../../resources/js/components/landing/ImageCarousel.tsx').default, {
        images: [
            { url: '/images/landing/a.jpg', alt: 'First', title: 'First title', caption: 'First caption' },
            { url: '/images/landing/b.jpg', alt: 'Second', title: 'Second title', caption: 'Second caption' },
        ],
    }),
);

for (const control of ['Go to photo 1', 'Go to photo 2', 'Pause auto-play', 'Previous photo', 'Next photo']) {
    assert.ok(carouselHtml.includes(`aria-label="${control}"`), `Carousel control missing: ${control}`);
}
assert.ok(carouselHtml.includes('First title') && carouselHtml.includes('First caption'), 'The current slide keeps its details');
console.log('carousel on Tailwind: ok');

const FacilityDetailPage = require('../../resources/js/pages/facility-detail.tsx').default;
const facility = {
    slug: 'live-bank',
    name: 'Live Bank',
    kind: 'Blood Bank',
    address: 'Bank Street',
    work_days_and_hrs: [],
    donation_days_and_hrs: [],
    maps_query: '11.5,124.5',
    scarcity_groups: [],
};
const contactsHtml = renderToStaticMarkup(
    React.createElement(FacilityDetailPage, {
        facility: {
            ...facility,
            contacts: [
                { kind: 'EMAIL', value: 'bank@example.org' },
                { kind: 'PHONE_NUMBER', value: '+639171234567' },
            ],
        },
    }),
);
assert.ok(contactsHtml.includes('href="mailto:bank@example.org"'), 'Email action must open the listed public email');
assert.ok(contactsHtml.includes('href="tel:+639171234567"'), 'Call action must dial the listed public phone');
assert.ok(contactsHtml.includes('aria-label="Call +639171234567"'), 'Call action must identify its destination');
assert.ok(
    contactsHtml.indexOf('href="tel:+639171234567"') < contactsHtml.indexOf('Donation needs'),
    'Contact links sit in the banner before the supply list',
);
const populatedDetailHtml = renderToStaticMarkup(
    React.createElement(FacilityDetailPage, {
        facility: {
            ...facility,
            address: 'Ormoc City Blood Bank, Ormoc',
            work_days_and_hrs: [
                { day: 'Monday', is_24h: false, open: '08:00:00', close: '17:00:00' },
                { day: 'Sunday', is_24h: true, open: null, close: null },
            ],
            donation_days_and_hrs: [{ day: 'Wednesday', is_24h: false, open: '09:00:00', close: '12:00:00' }],
            contacts: [{ kind: 'PHONE_NUMBER', value: '+639171234567' }],
            scarcity_groups: [
                { blood_type: 'O+', critical: true, components: [{ component: 'Whole Blood', text: 'Critical', critical: true, alert: true }] },
                { blood_type: 'A-', critical: false, components: [{ component: 'Whole Blood', text: 'Moderate', critical: false, alert: false }] },
            ],
        },
    }),
);
const noContactsHtml = renderToStaticMarkup(React.createElement(FacilityDetailPage, { facility: { ...facility, contacts: [] } }));
assert.ok(!noContactsHtml.includes('href="tel:') && !noContactsHtml.includes('href="mailto:'), 'No contact links without listed contacts');
assert.ok(noContactsHtml.includes('data-slot="empty"'), 'Use the registry empty state for the supply list');

// Opening hours, map targets and scarcity previews remain visible.
for (const text of ['Ormoc City Blood Bank, Ormoc', '8:00 AM', '5:00 PM', 'Open 24 hours', '9:00 AM', '12:00 PM']) {
    assert.ok(populatedDetailHtml.includes(text), `Detail page content missing: ${text}`);
}
assert.ok(populatedDetailHtml.includes('query=11.5%2C124.5'), 'The external map link keeps the facility query');
assert.ok(populatedDetailHtml.includes('O+') && populatedDetailHtml.includes('Whole Blood') && populatedDetailHtml.includes('Critical'), 'Scarcity previews keep their blood type, component and critical status');
assert.ok(populatedDetailHtml.includes('A-'), 'Non-critical blood types render in the short preview too');
assert.ok(populatedDetailHtml.includes('Moderate') && !populatedDetailHtml.includes('View all blood types'), 'Short supply lists show complete details immediately');

assert.ok(noContactsHtml.includes('No supply updates listed'), 'Explain the zero-combination case');
assert.ok(!noContactsHtml.includes('Accepting donations'), 'A facility with no donation hours makes no claim about accepting donations');
assert.ok(!noContactsHtml.includes('Monday'), 'A facility with no opening hours shows no schedule');
console.log('facility detail on Tailwind: ok');
console.log('facility contacts: ok');
