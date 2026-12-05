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
    if (name === 'lucide-react') {
        return new Proxy(
            {},
            {
                get: (_, icon) =>
                    icon === 'createLucideIcon'
                        ? (iconName) => (props) => React.createElement('svg', { ...props, 'data-icon': iconName })
                        : (props) => React.createElement('svg', { ...props, 'data-icon': icon }),
            },
        );
    }
    if (name === '@inertiajs/react') {
        return {
            Head: () => null,
            Link: ({ children, ...props }) => React.createElement('a', props, children),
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
global.route = (name, params) => {
    const { drive, ...query } = typeof params === 'object' ? params : {};
    const base =
        name === 'blood-drives.show'
            ? `/blood-drives/${drive ?? params}`
            : ({ home: '/', 'facilities.index': '/facilities', 'blood-drives.index': '/blood-drives', 'donation-guide': '/donation-guide' }[name] ??
              '/');
    const suffix = new URLSearchParams(query).toString();
    return suffix ? `${base}?${suffix}` : base;
};

const bloodDriveComponents = require('../../resources/js/components/landing/BloodDrives.tsx');
const BloodDrives = bloodDriveComponents.default;
const drives = Array.from({ length: 6 }, (_, index) => ({
    id: index + 1,
    venue_name:
        index === 0
            ? 'Drive venue 1 at the Ormoc Community Health and Blood Donation Volunteer Association Convention Center with Local University Partners'
            : `Drive venue ${index + 1}`,
    complete_address: 'Ormoc City',
    starts_at: index === 0 ? '2026-10-18T15:00:00Z' : '2026-10-18T01:00:00Z',
    ends_at: index === 0 ? '2026-10-18T23:00:00Z' : '2026-10-18T07:00:00Z',
    posted_at: '2026-10-12T04:00:00Z',
    host_name: 'Verified Host',
    host_initials: 'VH',
    host_logo_url: index === 1 ? '/storage/bsf/logos/prc.png' : null,
    partners: index === 0 ? ['Partner Blood Bank', 'Partner Blood Station'] : [],
    organization_partners:
        index === 0 ? ['Community Volunteers', 'Local University', 'Ormoc Community Health and Blood Donation Volunteer Association'] : [],
    phase: index === 0 ? 'Ongoing' : 'Upcoming',
    maps_query: '11.123,124.456',
}));
const preview = renderToStaticMarkup(React.createElement(BloodDrives, { drives }));
const photoPreview = renderToStaticMarkup(React.createElement(bloodDriveComponents.BloodDriveGrid, {
    drives: [
        { ...drives[0], host_slug: 'prc-ormoc-city' },
        { ...drives[1], host_slug: 'ospa-fmc' },
        { ...drives[2], host_slug: 'unknown-facility' },
    ],
}));
assert.match(photoPreview, /<img[^>]*src="\/images\/facilities\/prc-ormoc-city.png"[^>]*alt=""[^>]*class="[^"]*grayscale/);
assert.match(photoPreview, /<img[^>]*src="\/images\/facilities\/ospa-fmc.png"[^>]*alt=""[^>]*class="[^"]*grayscale/);
assert.equal((photoPreview.match(/src="\/images\/facilities\//g) ?? []).length, 2, 'Unknown hosts retain the gradient without an unrelated facility photo');
assert.ok(photoPreview.includes('from-green-100/85') && photoPreview.includes('from-blue-100/85'), 'Photo overlays preserve phase colors');
assert.equal((preview.match(/data-slot="card"/g) ?? []).length, 3, 'The homepage shows only three drive cards');
assert.ok(!preview.includes('Drive venue 4'), 'Later drives are reserved for the directory');
assert.match(preview, /href="\/blood-drives"[^>]*>[\s\S]*?View all blood drives/, 'The preview links to the public directory');
assert.match(preview, /<ul[^>]*aria-label="Blood drives"[^>]*>/, 'Drive cards form an accessible list');
assert.match(preview, /grid-cols-1[^"]*md:grid-cols-2[^"]*lg:grid-cols-3/, 'The grid adapts from one to three columns');
assert.match(preview, /<time dateTime="2026-10-18T15:00:00Z">[\s\S]*?Oct 18, 2026/, 'Dates use the Philippine locale');
assert.match(preview, /<time dateTime="2026-10-18T23:00:00Z">[\s\S]*?Oct 19, 2026/, 'Overnight drives associate the end time with the next date');
assert.ok(preview.includes('data-icon="CalendarDays"') && preview.includes('data-icon="Clock3"'), 'Cards restore the date and time details');
assert.ok(preview.includes('11:00 PM') && preview.includes('7:00 AM'), 'Overnight schedules retain both times');
assert.ok(preview.includes('9:00 AM'), 'UTC schedules are converted to Philippine time');
assert.ok(preview.includes('Ongoing') && preview.includes('Upcoming'), 'Both drive phases have visible labels');
const phaseBadges = preview.match(/<span\b[^>]*data-slot="badge"[^>]*>[\s\S]*?<\/span>(?:Ongoing<\/span>)?/g) ?? [];
assert.ok(
    phaseBadges.some((badge) => badge.includes('Ongoing') && badge.includes('data-variant="success"')),
    'Ongoing badges use the shared success variant',
);
assert.ok(
    phaseBadges.some((badge) => badge.includes('Upcoming') && badge.includes('data-variant="info"')),
    'Upcoming badges use the shared info variant',
);
assert.match(preview, /query=11.123%2C124.456/, 'Directions use the drive location');
assert.match(preview, /target="_blank" rel="noopener noreferrer"/, 'Maps open safely in another tab');
assert.ok(!preview.includes('Hosted by') && preview.includes('Verified Host'), 'The facility name remains without Hosted by');
assert.match(
    preview,
    /<div(?=[^>]*data-slot="card-title")(?=[^>]*class="[^"]*truncate)[^>]*>Drive venue/,
    'CardTitle renders the venue directly and keeps it on one line',
);
assert.match(preview, /<div(?=[^>]*data-slot="card-title")(?=[^>]*title="Drive venue 1)[^>]*>/, 'The full title stays available on hover');
assert.ok(preview.includes('8 hours') && preview.includes('6 hours'), 'Cards state how many hours the drive runs');
assert.ok(preview.includes('>VH<'), 'Cards without a logo show the host initials');
assert.match(preview, /<span(?=[^>]*aria-hidden="true")(?=[^>]*class="[^"]*bg-muted\/40)(?=[^>]*class="[^"]*text-foreground)(?=[^>]*class="[^"]*border-border\/50)(?=[^>]*class="[^"]*font-semibold)[^>]*>VH<\/span>/, 'Host initials use a translucent neutral tile and high-contrast semibold text');
assert.match(preview, /data-slot="card-title"[^>]*class="[^"]*text-base font-medium/, 'Drive titles preserve the registry title size and weight');
const { Badge } = require('../../resources/js/components/ui/badge.tsx');
const defaultBadge = renderToStaticMarkup(React.createElement(Badge, null, 'Default'));
const typographyTokens = (className) => className.split(' ').filter(token => /^text-(xs|sm|base|lg|xl|\d+xl)$|^font-/.test(token));
for (const badge of [...preview.matchAll(/<span data-slot="badge"[^>]*class="([^"]*)"/g)]) {
    assert.deepEqual(typographyTokens(badge[1]), typographyTokens(defaultBadge.match(/class="([^"]*)"/)[1]), 'Phase badges preserve shared typography defaults');
}
assert.match(preview, /<img[^>]*src="\/storage\/bsf\/logos\/prc\.png"[^>]*alt=""/, 'An uploaded host logo replaces the initials');
assert.ok(!preview.includes('data-icon="Droplet"'), 'The initials fallback has no droplet icon');
assert.ok(preview.includes('data-icon="ArrowUpRight"'), 'The location link carries the open-in-new-tab arrow');
assert.match(preview, /data-slot="card"[^>]*class="[^"]*bg-card/, 'Cards use the standard theme surface');
assert.ok(!preview.includes('size-18'), 'The date tile is removed from the header');
assert.match(
    preview,
    /aria-hidden="true"[^>]*class="[^"]*from-green-100[^"]*dark:from-green-950/,
    'Ongoing card headers have a green gradient in both themes',
);
assert.match(
    preview,
    /aria-hidden="true"[^>]*class="[^"]*from-blue-100[^"]*dark:from-blue-950/,
    'Upcoming card headers have a blue gradient in both themes',
);
const detailsLink = preview.match(/<a[^>]*aria-label="View details for [^"]+"[^>]*>View details<\/a>/);
assert.ok(detailsLink, 'The details action links to the drive with an accessible name');
assert.match(detailsLink[0], /class="[^"]*w-full/, 'The details action fills the footer');
assert.ok(!preview.includes('View location'), 'The separate location button is gone');

