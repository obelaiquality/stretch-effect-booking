import { existsSync, readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { PUBLIC_FILES, checkBuild } from '../../scripts/build-rules.mjs';
import { BUSINESS, openingRanges } from '../config/business';
import { DEFAULT_SETTINGS } from '../data/seed';
import { PAGES, headTags, jsonLd, robotsTxt, sitemapXml } from './seo';

const SITE = 'https://studio.example';
// Stryker copies only web/ into its sandbox, so the server folder is not there.
const SERVER = new URL('../../../server/', import.meta.url);
const live = { isDemo: false, siteUrl: SITE };
const demo = { isDemo: true, siteUrl: SITE };

/** A minimal built site, made with the real head, robots and sitemap functions. */
function site(opts: typeof live, override: Record<string, string> = {}) {
  const files: Record<string, string> = {
    'robots.txt': robotsTxt(opts),
    '404.html': '<meta name="robots" content="noindex" />',
    ...(opts.isDemo ? {} : { 'sitemap.xml': sitemapXml(SITE) }),
  };
  PAGES.forEach((p, i) => (files[PUBLIC_FILES[i]] = `<head>${headTags(p, opts)}</head><body><h1>Brackenfell</h1></body>`));
  Object.assign(files, override);
  return (f: string) => files[f] ?? null;
}

describe('noindex', () => {
  it('is on every demo page and on no live page', () => {
    for (const p of PAGES) {
      expect(headTags(p, demo)).toContain('<meta name="robots" content="noindex, nofollow" />');
      expect(headTags(p, live)).not.toContain('noindex');
    }
  });
  it('the build check passes a good build of each mode', () => {
    expect(checkBuild('demo', site(demo))).toEqual([]);
    expect(checkBuild('live', site(live))).toEqual([]);
  });
  it('the build check fails a demo that lost noindex', () => {
    const lost = site(demo, { 'about/index.html': '<h1>Brackenfell</h1>' });
    expect(checkBuild('demo', lost)).toContain('about/index.html of the DEMO has no noindex');
    expect(checkBuild('demo', site(live)).join()).toContain('of the DEMO has no noindex');
  });
  it('the build check fails a live build that has noindex', () => {
    expect(checkBuild('live', site(demo)).join()).toContain('index.html of the LIVE site has noindex');
    const one = site(live, { 'faq/index.html': `${site(live)('faq/index.html')}<meta name="robots" content="noindex">` });
    expect(checkBuild('live', one)).toContain('faq/index.html of the LIVE site has noindex');
  });
  it('the build check refuses a medical claim and review markup', () => {
    for (const bad of ['This heals your back', 'It treats pain', '"aggregateRating": {"@type":"AggregateRating"}']) {
      const page = `${site(live)('index.html')}<p>${bad}</p>`;
      expect(checkBuild('live', site(live, { 'index.html': page })).join()).toContain('medical claim or review markup');
    }
  });
});

describe('robots.txt and sitemap', () => {
  it('the demo disallows all', () => {
    expect(robotsTxt(demo)).toContain('User-agent: *\nDisallow: /\n');
  });
  it('the live site names the search bots in the same group as its Disallow lines', () => {
    const [group] = robotsTxt(live).split('\n\n');
    for (const bot of ['Googlebot', 'Bingbot', 'OAI-SearchBot', 'ChatGPT-User', 'PerplexityBot', 'Claude-SearchBot', 'Claude-User']) {
      expect(group).toContain(`User-agent: ${bot}\n`);
    }
    expect(group).toContain('Disallow: /api/');
    expect(robotsTxt(live)).toContain(`Sitemap: ${SITE}/sitemap.xml`);
  });
  it('lists the public pages at normal paths', () => {
    expect([...sitemapXml(SITE).matchAll(/<loc>(.*?)<\/loc>/g)].map((m) => m[1])).toEqual([
      `${SITE}/`, `${SITE}/prices/`, `${SITE}/about/`, `${SITE}/faq/`, `${SITE}/contact/`,
    ]);
  });
});

describe('JSON-LD', () => {
  const ld = jsonLd(SITE) as any;
  it('describes the studio without ratings or reviews', () => {
    expect(ld['@type']).toBe('HealthAndBeautyBusiness');
    expect(ld.sameAs).toEqual([BUSINESS.instagramUrl]);
    expect(ld.address).not.toHaveProperty('streetAddress');
    expect(JSON.stringify(ld)).not.toMatch(/rating|review/i);
  });
  it('has the same prices, in rand, as the pages', () => {
    const offers = ld.makesOffer.map((o: any) => [o.price, o.priceCurrency]);
    expect(offers).toEqual(BUSINESS.packages.map((p) => [p.priceZar, 'ZAR']));
  });
  it.skipIf(!existsSync(SERVER))('has the same prices as the server database', () => {
    const serverSeed = readFileSync(new URL('migrations/mysql/001_init.sql', SERVER), 'utf8');
    const rows = [...serverSeed.matchAll(/\('(single|five|ten)',\s*'[^']*',\s*(\d+),\s*(\d+),/g)];
    expect(rows.map((r) => [r[1], Number(r[2]), Number(r[3])])).toEqual(BUSINESS.packages.map((p) => [p.id, p.sessions, p.priceZar]));
  });
  it('groups the opening hours', () => {
    expect(openingRanges(DEFAULT_SETTINGS.workingHours)).toEqual([
      { days: ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'], opens: '06:00', closes: '19:00' },
      { days: ['Saturday'], opens: '07:00', closes: '12:00' },
    ]);
    expect(openingRanges()).toEqual([
      { days: ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'], opens: '09:00', closes: '21:00' },
    ]);
  });
});
