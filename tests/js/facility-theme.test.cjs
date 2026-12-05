const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const { compile } = require('@tailwindcss/node');
const postcss = require('postcss');

test('facility list tab styles compile below utilities and follow the panel dark mode toggle', async () => {
    const themePath = path.join(__dirname, '../../resources/css/filament/facility/theme.css');
    const compiler = await compile(fs.readFileSync(themePath, 'utf8'), {
        base: path.dirname(themePath),
        onDependency() {},
    });

    const stylesheet = postcss.parse(compiler.build([]));
    const tabRules = [];
    stylesheet.walkRules((rule) => {
        if (rule.selector.includes('.fi-resource-list-records-page')) {
            tabRules.push(rule);
        }
    });

    assert.ok(tabRules.length > 0, 'The facility list tab overrides must be compiled.');
    for (const rule of tabRules) {
        assert.equal(rule.parent.name, 'layer');
        assert.equal(rule.parent.params, 'components');
    }

    const activeTab = tabRules.find((rule) => rule.selector.endsWith('.fi-tabs-item.fi-active'));
    assert.ok(activeTab, 'The active tab must retain its underline styling.');
    assert.ok(activeTab.nodes.some((node) => node.prop === 'border-bottom-color' && node.value.startsWith('var(--primary-')));
    let hasDarkUnderline = false;
    activeTab.walkDecls('border-bottom-color', (declaration) => {
        if (declaration.parent.selector?.includes('.dark')) {
            assert.ok(declaration.parent.selector.includes('.dark'));
            hasDarkUnderline = true;
        }
    });
    assert.ok(hasDarkUnderline, 'The panel dark mode toggle must select the dark underline color.');
});


test('stage anchors retain clearance for the sticky page header', async () => {
    const themePath = path.join(__dirname, '../../resources/css/filament/facility/theme.css');
    const compiler = await compile(fs.readFileSync(themePath, 'utf8'), {
        base: path.dirname(themePath),
        onDependency() {},
    });
    const stylesheet = postcss.parse(compiler.build([]));
    let hasAnchorSpacing = false;

    stylesheet.walkRules((rule) => {
        if (rule.selector.includes('.fi-resource-donation-attempts')) {
            hasAnchorSpacing = rule.nodes.some((node) => node.prop === 'scroll-margin-top');
        }
    });

    assert.ok(hasAnchorSpacing, 'Stage links must leave room for the sticky page header.');
});


test('timeline action clearance competes with the unlayered plugin styles', async () => {
    const themePath = path.join(__dirname, '../../resources/css/filament/facility/theme.css');
    const compiler = await compile(fs.readFileSync(themePath, 'utf8'), {
        base: path.dirname(themePath),
        onDependency() {},
    });
    const stylesheet = postcss.parse(compiler.build([]));
    const rules = new Map();
    stylesheet.walkRules((rule) => {
        if (rule.selector.startsWith('.fi-resource-view-record-page .ftv-')) {
            rules.set(rule.selector, rule);
            assert.equal(rule.parent.type, 'root', 'Overrides must compete with the plugin unlayered CSS.');
        }
    });

    const actions = rules.get('.fi-resource-view-record-page .ftv-card-with-actions');
    assert.ok(actions.nodes.some((node) => node.prop === 'padding-right'), 'Cards must leave room for actions.');
});