const countdown = (startsAt, now, endsAt = '2026-12-31T00:00:00Z') =>
    bloodDriveComponents.bloodDriveCountdown({ starts_at: startsAt, ends_at: endsAt }, new Date(now));
for (const [startsAt, now, expected] of [
    ['2026-10-28T01:00:00Z', '2026-10-25T04:00:00Z', '3 days to go'],
    ['2026-10-26T01:00:00Z', '2026-10-25T15:55:00Z', '1 day to go'],
    ['2026-11-01T01:00:00Z', '2026-10-25T04:00:00Z', '1 week to go'],
    ['2026-11-08T01:00:00Z', '2026-10-25T04:00:00Z', '2 weeks to go'],
    ['2026-11-02T01:00:00Z', '2026-10-25T04:00:00Z', '8 days to go'],
    ['2026-10-25T07:00:00Z', '2026-10-25T04:10:00Z', '3 hours to go'],
    ['2026-10-25T05:00:00Z', '2026-10-25T04:00:00Z', '1 hour to go'],
    ['2026-10-25T04:59:00Z', '2026-10-25T04:00:00Z', 'Starting soon'],
    ['2026-10-25T16:00:00Z', '2026-10-25T15:55:00Z', '1 day to go'],
    ['2026-10-25T17:00:00Z', '2026-10-25T16:00:00Z', '1 hour to go'],
    ['2026-10-25T04:00:00Z', '2026-10-25T04:00:00Z', 'Happening now'],
]) {
    assert.equal(countdown(startsAt, now), expected, `${startsAt} relative to ${now}`);
}
assert.equal(
    countdown('2026-10-25T01:00:00Z', '2026-10-25T03:00:00Z', '2026-10-25T03:00:00Z'),
    'Ended',
    'Expired cards never show negative countdowns',
);

