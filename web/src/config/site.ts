// Build-time site settings: which mode, where the site is served, and the public address of the live site.

/** The demo is every build that is not the live (`http`) build. The demo must stay `noindex`. */
export const IS_DEMO = import.meta.env.VITE_API_MODE !== 'http';

/** "/" on Afrihost, "/<repo>/" on GitHub Pages. */
export const BASE = import.meta.env.BASE_URL;

// TODO(Ivan): the studio has no domain yet. After he buys it, set VITE_SITE_URL for the live build,
// for example VITE_SITE_URL=https://www.yourdomain.co.za. `.example` is reserved, so the
// placeholder can never point at a real site.
export const SITE_URL_PLACEHOLDER = 'https://domain-todo.example';

/** Origin of the live site, without a slash at the end. Used for canonical URLs, the sitemap and JSON-LD. */
export const SITE_URL = (import.meta.env.VITE_SITE_URL || SITE_URL_PLACEHOLDER).replace(/\/+$/, '');

/** A public page: static HTML at a normal path. The empty slug is the home page. */
export const pageHref = (slug = '') => (slug ? `${BASE}${slug}/` : BASE);

/** A screen of the signed-in app (hash route), usable from a static page too. */
export const appHref = (route: string) => `${BASE}#${route}`;
