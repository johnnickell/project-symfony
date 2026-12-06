import { createHash } from 'node:crypto';
import { readFileSync } from 'node:fs';

const expected = '9ee539b749f173dc03b7551a4d77688f92003aad6f587a546d0cd923b599f975';
const archive = new URL('../var/cache/account-pack/fight-react-0.1.0.tgz', import.meta.url);
let actual;
try {
  actual = createHash('sha256').update(readFileSync(archive)).digest('hex');
} catch (error) {
  if (error.code !== 'ENOENT') throw error;
}
if (actual !== expected) {
  console.error('Expected the verified @fight/react archive at var/cache/account-pack/fight-react-0.1.0.tgz. See README.md.');
  process.exitCode = 1;
}
