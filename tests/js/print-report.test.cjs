const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

test('prints the report with the loaded panel styles after the frame finishes loading', () => {
    const events = [];
    const timers = [];
    const frame = {
        contentWindow: {
            focus: () => events.push('focus'),
            print: () => events.push('print'),
        },
        remove: () => events.push('remove'),
    };
    const stylesheet = '<link rel="stylesheet" href="https://aima.test/build/assets/admin-theme.css">';
    const style = '<style>[x-cloak] { display: none; }</style>';
    const context = {
        window: {},
        document: {
            createElement(tag) {
                assert.equal(tag, 'iframe');

                return frame;
            },
            querySelectorAll(selector) {
                assert.equal(selector, 'link[rel="stylesheet"], style');

                return [{ outerHTML: stylesheet }, { outerHTML: style }];
            },
            body: {
                appendChild(element) {
                    assert.equal(element, frame);
                    events.push('append');
                },
            },
        },
        setTimeout: (callback, delay) => timers.push({ callback, delay }),
    };
    vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../public/js/app/print-report.js'), 'utf8'), context);

    context.window.printReport('<div class="grid gap-6">Report figures</div>');

    assert.deepEqual(events, ['append']);
    assert.ok(frame.srcdoc.includes(stylesheet + style + '</head>'));
    assert.ok(frame.srcdoc.includes('<body class="m-0"><div class="grid gap-6">Report figures</div></body>'));
    assert.ok(!frame.srcdoc.includes('class="dark"'));

    frame.onload();

    assert.deepEqual(events, ['append', 'focus', 'print']);
    assert.equal(timers.length, 1);
    assert.equal(timers[0].delay, 60000);

    timers[0].callback();

    assert.deepEqual(events, ['append', 'focus', 'print', 'remove']);
});
