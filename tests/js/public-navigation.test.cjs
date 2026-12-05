const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const Module = require('node:module');
const React = require('react');
const { renderToStaticMarkup } = require('react-dom/server');
const ts = require('typescript');

const links = [];
const heads = [];
const page = { auth: undefined };
let currentUrl = '/';
let revealDisclosureContents = false;
const originalLoad = Module._load;
Module._load = function (name, parent, isMain) {
    if (name === 'cn') name = path.resolve(__dirname, '../../resources/js/lib/utils.ts');
    if (name === 'lucide-react') return new Proxy({}, { get: () => () => null });
    if (name === '@inertiajs/react')
        return {
            Head: (props) => {
                heads.push(props);
                return null;
            },
            Link: ({ children, ...props }) => {
                links.push({ children, ...props });
                return React.createElement('a', props, children);
            },
            usePage: () => ({ url: currentUrl, props: page }),
        };
    if (revealDisclosureContents && ['@/components/ui/sheet', '@/components/ui/navigation-menu'].includes(name)) {
        const components = originalLoad.call(this, path.resolve(__dirname, '../../resources/js', name.slice(2)), parent, isMain);
        return {
            ...components,
            SheetContent: ({ children }) => React.createElement('aside', null, children),
            NavigationMenuContent: ({ children }) => React.createElement('div', null, children),
        };
    }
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
global.route = (name) =>
    ({
        home: '/',
        'facilities.index': '/facilities',
        'blood-drives.index': '/blood-drives',
        contact: '/contact',
        'install-app': '/install-app',
        'donation-guide': '/donation-guide',
        'about-us': '/about-us',
        faq: '/faq',
        terms: '/terms',
        'filament.donor.auth.login': '/donor/login',
        'filament.donor.home': '/donor',
        'account-link.request': '/account-link',
    })[name];
const render = (file) => renderToStaticMarkup(React.createElement(require(`../../resources/js/${file}`).default));

links.length = 0;
const hero = render('components/landing/Hero.tsx');
assert.equal(links.length, 2, 'The hero offers blood drive and blood bank discovery');
assert.deepEqual(
    links.map((link) => link.href),
    ['/blood-drives', '/facilities'],
);
assert.match(hero, /Find a blood drive/);
assert.match(hero, /View blood banks/);
assert.match(hero, /data-slot="button"/, 'The hero renders registry buttons');
assert.doesNotMatch(hero, /<button/, 'The donation action remains a link without a nested button');
console.log('hero donation links: ok');

render('components/landing/Header.tsx');
for (const label of ['Facilities', 'Blood Drives']) {
    const link = links.find((item) => item.children === label && item.onClick);
    assert.ok(link, `${label} navigation must exist`);
    let prevented = false;
    link.onClick({
        target: new EventTarget(),
        preventDefault: () => {
            prevented = true;
        },
    });
    assert.equal(prevented, false, `${label} must navigate to its page from Home`);
}
const bloodDrivesLink = links.find((link) => link.children === 'Blood Drives');
assert.equal(bloodDrivesLink.href, '/blood-drives', 'Blood Drives links to its dedicated page');
let scrolledTo;
global.document = {
    getElementById: (id) => ({
        scrollIntoView: () => {
            scrolledTo = id;
        },
    }),
};
let preventedScrollNavigation = false;
bloodDrivesLink.onClick({
    target: new EventTarget(),
    preventDefault: () => {
        preventedScrollNavigation = true;
    },
});
assert.equal(scrolledTo, undefined, 'Blood Drives does not scroll to the section on Home');
assert.equal(preventedScrollNavigation, false, 'Blood Drives allows Inertia to visit its page');
scrolledTo = undefined;
let preventedModifiedNavigation = false;
bloodDrivesLink.onClick({
    target: new EventTarget(),
    ctrlKey: true,
    preventDefault: () => {
        preventedModifiedNavigation = true;
    },
});
assert.equal(scrolledTo, undefined, 'Modified clicks do not scroll the current page');
assert.equal(preventedModifiedNavigation, false, 'Modified clicks retain native link behavior');
delete global.document;
const banner = render('components/landing/MobileAppBanner.tsx');
assert.ok(banner.includes('App download is not yet available.'), 'The app banner explains the unavailable download');
assert.doesNotMatch(banner, /<a[^>]+(?:download=|href="[^"]+\.apk)/, 'The banner must not offer an unavailable download');
assert.match(banner, /<button[^>]*disabled=""[^>]*>[\s\S]*?Download app<\/button>/, 'The unavailable download action is disabled');

