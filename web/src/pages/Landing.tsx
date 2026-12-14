import { useEffect, useMemo, useState } from 'react';
import { Link, useLocation } from 'react-router-dom';
import { appHref } from '../config/site';
import { api } from '../data/api';
import { DEFAULT_PACKAGES } from '../data/seed';
import { useSession } from '../data/session';
import type { Package, Slot } from '../domain/types';
import { formatDay, formatTime } from '../lib/format';
import LandingContent from '../public/LandingContent';

const TZ = 'Africa/Johannesburg';
const keyFmt = new Intl.DateTimeFormat('en-CA', { timeZone: TZ, year: 'numeric', month: '2-digit', day: '2-digit' });
const localDate = (offsetDays: number) => keyFmt.format(new Date(Date.now() + offsetDays * 86400000));

function useBookTarget() {
  const { user } = useSession();
  return user?.role === 'client' ? '/app/book' : user ? '/admin' : '/signup';
}

function NextSlots() {
  const [slots, setSlots] = useState<Slot[] | 'error' | null>(null);
  const target = useBookTarget();
  useEffect(() => {
    api
      .availability(localDate(0), localDate(6))
      .then(setSlots)
      .catch(() => setSlots('error'));
  }, []);

  const days = useMemo(() => {
    const map = new Map<string, Slot[]>();
    for (const s of Array.isArray(slots) ? slots : []) {
      const k = keyFmt.format(new Date(s.start));
      if (!map.has(k)) map.set(k, []);
      map.get(k)!.push(s);
    }
    return [...map.entries()].slice(0, 3);
  }, [slots]);

  return (
    <div className="next-slots card" aria-live="polite">
      <div className="ns-head">
        <h2 className="label">Next free sessions</h2>
        <span className="ns-live">From Ivan&rsquo;s calendar</span>
      </div>
      {slots === null ? (
        <div className="ns-loading" aria-busy="true">
          <span className="skel" />
          <span className="skel" />
          <span className="skel" />
        </div>
      ) : slots === 'error' ? (
        <p className="silver small">Free times could not load. Open the booking page to see them.</p>
      ) : days.length === 0 ? (
        <p className="silver small">Fully booked this week. New times open every day.</p>
      ) : (
        <ul className="ns-days">
          {days.map(([k, list]) => (
            <li key={k} className="ns-day">
              <span className="ns-date">{formatDay(list[0].start)}</span>
              <span className="ns-times">
                {list.slice(0, 4).map((s) => (
                  <Link key={s.start} to={target} className="ns-time num" aria-label={`Book ${formatDay(s.start)} at ${formatTime(s.start)}`}>
                    {formatTime(s.start)}
                  </Link>
                ))}
                {list.length > 4 && <span className="ns-more">+{list.length - 4} more</span>}
              </span>
            </li>
          ))}
        </ul>
      )}
      <Link to={target} className="btn btn-ghost btn-block">
        See all times
      </Link>
    </div>
  );
}

export default function Landing() {
  // Start with the same packs as the static HTML. A crawler that may not call /api/ keeps them.
  const [packs, setPacks] = useState<Package[]>(DEFAULT_PACKAGES);
  const loc = useLocation();
  const target = useBookTarget();

  useEffect(() => {
    api.packages().then(setPacks).catch(() => undefined);
  }, []);

  useEffect(() => {
    const id = loc.hash.replace('#', '');
    if (id) document.getElementById(id)?.scrollIntoView({ block: 'start' });
  }, [loc.hash]);

  return <LandingContent packs={packs} bookHref={appHref(target)} aside={<NextSlots />} />;
}
