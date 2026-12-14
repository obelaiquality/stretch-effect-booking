// The static public pages. Facts come from config/business.ts or from the demo itself. Where only Ivan has the
// answer, the demo shows a note that asks him for it, and the live site shows nothing.
// No medical claims, no reviews, no invented numbers.
import type { ReactNode } from 'react';
import { BUSINESS, SESSION_LENGTHS, dayRangeLabel, openingRanges } from '../config/business';
import { IS_DEMO, appHref, pageHref } from '../config/site';
import { formatRand } from '../lib/format';

const AREA = `${BUSINESS.locality}, ${BUSINESS.city}`;
const PLACE = `${BUSINESS.neighbourhood}, ${AREA}`;
const single = BUSINESS.packages.find((p) => p.sessions === 1)!;
const firstPrice = formatRand((single.priceZar * (100 - BUSINESS.firstSessionDiscountPercent)) / 100);

/** A question for Ivan. Never rendered on the live site. */
function ForIvan({ children }: { children: ReactNode }) {
  if (!IS_DEMO) return null;
  return (
    <p className="todo-note">
      <strong>Ivan to confirm:</strong> {children}
    </p>
  );
}

function Page({ title, lead, children }: { title: string; lead: ReactNode; children: ReactNode }) {
  return (
    <div className="wrap public-page">
      <header className="public-head">
        <h1 className="page-title">{title}</h1>
        <p className="public-lead silver measure">{lead}</p>
        <a href={appHref('/signup')} className="btn btn-red">
          Book a session
        </a>
      </header>
      {children}
    </div>
  );
}

function Block({ title, children }: { title: string; children: ReactNode }) {
  return (
    <section className="public-block">
      <h2 className="h3">{title}</h2>
      {children}
    </section>
  );
}

