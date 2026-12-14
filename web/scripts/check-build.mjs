// Checks the built site as a crawler that runs no JavaScript sees it.
//   node scripts/check-build.mjs [demo|live]     (default: from VITE_API_MODE, as the build does)
// It fails if the demo loses "noindex" or if the live site has it.
import { existsSync, readFileSync, readdirSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { checkBuild } from './build-rules.mjs';

const dist = join(dirname(fileURLToPath(import.meta.url)), '..', 'dist');
const mode = process.argv[2] ?? (process.env.VITE_API_MODE === 'http' ? 'live' : 'demo');
if (mode !== 'demo' && mode !== 'live') {
  console.error(`Unknown mode "${mode}". Use demo or live.`);
  process.exit(2);
}

const read = (file) => (existsSync(join(dist, file)) ? readFileSync(join(dist, file), 'utf8') : null);
const problems = checkBuild(mode, read);
// The go-live page is a sales page for the owner. The live site must not ship its code.
const assets = join(dist, 'assets');
if (mode === 'live' && existsSync(assets) && readdirSync(assets).some((f) => f.startsWith('GoLive-'))) {
  problems.push('assets: the go-live page is in the live build');
}
if (problems.length) {
  console.error(`The ${mode} build failed its checks:\n - ${problems.join('\n - ')}`);
  process.exit(1);
}
console.log(`The ${mode} build passed its checks.`);
