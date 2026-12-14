// The footer of every page. Plain links only (no router), so the static pages and the app can share it.
import Logo from '../components/Logo';
import { BUSINESS } from '../config/business';
import { IS_DEMO, appHref, pageHref } from '../config/site';
import './public.css';

export const PUBLIC_NAV = [
  { slug: 'prices', label: 'Prices' },
  { slug: 'about', label: 'About' },
  { slug: 'faq', label: 'FAQ' },
  { slug: 'contact', label: 'Contact' },
];

export default function SiteFooter() {
  return (
    <footer className="site-footer">
      <div className="wrap footer-inner">
        <div className="footer-brand">
          <Logo />
          <p className="footer-tag">
            Get stretched. Move better. <span className="footer-tag-accent">Live&nbsp;better.</span>
          </p>
        </div>
        <div className="footer-cols">
          <div>
            <div className="eyebrow">Find us</div>
            <p className="small silver">
              {BUSINESS.locality}, {BUSINESS.city}
              <br />
              Home visits on request
            </p>
          </div>
          <div>
            <div className="eyebrow">Talk to Ivan</div>
            <p className="small">
              <a href={BUSINESS.whatsappUrl} target="_blank" rel="noreferrer">
                WhatsApp
              </a>
              <br />
              <a href={BUSINESS.instagramUrl} target="_blank" rel="noreferrer">
                Instagram
              </a>
            </p>
          </div>
          <div>
            <div className="eyebrow">The studio</div>
            <p className="small">
              {PUBLIC_NAV.map((n) => (
                <a key={n.slug} className="footer-link" href={pageHref(n.slug)}>
                  {n.label}
                </a>
              ))}
            </p>
          </div>
          {IS_DEMO && (
            <div>
              <div className="eyebrow">This demo</div>
              <p className="small">
                <a href={appHref('/go-live')}>What it takes to go live</a>
                <br />
                <span className="muted">Built by Obel AI</span>
              </p>
            </div>
          )}
        </div>
      </div>
    </footer>
  );
}