const BloodDrivesPage = require('../../resources/js/pages/blood-drives.tsx').default;
const directoryProps = {
    drives: {
        data: drives,
        total: 16,
        from: 1,
        to: 6,
        current_page: 1,
        last_page: 2,
        prev_page_url: null,
        next_page_url: '/blood-drives?search=Ormoc&date=today&page=2',
        links: [
            { url: null, label: '&laquo; Previous', active: false },
            { url: '/blood-drives?search=Ormoc&date=today&page=1', label: '1', active: true },
            { url: '/blood-drives?search=Ormoc&date=today&page=2', label: '2', active: false },
            { url: '/blood-drives?search=Ormoc&date=today&page=2', label: 'Next &raquo;', active: false },
        ],
    },
    filters: { search: 'Ormoc', date: 'today', sort: 'soonest' },
};
const directory = renderToStaticMarkup(React.createElement(BloodDrivesPage, directoryProps));
assert.match(directory, /<button(?=[^>]*data-slot="select-trigger")(?=[^>]*id="drive-sort")(?=[^>]*role="combobox")[^>]*>/);
assert.match(directory, /id="drive-sort"[^>]*aria-label="Sort blood drives"/, 'Sorting retains an accessible name');
assert.doesNotMatch(directory, /<label[^>]*for="drive-(?:search|sort)"/, 'Search and sorting omit visible labels');
assert.match(directory, /id="drive-date-label"[^>]*>Filter by date<\/div>/, 'Date shortcuts retain their visible heading');
assert.match(directory, /<h1[^>]*>Find your next blood drive\.<\/h1>/);
assert.ok(directory.includes('/images/landing/community-story-stock.jpg'));
assert.equal((directory.match(/data-slot="card"/g) ?? []).length, 6, 'The directory renders every supplied drive');
assert.ok(directory.includes('Drive venue 6'), 'The directory includes drives beyond the old five-drive limit');
assert.ok(!directory.includes('View all blood drives'), 'The directory does not repeat the preview action');
assert.match(directory, /aria-label="Search blood drives"[^>]*value="Ormoc"/, 'Search reflects the URL filters');
assert.ok(directory.includes('Today') && directory.includes('This weekend') && directory.includes('Next 7 days'), 'Date shortcuts are available');
assert.match(directory, /Showing 1[\s\S]*6 of 16 blood drives/, 'The directory shows the matching result range');
assert.match(directory, /href="\/blood-drives\?search=Ormoc&amp;date=today&amp;page=2"/, 'Next keeps search and date filters');
assert.match(directory, /aria-label="Blood drive pages"/, 'Pagination has an accessible navigation label');
assert.ok(directory.includes('aria-label="Go to page 2"'), 'Pagination offers numbered pages');
assert.ok(directory.includes('aria-current="page"'), 'Pagination marks the current page');
assert.match(
    directory,
    /href="\/blood-drives\/1\?search=Ormoc&amp;date=today&amp;sort=soonest&amp;page=1"/,
    'Drive links carry the directory filters, sorting, and page',
);
const noMatches = renderToStaticMarkup(
    React.createElement(BloodDrivesPage, {
        ...directoryProps,
        drives: { ...directoryProps.drives, data: [], total: 0, from: null, to: null, last_page: 1, next_page_url: null },
    }),
);
assert.ok(
    noMatches.includes('No matching blood drives') && noMatches.includes('Clear filters') && noMatches.includes('Find a blood bank'),
    'Filtered empty results offer recovery actions',
);
assert.ok(!noMatches.includes('Blood drive pages'), 'Empty results do not show pagination');
for (const [Component, props] of [
    [BloodDrives, { drives: [] }],
    [
        BloodDrivesPage,
        {
            drives: { ...directoryProps.drives, data: [], total: 0, from: null, to: null, last_page: 1, next_page_url: null },
            filters: { search: '', date: 'all' },
        },
    ],
]) {
    const empty = renderToStaticMarkup(React.createElement(Component, props));
    assert.ok(empty.includes('No upcoming blood drives'), 'Empty lists show no sample events');
}
const escaped = renderToStaticMarkup(
    React.createElement(BloodDrives, {
        drives: [
            {
                ...drives[0],
                venue_name: '<script>venue</script>',
                partners: ['<script>partner</script>'],
                organization_partners: ['<script>organization</script>'],
            },
        ],
    }),
);
assert.ok(!escaped.includes('<script>'), 'Venue and partner names are escaped');
console.log('blood drives: ok');

