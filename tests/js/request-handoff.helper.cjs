const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

async function main() {
    const { handlers, values } = JSON.parse(fs.readFileSync(0, 'utf8'));
    for (const [index, handler] of handlers.entries()) {
        assert.ok(handler, 'Copy button must have a client handler');
        for (const mode of ['success', 'refused', 'unavailable']) {
            const copied = [];
            const notices = [];
            class FilamentNotification {
                title(value) { this.heading = value; return this; }
                body(value) { this.message = value; return this; }
                success() { this.status = 'success'; return this; }
                warning() { this.status = 'warning'; return this; }
                send() { notices.push(this); return this; }
            }
            const navigator = mode === 'unavailable' ? {} : {
                clipboard: {
                    async writeText(value) {
                        if (mode === 'refused') throw new Error('NotAllowedError');
                        copied.push(value);
                    },
                },
            };
            await vm.runInNewContext(handler, { navigator, window: { FilamentNotification } });
            assert.equal(notices.length, 1);
            if (mode === 'success') {
                assert.deepEqual(copied, [values[index]]);
                assert.equal(notices[0].status, 'success');
                assert.match(notices[0].heading, /copied/i);
                assert.doesNotMatch(notices[0].heading, /sent|delivered|shared/i);
            } else {
                assert.deepEqual(copied, []);
                assert.equal(notices[0].status, 'warning');
                assert.match(notices[0].message, /select.*manually/i);
            }
        }
    }
    process.stdout.write('request handoff clipboard: ok\n');
}
main().catch((error) => { console.error(error); process.exitCode = 1; });
