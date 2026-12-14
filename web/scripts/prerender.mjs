// Runs after "vite build" and "vite build --ssr": writes the static public pages, robots.txt, sitemap.xml and
// 404.html into dist/.
import { mkdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const web = join(dirname(fileURLToPath(import.meta.url)), '..');
const dist = join(web, 'dist');
const { build } = await import(join(web, 'dist-ssr', 'entry.js'));
const site = build();

const template = readFileSync(join(dist, 'index.html'), 'utf8');
const HEAD = /<!--seo-->[\s\S]*?<!--\/seo-->/;
const ROOT = '<div id="root"></div>';
if (!HEAD.test(template) || !template.includes(ROOT)) {
  throw new Error('dist/index.html lost its <!--seo--> block or its empty #root. Run "vite build" first.');
}

// boot.js hides the static home page while the app starts on a hash route ("#/app/..."). The live
// Content-Security-Policy allows scripts from this site only, so it is a file and not an inline script.
const BOOT = `if (/^#\\/./.test(location.hash)) document.documentElement.classList.add('app-route');\n`;

function page({ head, body, withApp }) {
  // Replacement functions: page text may contain "$", which a replacement string would expand.
  let html = template.replace(HEAD, () => head).replace(ROOT, () => `<div id="root"><div data-prerendered>${body}</div></div>`);
  if (withApp) return html.replace('</head>', () => `  <script src="${site.base}boot.js"></script>\n  </head>`);
  // Pages without the app: no app script. The hash router would draw the home page over their content.
  return html
    .replace(/\s*<script type="module"[^>]*><\/script>/g, '')
    .replace(/\s*<link rel="modulepreload"[^>]*>/g, '')
    .replace(' data-prerendered', '');
}

function write(file, text) {
  mkdirSync(dirname(join(dist, file)), { recursive: true });
  writeFileSync(join(dist, file), text);
}

for (const p of site.pages) write(p.file, page(p));
write('404.html', page({ ...site.notFound, withApp: false }));
write('boot.js', BOOT);
write('robots.txt', site.robots);
if (site.sitemap) write('sitemap.xml', site.sitemap);
rmSync(join(web, 'dist-ssr'), { recursive: true, force: true });

console.log(`Prerendered ${site.pages.length} public pages (${site.isDemo ? 'demo: noindex' : 'live'}).`);
for (const w of site.warnings) console.warn(`WARNING: ${w}`);
