import assert from 'node:assert/strict';
import { createServer } from 'vite';

const server = await createServer({ server: { middlewareMode: true }, optimizeDeps: { noDiscovery: true }, logLevel: 'silent' });

try {
    const sheet = await server.transformRequest('/resources/js/components/ui/sheet.tsx');

    assert.ok(sheet?.code.includes('/resources/js/lib/utils.ts'), 'Sheet resolves cn to the shared class utility');
    console.log('Vite cn import: ok');
} finally {
    await server.close();
}
