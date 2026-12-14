// Build-time only. Vite bundles this for Node; scripts/prerender.mjs calls it and writes the files.
import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { BUSINESS, UNVERIFIED } from '../config/business';
import { BASE, IS_DEMO, SITE_URL, SITE_URL_PLACEHOLDER, appHref } from '../config/site';
import LandingContent from '../public/LandingContent';
import StaticShell from '../public/StaticShell';
import { AboutPage, ContactPage, FaqPage, NotFoundPage, PricesPage } from '../public/pages';
import { PAGES, headTags, robotsTxt, sitemapXml } from '../seo/seo';

/** What the free-times card says before the app (or without it). */
const staticSlots = (
  <div className="next-slots card">
    <h2 className="label">Next free sessions</h2>
    <p className="silver small">Free times come from Ivan&rsquo;s own calendar.</p>
    <a href={appHref('/signup')} className="btn btn-ghost btn-block">
      See all times
    </a>
  </div>
);

const BODIES: Record<string, ReactNode> = {
  '': <LandingContent packs={BUSINESS.packages} bookHref={appHref('/signup')} aside={staticSlots} />,
  prices: <PricesPage />,
  about: <AboutPage />,
  faq: <FaqPage />,
  contact: <ContactPage />,
};

const render = (slug: string, body: ReactNode) => renderToStaticMarkup(<StaticShell current={slug}>{body}</StaticShell>);

export function build() {
  const opts = { isDemo: IS_DEMO, siteUrl: SITE_URL };
  return {
    isDemo: IS_DEMO,
    base: BASE,
    pages: PAGES.map((p) => ({
      // The home page is also where the app starts, so it keeps the app's script.
      file: p.slug ? `${p.slug}/index.html` : 'index.html',
      head: headTags(p, opts),
      body: render(p.slug, BODIES[p.slug]),
      withApp: p.slug === '',
    })),
    notFound: {
      head: '<title>Page not found · The Stretch Effect</title>\n    <meta name="robots" content="noindex" />',
      body: render('404', <NotFoundPage />),
    },
    robots: robotsTxt(opts),
    sitemap: IS_DEMO ? null : sitemapXml(SITE_URL),
    warnings: IS_DEMO
      ? []
      : [
          ...(SITE_URL === SITE_URL_PLACEHOLDER ? ['VITE_SITE_URL is not set: canonical URLs and the sitemap use the placeholder.'] : []),
          ...(UNVERIFIED.length ? [`Not verified with Ivan (web/src/config/business.ts): ${UNVERIFIED.join(', ')}.`] : []),
        ],
  };
}