export function PricesPage() {
  return (
    <Page
      title="Services and prices"
      lead={`${BUSINESS.service} with ${BUSINESS.owner} in ${AREA}. Online booking is for ${BUSINESS.sessionMinutes}-minute sessions. Your first session is ${BUSINESS.firstSessionDiscountPercent}% off.`}
    >
      <Block title="Sessions and packs">
        {IS_DEMO && <span className="badge">Example prices for the demo</span>}
        <div className="table-scroll">
          <table className="table public-table">
            <thead>
              <tr>
                <th>What you buy</th>
                <th>Sessions</th>
                <th className="r">Price</th>
                <th className="r">Per session</th>
              </tr>
            </thead>
            <tbody>
              {BUSINESS.packages.map((p) => (
                <tr key={p.id}>
                  <td>{p.name}</td>
                  <td className="num">{p.sessions}</td>
                  <td className="r num">{formatRand(p.priceZar)}</td>
                  <td className="r num">{formatRand(p.priceZar / p.sessions)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        <p className="silver measure">
          A new client&rsquo;s first session costs {firstPrice}. You pay at the studio.
        </p>
        <ForIvan>the prices, the first-session offer and the ways a client can pay.</ForIvan>
      </Block>

      <Block title="Shorter sessions and massage">
        <p className="silver measure">
          Ivan also offers {SESSION_LENGTHS}-minute sessions, and massage. Ask him on WhatsApp.
        </p>
        <ForIvan>the price of a 35 and a 45 minute session, and of a massage.</ForIvan>
      </Block>

      <Block title="Home visits">
        <p className="silver measure">Home visits are on request. Ask Ivan on WhatsApp if he can come to you.</p>
        <ForIvan>the areas you travel to and what a home visit costs.</ForIvan>
      </Block>

      <Block title="How packs work">
        <p className="silver measure">
          Ask for a pack in your account. When Ivan confirms your payment, the sessions appear and you can book a free time. Each
          booking uses one session. Cancel {BUSINESS.cancelFreeHours} hours or more before and the session comes back to you.
        </p>
      </Block>
    </Page>
  );
}

export function AboutPage() {
  return (
    <Page
      title={`About ${BUSINESS.owner}`}
      lead={`The Stretch Effect is ${BUSINESS.owner}'s assisted stretch therapy service in ${AREA}.`}
    >
      <Block title="What Ivan does">
        <p className="silver measure">
          Ivan guides and holds each stretch with you, in sessions of {SESSION_LENGTHS} minutes. He also offers massage. Home
          visits are on request.
        </p>
        <ForIvan>your training and qualifications, by name.</ForIvan>
        <ForIvan>how long you have done this work, and how you started.</ForIvan>
        <ForIvan>how you work in a session, and who you work with most.</ForIvan>
        <ForIvan>a photo of you that we may publish.</ForIvan>
      </Block>

      <Block title="In his words">
        <blockquote className="public-quote silver measure">
          &ldquo;I created The Stretch Effect to bring a more professional, personalised approach to assisted stretching.&rdquo;
        </blockquote>
        <p className="muted small">{BUSINESS.owner}, on Instagram</p>
        <ForIvan>that we may quote this here.</ForIvan>
      </Block>

      <Block title="Follow and ask">
        <p className="silver measure">
          Ivan is on <a href={BUSINESS.instagramUrl}>Instagram</a> and <a href={BUSINESS.whatsappUrl}>WhatsApp</a>.
        </p>
      </Block>
    </Page>
  );
}

export interface Question {
  q: string;
  a: string;
}

/** Questions that the repository can answer. */
export const FAQ: Question[] = [
  {
    q: 'What is assisted stretching?',
    a: `In assisted stretching, another person guides and holds each stretch with you, so you do not do it alone. At The Stretch Effect that person is ${BUSINESS.owner}.`,
  },
  {
    q: 'How is it different from stretching on your own?',
    a: 'Stretching on your own stops at your own reach, and some muscles are hard to isolate. With a second person you can reach areas that you cannot on your own, with help on technique and alignment.',
  },
  {
    q: 'Where is The Stretch Effect?',
    a: `In ${PLACE}. Home visits are on request.`,
  },
  {
    q: 'How long is a session?',
    a: `${SESSION_LENGTHS} minutes. Online booking is for ${BUSINESS.sessionMinutes}-minute sessions.`,
  },
  {
    q: 'What does a session cost?',
    a: `${BUSINESS.packages.map((p) => `${p.name}: ${formatRand(p.priceZar)}`).join('. ')}. A new client's first session is ${BUSINESS.firstSessionDiscountPercent}% off (${firstPrice}).${IS_DEMO ? ' These are example prices for this demo.' : ''}`,
  },
  {
    q: 'How do I book?',
    a: 'Create an account, ask for a single session or a pack, then pick a free time. The free times come from Ivan\'s own calendar.',
  },
  {
    q: 'Can I cancel?',
    a: `Yes. Cancel ${BUSINESS.cancelFreeHours} hours or more before the start and the session goes back to your balance.`,
  },
  {
    q: 'Should I ask a doctor first?',
    a: 'If you have an injury or a medical condition, or you are pregnant, ask your doctor before you book, and tell Ivan. A stretch session is not medical advice or treatment.',
  },
];

/** Questions that only Ivan can answer. */
export const FAQ_PENDING = [
  'What should I wear to a session?',
  'How often should I come?',
  'Does a stretch session hurt?',
  'Which areas do you visit for home sessions, and what does it cost extra?',
  'What training and qualifications does Ivan have?',
];

export function FaqPage() {
  return (
    <Page title="Questions" lead={`Short answers about assisted stretching at The Stretch Effect in ${AREA}.`}>
      {FAQ.map((f) => (
        <Block key={f.q} title={f.q}>
          <p className="silver measure">{f.a}</p>
        </Block>
      ))}
      {IS_DEMO && (
        <Block title="Still to answer">
          {FAQ_PENDING.map((q) => (
            <ForIvan key={q}>{q}</ForIvan>
          ))}
        </Block>
      )}
    </Page>
  );
}

export function ContactPage() {
  return (
    <Page title="Contact and location" lead={`The Stretch Effect works in ${AREA}. Book online, or ask Ivan on WhatsApp.`}>
      <Block title="Where">
        <p className="silver measure">
          {PLACE}, {BUSINESS.region}. Home visits are on request.
        </p>
        <ForIvan>the street address, or say that the site must show the suburb only.</ForIvan>
        <ForIvan>the other areas you serve.</ForIvan>
      </Block>

      <Block title="Hours">
        <ul className="public-hours silver">
          {openingRanges().map((r) => (
            <li key={r.opens + r.days[0]}>
              <span>{dayRangeLabel(r.days)}</span>
              <span className="num">
                {r.opens} to {r.closes}
              </span>
            </li>
          ))}
        </ul>
        <p className="silver measure">The online booking shows which times are free.</p>
        <ForIvan>your opening hours. The demo booking calendar offers other times than these.</ForIvan>
      </Block>

      <Block title="Talk to Ivan">
        <p className="silver measure">
          WhatsApp: <a href={BUSINESS.whatsappUrl}>{BUSINESS.telephoneDisplay}</a>
          <br />
          Instagram: <a href={BUSINESS.instagramUrl}>the.stretcheffect.cpt</a>
        </p>
        <ForIvan>this is the right number for clients.</ForIvan>
      </Block>
    </Page>
  );
}

export function NotFoundPage() {
  return (
    <div className="wrap public-page">
      <header className="public-head">
        <h1 className="page-title">Page not found</h1>
        <p className="public-lead silver measure">There is no page at this address.</p>
        <a href={pageHref()} className="btn btn-red">
          Go to the home page
        </a>
      </header>
    </div>
  );
}