const { filterFaqs } = require('../../resources/js/pages/faq.tsx');

links.length = 0;
const faqPage = render('pages/faq.tsx');

assert.ok(faqPage.includes('Filter by topic'), 'The FAQ labels its topic filters');
assert.ok(faqPage.includes('aria-expanded="true"'), 'The questions open by default report their state');
assert.ok(
    links.some((link) => link.href === '/facilities' && link.children === 'Find facility contacts'),
    'The support callout still reaches the facility directory',
);
const allQuestions = filterFaqs('ALL', '');
const eligibility = filterFaqs('Eligibility', '');
assert.ok(eligibility.length > 0 && eligibility.length < allQuestions.length, 'A category narrows the visible questions');
assert.ok(
    eligibility.every((faq) => faq.category === 'Eligibility'),
    'Only that category is left',
);
assert.deepEqual(
    filterFaqs('Eligibility', '90 DAYS').map((faq) => faq.id),
    ['faq-2'],
    'Search matches answer text regardless of case',
);
assert.deepEqual(filterFaqs('Donor Accounts', 'weeks'), [], 'Search does not bypass the category filter');
assert.equal(filterFaqs('ALL', 'zzz-no-match').length, 0, 'An unmatched search returns nothing');
const openAnswers = allQuestions.filter((faq) => ['faq-1', 'faq-3'].includes(faq.id)).map((faq) => faq.answer);
for (const answer of openAnswers) {
    assert.ok(faqPage.includes(answer.replace(/\s+/g, ' ').slice(0, 60)), 'A question open by default must show its answer');
}
console.log('FAQ on Tailwind: ok');
links.length = 0;
const header = render('components/landing/Header.tsx');

assert.deepEqual(
    links.map((link) => link.href),
    ['/', '/', '/requests', '/facilities', '/blood-drives', '/donor/login'],
    'Home and the donation directories stay directly visible alongside the logo',
);
assert.match(header, /<a(?=[^>]*href="\/")(?=[^>]*aria-current="page")[^>]*>Home<\/a>/);
assert.match(header, /data-slot="navigation-menu-trigger"[^>]*>Donating/);
assert.match(header, /data-slot="navigation-menu-trigger"[^>]*>About &amp; Help/);
assert.match(header, /<a(?=[^>]*data-slot="button")(?=[^>]*href="\/donor\/login")[^>]*>/);
assert.ok(header.includes('data-slot="sheet-trigger"'), 'Mobile navigation must open in a registry sheet');
assert.ok(header.includes('href="/donor/login"'), 'Signed-out visitors see the sign-in affordance');
const { followBrowserLink } = require('../../resources/js/lib/browser-links.ts');
assert.ok(
    links.some((link) => link.href === '/donor/login' && link.onClick === followBrowserLink),
    'The sign-in Link keeps full browser navigation',
);

page.auth = { user: { name: 'Donor' } };
const headerSignedIn = render('components/landing/Header.tsx');
assert.ok(headerSignedIn.includes('href="/donor"'), 'Signed-in visitors see the donor-panel entry');
assert.ok(
    links.some((link) => link.href === '/donor' && link.onClick === followBrowserLink),
    'The donor-panel Link keeps full browser navigation',
);
page.auth = undefined;
revealDisclosureContents = true;
delete require.cache[require.resolve('../../resources/js/components/landing/Header.tsx')];
links.length = 0;
currentUrl = '/faq?search=donation';
const expandedHeader = render('components/landing/Header.tsx');
assert.doesNotMatch(expandedHeader, /<a(?=[^>]*href="\/")(?=[^>]*aria-current="page")[^>]*>/, 'Home is not active on another page');
const mobileNav = expandedHeader.match(/<nav aria-label="Mobile Navigation"[\s\S]*?<\/nav>/)?.[0] ?? '';
assert.ok(mobileNav, 'The mobile navigation renders its own menu');
const desktopHeader = expandedHeader.replace(mobileNav, '');
for (const [label, href, description] of [
    ['Donation Guide', '/donation-guide', 'Prepare for your visit'],
    ['FAQ', '/faq', 'Answers to common donation questions'],
    ['About Us', '/about-us', 'Learn about Aima Ormoc'],
    ['Mobile app availability', '/install-app', 'Check app access and installation information'],
]) {
    assert.ok(mobileNav.includes(`href="${href}"`), `${label} is available in the mobile menu`);
    assert.ok(desktopHeader.includes(`href="${href}"`), `${label} is available in the desktop menu`);
    assert.ok(expandedHeader.includes(description), `${label} includes context`);
    for (const dropdownLink of links.filter((link) => link.href === href)) {
        let prevented = false;
        dropdownLink.onClick({
            target: new EventTarget(),
            preventDefault: () => {
                prevented = true;
            },
        });
        assert.equal(prevented, false, `${label} forwards its navigation handler through the list item`);
    }
}
for (const [section, labels] of [
    ['Donating', ['Donation Guide', 'FAQ']],
    ['About &amp; Help', ['About Us', 'Mobile app availability']],
]) {
    const slice = expandedHeader.match(new RegExp(`<section aria-label="${section}"[\\s\\S]*?</section>`))?.[0] ?? '';
    for (const label of labels) {
        assert.ok(slice.includes(label), `${section} lists ${label}`);
    }
}
assert.match(expandedHeader, /<a(?=[^>]*href="\/faq")(?=[^>]*aria-current="page")[^>]*>/);
assert.match(expandedHeader, /aria-label="Current section"/);
currentUrl = '/facilities/prc-ormoc';
assert.match(render('components/landing/Header.tsx'), /<a(?=[^>]*href="\/facilities")(?=[^>]*aria-current="page")[^>]*>/);
currentUrl = '/blood-drives';
assert.match(render('components/landing/Header.tsx'), /<a(?=[^>]*href="\/blood-drives")(?=[^>]*aria-current="page")[^>]*>/);
currentUrl = '/';
revealDisclosureContents = false;
delete require.cache[require.resolve('../../resources/js/components/landing/Header.tsx')];
console.log('header on Tailwind: ok');