const DetailPage = require('../../resources/js/pages/blood-drive-detail.tsx').default;
const renderDetail = (drive) => {
    const publicUrl = `https://public.example.test/blood-drives/${drive.id}`;
    const facebookUrl = `https://www.facebook.com/sharer/sharer.php?u=${encodeURIComponent(publicUrl)}`;
    return renderToStaticMarkup(React.createElement(DetailPage, { drive, share: { publicUrl, facebookUrl } }));
};
for (const [phase, variant] of [['Ongoing', 'success'], ['Upcoming', 'info'], ['Ended', 'secondary'], ['Cancelled', 'destructive']]) {
    const phaseDetail = renderDetail({ ...drives[0], phase });

    assert.match(
        phaseDetail,
        new RegExp(`</h1><div[^>]*><span[^>]*data-slot="badge"[^>]*data-variant="${variant}"[^>]*>${phase}</span><p[^>]*>(?:<span aria-hidden="true"[^>]*>VH</span>)?Verified Host`),
        `${phase} uses ${variant} and appears before the host below the title`,
    );
}
const detail = renderDetail(drives[0]);
assert.match(detail, /<h1[^>]*>[\s\S]*?Convention Center with Local University Partners<\/h1>/, 'The detail page shows the complete event title');
assert.doesNotMatch(detail, /All blood drives/, 'The detail header omits the back button');
assert.match(
    detail,
    /<a[^>]*data-variant="outline"[^>]*>[\s\S]*?View Location<\/a><button[^>]*data-slot="dialog-trigger"[^>]*>[\s\S]*? Share<\/button>/,
    'The outlined View Location button appears directly before Share',
);
for (const content of [
    'Verified Host',
    'Partner Blood Bank',
    'Partner Blood Station',
    'Community Volunteers',
    'Local University',
    'Ormoc City',
    'Philippine time',
    '11:00 PM',
    '7:00 AM',
    'Oct 18, 2026',
    'Oct 19, 2026',
]) {
    assert.ok(detail.includes(content), `The detail page includes ${content}`);
}
assert.match(detail, /href="\/donation-guide"/, 'The detail page links to donation preparation guidance');
const mapLinks = [...detail.matchAll(/<a[^>]*href="([^\"]*google\.com\/maps[^\"]*)"[^>]*>(.*?)<\/a>/g)];
assert.deepEqual(mapLinks.map((link) => link[1]), Array(2).fill('https://www.google.com/maps/search/?api=1&amp;query=11.123%2C124.456'));
assert.match(mapLinks[1][0], /class="[^"]*\bunderline underline-offset-4\b/, 'The address link is underlined');
assert.match(mapLinks[1][2], /^Ormoc City <svg[^>]*data-icon="ArrowUpRight"/, 'An external link icon trails the address');
assert.doesNotMatch(detail, /<iframe|leaflet|<form/, 'Public details have no embedded map or registration form');
for (const [phase, message] of [
    ['Ended', 'This blood drive has ended.'],
    ['Cancelled', 'This blood drive has been cancelled.'],
]) {
    const oldDetail = renderDetail({ ...drives[0], phase });
    assert.ok(oldDetail.includes(message), `${phase} pages clearly explain that visitors cannot attend`);
    assert.match(oldDetail, /href="\/blood-drives"[^>]*>Find a blood drive/, `${phase} pages link to current drives`);
}
const noPartners = renderDetail(drives[1]);
assert.doesNotMatch(noPartners, /Facility partners|Organization partners/, 'Empty partner sections are omitted');
const escapedDetail = renderDetail({ ...drives[0], venue_name: '<script>venue</script>', partners: ['<script>partner</script>'] });
assert.doesNotMatch(escapedDetail, /<script>/, 'Detail titles and partner names are escaped');
console.log('blood drive details: ok');
module.exports = { preview };
