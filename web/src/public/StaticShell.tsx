// Header and footer for the static public pages. No scripts run on these pages, so the header has no menu
// button: on a phone the links wrap under the logo.
import type { ReactNode } from 'react';
import Logo from '../components/Logo';
import { IS_DEMO, appHref, pageHref } from '../config/site';
import SiteFooter, { PUBLIC_NAV } from './SiteFooter';

export default function StaticShell({ current, children }: { current: string; children: ReactNode }) {
  return (
    <div className="shell">
      {IS_DEMO && (
        <div className="demo-bar" role="note">
          <span>
            <strong>Demo</strong> · bookings are not real.
            <span className="demo-by"> Built by Obel AI for The Stretch Effect.</span>
          </span>
        </div>
      )}
      <header className="site-header is-static">
        <div className="wrap header-inner">
          <a href={pageHref()} className="header-logo" aria-label="The Stretch Effect home">
            <Logo />
          </a>
          <nav className="site-nav" aria-label="Main">
            {PUBLIC_NAV.map((n) => (
              <a
                key={n.slug}
                href={pageHref(n.slug)}
                className={`nav-link${current === n.slug ? ' active' : ''}`}
                aria-current={current === n.slug ? 'page' : undefined}
              >
                {n.label}
              </a>
            ))}
            <div className="nav-actions">
              <a href={appHref('/login')} className="btn btn-quiet btn-sm">
                Sign in
              </a>
              <a href={appHref('/signup')} className="btn btn-ghost btn-sm">
                Book a session
              </a>
            </div>
          </nav>
        </div>
      </header>
      <main className="site-main">{children}</main>
      <SiteFooter />
    </div>
  );
}