links.length = 0;
const footer = render('components/landing/Footer.tsx');
assert.doesNotMatch(footer, /href="(?:tel:|mailto:)/, 'Unverified general contacts must not be actionable');
assert.match(footer, /<nav[^>]*aria-label="Footer"/, 'Footer navigation has an accessible label');
assert.ok(footer.includes('Not for emergencies.'), 'The compact footer retains its emergency notice');
assert.ok(footer.includes('contact your facility or emergency services directly.'), 'The notice directs urgent needs to a facility or emergency services');
assert.doesNotMatch(footer, /Capstone Project/, 'The footer omits the removed project attribution');
assert.ok(footer.includes('2026 Aima Ormoc'), 'The footer keeps its copyright');
assert.match(footer, /<footer[^>]*class="[^"]*\bdark\b[^"]*\bbg-background\b/, 'The footer uses the dark background in either page theme');
assert.deepEqual(
    [...new Set(footer.match(/\btext-(?:xs|sm|base|lg|xl|\dxl)\b/g))].sort(),
    ['text-sm', 'text-xl'],
    'The footer uses only 14px body copy and a 20px brand name',
);
assert.doesNotMatch(footer, /No verified general contact|Back to Top|QUICK LINKS/, 'The simplified footer removes the contact column and extra controls');
assert.deepEqual(
    links.map((link) => link.href).sort(),
    [
        '/blood-drives',
        '/about-us',
        '/donation-guide',
        '/facilities',
        '/faq',
        '/terms',
    ].sort(),
    'Version C keeps exactly its six approved destinations, with blood drives linking to the directory',
);
assert.ok(links.every((link) => !link.target && !link.onClick), 'Footer links use ordinary same-tab Inertia navigation');
console.log('footer on Tailwind: ok');

// Public layout landmarks and metadata.
const PublicLayout = require('../../resources/js/components/landing/PublicLayout.tsx').default;
heads.length = 0;
const shell = renderToStaticMarkup(React.createElement(PublicLayout, { title: 'Facilities' }));

assert.ok(shell.includes('<main>'), 'The shell renders a main region');
assert.ok(shell.includes('data-slot="sheet-trigger"'), 'The shell renders the header');
assert.ok(shell.includes('aria-label="Footer"'), 'Every public page includes the simplified footer navigation');
const head = heads.at(-1);
assert.equal(head.title, 'Facilities — AIMA ORMOC');
const meta = {};
for (const child of React.Children.toArray(head.children)) {
    meta[child.props.name ?? child.props.property] = child.props.content;
}
assert.equal(meta['og:title'], 'Facilities · AIMA ORMOC', 'The OG title mirrors the page title and site name');
assert.equal(meta['og:description'], meta['description'], 'The OG description mirrors the description meta');
assert.ok(meta['description']?.length > 0, 'A description meta is published');
renderToStaticMarkup(React.createElement(PublicLayout, { title: 'FAQ', description: 'Donation questions answered.' }));
assert.equal(heads.at(-1).children[0].props.content, 'Donation questions answered.', 'A page may override the description');
console.log('page shell and shared primitives: ok');
