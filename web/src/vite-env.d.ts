/// <reference types="vite/client" />
interface ImportMetaEnv {
  readonly VITE_API_MODE?: 'demo' | 'http';
  /** Public origin of the live site, for canonical URLs and the sitemap. */
  readonly VITE_SITE_URL?: string;
}
