// Head tags, JSON-LD, robots.txt and sitemap.xml for the public pages. Pure functions: the build script
// (web/scripts/prerender.mjs) writes their output to files.
import { BUSINESS, openingRanges } from '../config/business';

export interface PageMeta {
  /** '' is the home page. */
  slug: string;
  title: string;
  description: string;
}

export const PAGES: PageMeta[] = [
  {
    slug: '',
    title: 'Assisted stretching in Brackenfell, Cape Town · The Stretch Effect',
    description: `${BUSINESS.service} with ${BUSINESS.owner} in Brackenfell, Cape Town. Home visits on request. Book ${BUSINESS.sessionMinutes}-minute sessions online.`,
  },
  {
    slug: 'prices',
    title: 'Services and prices · The Stretch Effect, Brackenfell',
    description: `Prices for assisted stretch sessions and session packs at The Stretch Effect in Brackenfell, Cape Town. ${BUSINESS.sessionMinutes}-minute sessions.`,
  },
  {
    slug: 'about',
    title: `About ${BUSINESS.owner} · The Stretch Effect, Brackenfell`,
    description: `The Stretch Effect is ${BUSINESS.owner}'s assisted stretch therapy service in Brackenfell, Cape Town.`,
  },
  {
    slug: 'faq',
    title: 'Questions about assisted stretching · The Stretch Effect',
    description: 'Short answers about assisted stretching at The Stretch Effect: session length, prices, home visits, booking and cancellation.',
  },
  {
    slug: 'contact',
    title: 'Contact and location · The Stretch Effect, Brackenfell',
    description: 'Where The Stretch Effect works, its hours, and how to reach Ivan on WhatsApp or Instagram.',
  },
];

export const escapeHtml = (s: string) =>
  s.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

export const canonicalUrl = (siteUrl: string, slug: string) => (slug ? `${siteUrl}/${slug}/` : `${siteUrl}/`);

/** schema.org data for the studio. No reviews and no rating: see docs/AIO-SETUP-CHECKLIST.md. */
export function jsonLd(siteUrl: string): Record<string, unknown> {
  return {
    '@context': 'https://schema.org',
    '@type': 'HealthAndBeautyBusiness',
    '@id': `${siteUrl}/#business`,
    name: BUSINESS.name,
    description: `${BUSINESS.service} in ${BUSINESS.locality}, ${BUSINESS.city}.`,
    url: `${siteUrl}/`,
    telephone: BUSINESS.telephone,
    address: {
      '@type': 'PostalAddress',
      addressLocality: BUSINESS.locality,
      addressRegion: BUSINESS.region,
      addressCountry: BUSINESS.country,
    },
    areaServed: BUSINESS.areaServed.map((name) => ({ '@type': 'Place', name })),
    founder: { '@type': 'Person', name: BUSINESS.owner },
    sameAs: [BUSINESS.instagramUrl],
    currenciesAccepted: 'ZAR',
    openingHoursSpecification: openingRanges().map((r) => ({
      '@type': 'OpeningHoursSpecification',
      dayOfWeek: r.days,
      opens: r.opens,
      closes: r.closes,
    })),
    makesOffer: BUSINESS.packages.map((p) => ({
      '@type': 'Offer',
      name: p.name,
      price: p.priceZar,
      priceCurrency: 'ZAR',
      itemOffered: {
        '@type': 'Service',
        name: BUSINESS.service,
        description: `${p.sessions} x ${BUSINESS.sessionMinutes}-minute session${p.sessions === 1 ? '' : 's'}`,
      },
    })),
  };
}

export interface HeadOptions {
  isDemo: boolean;
  siteUrl: string;
}

/**
 * The part of <head> that differs per page and per mode.
 * Demo: noindex, and nothing that names the demo as the studio's address.
 * Live: canonical, Open Graph and JSON-LD.
 */
export function headTags(page: PageMeta, { isDemo, siteUrl }: HeadOptions): string {
  const title = isDemo ? `${page.title} (demo)` : page.title;
  const tags = [
    `<title>${escapeHtml(title)}</title>`,
    `<meta name="description" content="${escapeHtml(isDemo ? `Demo booking site. ${page.description}` : page.description)}" />`,
  ];
  if (isDemo) {
    tags.push('<meta name="robots" content="noindex, nofollow" />');
  } else {
    const url = canonicalUrl(siteUrl, page.slug);
    // TODO(Ivan): add og:image when there is a real photo (web/src/content/photos.ts).
    tags.push(
      `<link rel="canonical" href="${escapeHtml(url)}" />`,
      '<meta property="og:type" content="website" />',
      `<meta property="og:site_name" content="${escapeHtml(BUSINESS.name)}" />`,
      '<meta property="og:locale" content="en_ZA" />',
      `<meta property="og:title" content="${escapeHtml(page.title)}" />`,
      `<meta property="og:description" content="${escapeHtml(page.description)}" />`,
      `<meta property="og:url" content="${escapeHtml(url)}" />`,
      '<meta name="twitter:card" content="summary" />',
      // "<" is escaped so that no value can close the script element.
      `<script type="application/ld+json">${JSON.stringify(jsonLd(siteUrl)).replace(/</g, '\\u003c')}</script>`,
    );
  }
  return tags.join('\n    ');
}

/** Search crawlers and AI search crawlers that the live site names and allows. */
export const SEARCH_BOTS = [
  'Googlebot',
  'Bingbot',
  'OAI-SearchBot',
  'ChatGPT-User',
  'PerplexityBot',
  'Claude-SearchBot',
  'Claude-User',
];

/** The app and API paths. The signed-in screens are hash routes, which crawlers never request. */
export const BLOCKED_PATHS = ['/api/', '/oauth/', '/mcp'];

export function robotsTxt({ isDemo, siteUrl }: HeadOptions): string {
  if (isDemo) return '# Demo site. It is not the studio\'s real site.\nUser-agent: *\nDisallow: /\n';
  // One group for all of them: a bot with its own group would ignore the "*" group and its Disallow lines.
  return [
    ...['*', ...SEARCH_BOTS].map((bot) => `User-agent: ${bot}`),
    'Allow: /',
    ...BLOCKED_PATHS.map((p) => `Disallow: ${p}`),
    '',
    `Sitemap: ${siteUrl}/sitemap.xml`,
    '',
  ].join('\n');
}

export function sitemapXml(siteUrl: string): string {
  const urls = PAGES.map((p) => `  <url><loc>${escapeHtml(canonicalUrl(siteUrl, p.slug))}</loc></url>`);
  return ['<?xml version="1.0" encoding="UTF-8"?>', '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">', ...urls, '</urlset>', ''].join('\n');
}
