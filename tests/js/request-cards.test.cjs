const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const Module = require('node:module');
const React = require('react');
const { renderToStaticMarkup } = require('react-dom/server');
const ts = require('typescript');

const originalLoad = Module._load;
Module._load = function (name, parent, isMain) {
    if (name === 'cn') name = path.resolve(__dirname, '../../resources/js/lib/utils.ts');
    if (name === 'lucide-react')
        return new Proxy({}, { get: (_, icon) => (props) => React.createElement('svg', { ...props, 'data-test-icon': icon }) });
    if (name === '@inertiajs/react')
        return {
            Head: () => null,
            // preserveState and preserveScroll are Inertia props that must not reach the <a>.
            // eslint-disable-next-line @typescript-eslint/no-unused-vars
            Link: ({ children, preserveState, preserveScroll, ...props }) => React.createElement('a', props, children),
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
        : ({
              home: '/',
              'facilities.index': '/facilities',
              contact: '/contact',
              'install-app': '/install-app',
              'donation-guide': '/donation-guide',
              'filament.donor.auth.login': '/donor/login',
              'account-link.request': '/account-link',
          }[name] ?? `/${name}`);

const requestCardsModulePath = require.resolve('../../resources/js/components/landing/OpenRequests.tsx');
const previousExports = require(requestCardsModulePath);
delete require.cache[requestCardsModulePath];
const nextExports = require(requestCardsModulePath);
const refreshRuntime = { ...require('react-refresh/runtime'), performReactRefresh() {} };
require('node:vm').runInNewContext(fs.readFileSync(path.resolve(path.dirname(require.resolve('@vitejs/plugin-react')), 'refreshUtils.js'), 'utf8'), {
    exports: refreshRuntime,
    window: {},
    setTimeout,
    clearTimeout,
});
assert.equal(refreshRuntime.validateRefreshBoundaryAndEnqueueUpdate(requestCardsModulePath, previousExports, nextExports), undefined);
const { RequestCards } = nextExports;
const reference = 'd42b7d44-6f22-434d-b611-131d1fe30efe';

const card = renderToStaticMarkup(
    React.createElement(RequestCards, {
        requests: [
            {
                reference,
                status: 'Pending',
                donations_needed: 1,
                donations_ongoing: 0,
                units_ready: 0,
                blood_type: 'O',
                rh_factor: 'POSITIVE',
                is_emergency: false,
                requesting_facility: 'Gatchalian Medical Center',
                requesting_facility_accepts_donations: false,
            },
        ],
    }),
);
const header = card.slice(card.indexOf('data-slot="card-header"'), card.indexOf('data-slot="card-content"'));
assert.match(card, /data-slot="badge"[^>]*data-variant="info"[^>]*>Routine<\/span>/);
assert.ok(header.includes('O+') && header.includes('Routine'), 'The header pairs the blood type with its urgency');
assert.ok(!header.includes(reference), 'Keep the header focused on the blood type and status');
const content = card.slice(card.indexOf('data-slot="card-content"'), card.indexOf('data-slot="card-footer"'));
assert.ok(content.includes(reference), 'Show the request reference on the card');
const emergencyCard = renderToStaticMarkup(
    React.createElement(RequestCards, {
        requests: [
            {
                reference,
                blood_type: 'AB',
                rh_factor: 'NEGATIVE',
                is_emergency: true,
                requesting_facility: 'Blood bank',
                requesting_facility_accepts_donations: true,
                donations_needed: 2,
                donations_ongoing: 1,
                units_ready: 0,
            },
        ],
    }),
);
assert.match(emergencyCard, /AB−/);
const emergencyHeader = emergencyCard.slice(emergencyCard.indexOf('data-slot="card-header"'), emergencyCard.indexOf('data-slot="card-content"'));
assert.ok(emergencyHeader.includes('Emergency'), 'The header pairs the blood type with its urgency');
assert.match(emergencyCard, /data-slot="badge"[^>]*data-variant="destructive"[^>]*>Emergency<\/span>/);
assert.ok(!card.includes('Accepts blood donations'), 'Blood stations do not advertise walk-in donations');
assert.match(
    emergencyCard,
    /data-slot="badge"[^>]*data-variant="secondary"[^>]*><svg(?=[^>]*data-icon="inline-start")(?=[^>]*data-test-icon="BadgeCheck")[^>]*><\/svg>Accepts blood donations<\/span>/,
    'Blood bank requests show a secondary walk-in badge with a check icon',
);
const { Badge } = require('../../resources/js/components/ui/badge.tsx');
const defaultBadge = renderToStaticMarkup(React.createElement(Badge, null, 'Default'));
const defaultBadgeTypography = defaultBadge
    .match(/class="([^"]*)"/)[1]
    .split(' ')
    .filter((token) => /^text-(xs|sm|base|lg|xl|\d+xl)$|^font-/.test(token));
for (const badge of [...emergencyCard.matchAll(/<span data-slot="badge"[^>]*class="([^"]*)"/g)]) {
    assert.deepEqual(
        badge[1].split(' ').filter((token) => /^text-(xs|sm|base|lg|xl|\d+xl)$|^font-/.test(token)),
        defaultBadgeTypography,
        'Badges preserve the shared typography defaults',
    );
}
assert.ok(
    emergencyCard.slice(emergencyCard.indexOf('data-slot="card-content"'), emergencyCard.indexOf('data-slot="card-footer"')).includes(reference),
);
const counts = card.match(/<dl[^>]*>([\s\S]*?)<\/dl>/)?.[1] ?? '';
const tally = Object.fromEntries(
    [...counts.matchAll(/<dt[^>]*>([\s\S]*?)<\/dt>\s*<dd[^>]*>([\s\S]*?)<\/dd>/g)].map((match) => [match[1].trim(), match[2].trim()]),
);
assert.deepEqual(tally, {
    'Donations still needed': '1',
    'Donations ongoing': '0',
    'Units ready': '0',
}, 'Associate each aggregate with its label');
assert.match(card, /<a(?=[^>]*href="\/requests\/)[^>]*>/);
for (const text of ['Gatchalian Medical Center', 'Donations still needed', 'Donations ongoing', 'Units ready', reference]) {
    assert.ok(card.includes(text), `Keep request card information: ${text}`);
}

const section = renderToStaticMarkup(React.createElement(nextExports.default, { requests: [] }));
assert.match(section, /<h2[^>]*id="open-requests-title"[^>]*>[^<]*\S[^<]*<\/h2>/, 'The section keeps an accessible heading');
assert.equal((section.match(/<h2\b/g) ?? []).length, 1);
assert.match(section, /<a(?=[^>]*data-variant="link")[^>]*>View all requests/);
const OpenRequestsPage = require('../../resources/js/pages/open-requests.tsx').default;
const requestPages = {
    data: [],
    total: 50,
    from: 1,
    to: 12,
    current_page: 1,
    last_page: 5,
    prev_page_url: null,
    next_page_url: '/requests?type=O%2B&page=2',
    links: [
        { url: null, label: '&laquo; Previous', active: false },
        { url: '/requests?type=O%2B&page=1', label: '1', active: true },
        { url: '/requests?type=O%2B&page=2', label: '2', active: false },
        { url: null, label: '...', active: false },
        { url: '/requests?type=O%2B&page=5', label: '5', active: false },
    ],
};
const renderDirectory = (requests, filters = {}) =>
    renderToStaticMarkup(
        React.createElement(OpenRequestsPage, {
            requests,
            filters: { search: '', type: 'O+', facility: 'all', emergency: false, sort: 'oldest', ...filters },
            facilities: [],
        }),
    );
const directory = renderDirectory(requestPages);
for (const controlId of ['request-sort']) {
    assert.match(directory, new RegExp(`<button(?=[^>]*data-slot="select-trigger")(?=[^>]*id="${controlId}")(?=[^>]*role="combobox")[^>]*>`));
    assert.match(directory, new RegExp(`<button(?=[^>]*id="${controlId}")(?=[^>]*aria-label="Sort requests")[^>]*>`));
    assert.ok(!directory.includes(`for="${controlId}"`), 'Sorting has an accessible name without a visible label');
}
assert.match(directory, /<button(?=[^>]*id="request-filters")(?=[^>]*aria-haspopup="dialog")(?=[^>]*aria-expanded="false")[^>]*>/);
for (const controlId of ['request-blood-type', 'request-facility', 'request-emergency']) {
    assert.ok(!directory.includes(`id="${controlId}"`), `${controlId} stays hidden until the filters popup opens`);
}
assert.match(directory, /aria-label="Filters \(1 active\)"/);
assert.match(renderDirectory(requestPages, { type: 'all' }), /aria-label="Filters"/);
assert.match(renderDirectory(requestPages, { facility: 'prc', emergency: true }), /aria-label="Filters \(3 active\)"/);
assert.match(directory, /<h1[^>]*>[^<]*\S[^<]*<\/h1>/, 'The directory keeps a level-one heading');
assert.match(directory, /aria-label="Request pages"/, 'Pages are exposed as a navigation landmark');
assert.match(directory, /<button(?=[^>]*aria-current="page")(?=[^>]*disabled="")[^>]*>1<\/button>/, 'The current page is marked and disabled');
assert.match(directory, /<button[^>]*aria-label="Go to previous page"[^>]*disabled=""/, 'Previous is disabled on the first page');
assert.match(directory, /<a[^>]*href="[^"]*page=2[^"]*"[^>]*>/, 'A link to the next page is offered');
const lastPage = renderDirectory({ ...requestPages, current_page: 5, prev_page_url: '/requests?type=O%2B&page=4', next_page_url: null });
assert.match(lastPage, /<button[^>]*aria-label="Go to next page"[^>]*disabled=""/);
assert.ok(!renderDirectory({ ...requestPages, last_page: 1 }).includes('data-slot="pagination"'));
// B99: the requesting facility's mark goes beside its name; a facility with no mark to draw (none was sent) has none.
const markedRequest = (extra) => React.createElement(RequestCards, {
    requests: [{
        reference, status: 'Pending', donations_needed: 1, donations_ongoing: 0, units_ready: 0, blood_type: 'O', rh_factor: 'POSITIVE',
        is_emergency: false, requesting_facility: 'Gatchalian Medical Center', requesting_facility_accepts_donations: false, ...extra,
    }],
});
const withLogo = renderToStaticMarkup(markedRequest({ requesting_facility_logo_url: '/storage/bsf/logos/gmc.png', requesting_facility_initials: 'GM' }));
assert.match(withLogo, /<img[^>]*src="\/storage\/bsf\/logos\/gmc\.png"[^>]*alt=""/, 'The requesting facility\'s logo is drawn');
const initialsOnly = renderToStaticMarkup(markedRequest({ requesting_facility_logo_url: null, requesting_facility_initials: 'GM' }));
assert.ok(!initialsOnly.includes('<img') && initialsOnly.includes('>GM<'), 'A facility with no logo is drawn as its initials');
const unmarked = renderToStaticMarkup(markedRequest({}));
assert.ok(!unmarked.includes('<img') && !unmarked.includes('>GM<'), 'Nothing is drawn when the server sent no mark');
console.log('request cards and pagination: ok');
