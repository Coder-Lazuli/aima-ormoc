import assert from 'node:assert/strict';
import picomatch from 'picomatch';
import config from '../../vite.config.js';

const ignored = picomatch(config.server?.watch?.ignored ?? []);
assert.equal(
    ignored('C:/project/.scratch/public-website-implementation/blank-chrome/Default/Sessions/Session_123'),
    true,
    'Vite must ignore locked temporary browser files',
);
assert.equal(ignored('C:/project/resources/js/components/landing/Header.tsx'), false, 'Header must remain watched for HMR');
console.log('Vite watcher: ok');
