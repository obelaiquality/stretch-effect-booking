// The rules for a built site. `read(file)` returns the text of a file in dist/, or null.

export const PUBLIC_FILES = ['index.html', 'prices/index.html', 'about/index.html', 'faq/index.html', 'contact/index.html'];

const NOINDEX = /<meta[^>]+name=["']robots["'][^>]+noindex/i;
// Claims the studio must not make, and review markup that Google does not accept from a business about itself.
const BANNED = /\b(cures?|cured|treats|treating|heals?|healing)\b|AggregateRating|"Review"/i;
const DEMO_ONLY = ['bookings are not real', 'Example prices for the demo', 'Ivan to confirm', 'For Ivan', 'This demo', '#/go-live'];
const REAL_LOOKING_EMAIL = /[a-z0-9._%+-]+@(?!example\.)[a-z0-9-]+\.(com|co\.za|org|net)\b/i;

export function checkBuild(mode, read) {
  const problems = [];
  const fail = (m) => problems.push(m);

  for (const file of PUBLIC_FILES) {
    const html = read(file);
    if (html === null) {
      fail(`${file} is missing`);
      continue;
    }
    const text = html.replace(/<script[\s\S]*?<\/script>/g, '').replace(/<[^>]+>/g, ' ');
    if (!/<h1[\s>]/.test(html)) fail(`${file} has no <h1> in its HTML`);
    if (!text.includes('Brackenfell')) fail(`${file} does not say where the studio is`);
    if (BANNED.test(html)) fail(`${file} has a medical claim or review markup: ${html.match(BANNED)[0]}`);
    if (REAL_LOOKING_EMAIL.test(html)) fail(`${file} has an email address that is not @example: ${html.match(REAL_LOOKING_EMAIL)[0]}`);
    if (file !== 'index.html' && /<script type="module"/.test(html)) fail(`${file} loads the app, which would draw over it`);

    if (mode === 'demo') {
      if (!NOINDEX.test(html)) fail(`${file} of the DEMO has no noindex`);
      if (/rel="canonical"|property="og:|ld\+json/.test(html)) fail(`${file} of the demo has live-site head tags`);
    } else {
      if (/noindex/i.test(html)) fail(`${file} of the LIVE site has noindex`);
      for (const tag of ['rel="canonical"', 'property="og:title"', 'property="og:url"', 'name="description"']) {
        if (!html.includes(tag)) fail(`${file} lacks ${tag}`);
      }
      for (const s of DEMO_ONLY) if (html.includes(s)) fail(`${file} of the live site shows demo text: "${s}"`);
      const ld = html.match(/<script type="application\/ld\+json">([\s\S]*?)<\/script>/);
      if (!ld) fail(`${file} has no JSON-LD`);
      else {
        try {
          if (JSON.parse(ld[1])['@type'] !== 'HealthAndBeautyBusiness') fail(`${file}: wrong JSON-LD type`);
        } catch {
          fail(`${file}: JSON-LD is not valid JSON`);
        }
      }
    }
  }

  const robots = read('robots.txt');
  const sitemap = read('sitemap.xml');
  const notFound = read('404.html');
  if (notFound === null) fail('404.html is missing');
  else if (!NOINDEX.test(notFound)) fail('404.html has no noindex');

  if (robots === null) fail('robots.txt is missing');
  else if (mode === 'demo') {
    if (!/^User-agent: \*\nDisallow: \/$/m.test(robots)) fail('demo robots.txt does not disallow all');
    if (/^Allow:/m.test(robots)) fail('demo robots.txt has an Allow line');
    if (sitemap !== null) fail('the demo has a sitemap.xml');
  } else {
    for (const bot of ['Googlebot', 'Bingbot', 'OAI-SearchBot', 'ChatGPT-User', 'PerplexityBot', 'Claude-SearchBot', 'Claude-User']) {
      if (!robots.includes(`User-agent: ${bot}\n`)) fail(`robots.txt does not name ${bot}`);
    }
    if (/^Disallow: \/$/m.test(robots)) fail('live robots.txt disallows the whole site');
    for (const p of ['/api/', '/oauth/', '/mcp']) if (!robots.includes(`Disallow: ${p}\n`)) fail(`robots.txt does not block ${p}`);
    if (!/^Sitemap: https:\/\/\S+\/sitemap\.xml$/m.test(robots)) fail('robots.txt has no Sitemap line');
    if (sitemap === null) fail('sitemap.xml is missing');
    else {
      const paths = [...sitemap.matchAll(/<loc>https:\/\/[^/<]+(\/[^<]*)<\/loc>/g)].map((m) => m[1]);
      const want = PUBLIC_FILES.map((f) => `/${f.replace('index.html', '')}`);
      if (paths.join() !== want.join()) fail(`sitemap.xml lists ${paths.join(' ')}; it must list ${want.join(' ')}`);
    }
  }
  return problems;
}
