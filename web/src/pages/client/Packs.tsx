import { useCallback, useEffect, useRef, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { api } from '../../data/api';
import { IS_DEMO } from '../../config/site';
import { ApiError, type Membership, type Package, type PackRequest, type PaymentConfig } from '../../domain/types';
import { formatDayTime } from '../../lib/format';
import ClientFrame from '../../components/ClientFrame';
import { PacksSkel } from '../../components/ClientSkeletons';
import EmptyState from '../../components/EmptyState';
import ErrorState from '../../components/ErrorState';
import Icon from '../../components/Icon';
import PageHeader from '../../components/PageHeader';
import { useToast } from '../../components/Toast';
import { money } from './shared';
import { parseReturn, ReturnNotice, type PaymentReturn } from './payments';
import './client.css';

const BADGE: Record<PackRequest['status'], { label: string; cls: string }> = {
  pending: { label: 'Waiting for payment', cls: 'badge-warn' },
  paid: { label: 'Paid, sessions loaded', cls: 'badge-ok' },
  cancelled: { label: 'Cancelled', cls: '' },
};

const RECOMMENDED = 'five';

function PacksInner() {
  const toast = useToast();
  const [pkgs, setPkgs] = useState<Package[] | null>(null);
  const [reqs, setReqs] = useState<PackRequest[]>([]);
  const [busy, setBusy] = useState<string | null>(null);
  const [error, setError] = useState('');
  const [cfg, setCfg] = useState<PaymentConfig | null>(null);
  const [member, setMember] = useState<Membership | null>(null);
  const [params, setParams] = useSearchParams();
  const [notice] = useState<PaymentReturn | null>(() => parseReturn(params.get('payment')));

  const load = useCallback(async () => {
    setError('');
    try {
      const [p, r] = await Promise.all([api.packages(), api.myPackRequests()]);
      setPkgs(p);
      setReqs(r);
    } catch {
      setError('Could not load packs.');
    }
    // Payments are an add-on: if the server does not know them yet, the page shows the manual route only.
    const [c, m] = await Promise.all([api.paymentConfig().catch(() => null), api.myMembership().catch(() => null)]);
    setCfg(c);
    setMember(m);
  }, []);
  useEffect(() => void load(), [load]);

  // Come back from the payment page: drop ?payment= from the address so a refresh does not repeat the message.
  useEffect(() => {
    if (params.has('payment')) setParams({}, { replace: true });
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // "Pending": the bank has not confirmed yet. Check again a few times, then stop.
  const polls = useRef(0);
  useEffect(() => {
    if (notice !== 'pending') return;
    const t = window.setInterval(() => {
      polls.current += 1;
      void load();
      if (polls.current >= 5) window.clearInterval(t);
    }, 4000);
    return () => window.clearInterval(t);
  }, [notice, load]);

  const payNow = async (p: Package) => {
    setBusy(p.id);
    try {
      const { checkoutUrl } = await api.startPackCheckout(p.id);
      window.location.assign(checkoutUrl);
    } catch (e) {
      toast.push(e instanceof ApiError ? e.message : 'Could not start the payment.', 'error');
      setBusy(null);
    }
  };

  const request = async (p: Package) => {
    setBusy(p.id);
    try {
      await api.requestPack(p.id);
      toast.push(`${p.name} requested. Pay Ivan by EFT or card at the studio and your sessions load.`, 'ok');
      await load();
    } catch (e) {
      toast.push(e instanceof ApiError ? e.message : 'Could not send the request.', 'error');
    } finally {
      setBusy(null);
    }
  };

  if (error) {
    return (
      <>
        <PageHeader title="Load sessions" />
        <ErrorState message={error} onRetry={() => void load()} />
      </>
    );
  }
  if (!pkgs) return <PacksSkel />;

  const nameOf = (id: string) => pkgs.find((p) => p.id === id)?.name ?? 'Session pack';
  const each = (p: Package) => p.priceZar / p.sessions;
  const multi = pkgs.filter((p) => p.sessions > 1);
  const cheapest = multi.length > 1 ? multi.reduce((a, b) => (each(b) < each(a) ? b : a)) : null;
  const online = cfg?.onlinePayments === true;
  const memberPrice = member?.memberPriceActive === true;
  const joinable = cfg?.membership.enabled === true && !memberPrice;

  return (
    <>
      <PageHeader title="Load sessions" />
      <div className="tse-stack rise">
        {notice && (
          <ReturnNotice
            kind={notice}
            action={notice === 'pending' ? <button type="button" className="btn btn-ghost" onClick={() => void load()}>Check again</button> : undefined}
          >
            {notice === 'success' && 'Your sessions are loaded. You can book now.'}
            {notice === 'pending' && 'The bank has not confirmed the payment yet. Your sessions load as soon as it does. This page checks again for a moment.'}
            {notice === 'failed' && 'Nothing was charged and no sessions were loaded. You can try again, or request the pack and pay at the studio.'}
          </ReturnNotice>
        )}
        <div className="row">
          {IS_DEMO && <span className="badge">Example prices for the demo</span>}
          <span className="small muted">Your first session is 50% off (R275).</span>
        </div>
        <div className="tse-packs">
          {pkgs.map((p) => {
            const rec = p.id === RECOMMENDED;
            const showMember = memberPrice && p.memberPriceZar !== undefined && p.memberPriceZar < p.priceZar;
            return (
              <article key={p.id} className="tse-pack">
                <span className="label tse-pack-flag">{cheapest?.id === p.id ? 'Lowest price per session' : ''}</span>
                <span className="tse-pack-count num">{p.sessions}</span>
                <span className="tse-pack-unit">{p.sessions === 1 ? 'session' : 'sessions'}</span>
                <h3 className="h3">{p.name}</h3>
                {showMember ? (
                  <p className="tse-pack-price num">
                    {money(p.memberPriceZar!)}
                    <span className="tse-pack-price-old" aria-label={`Full price ${money(p.priceZar)}`}>{money(p.priceZar)}</span>
                  </p>
                ) : (
                  <p className="tse-pack-price num">{money(p.priceZar)}</p>
                )}
                <p className="small muted tse-pack-each">
                  {showMember ? 'Your member price. ' : ''}
                  {p.sessions > 1 ? `${money(Math.round((showMember ? p.memberPriceZar! : p.priceZar) / p.sessions))} per session` : p.note ?? '60-minute session'}
                  {p.note && p.sessions > 1 ? ` · ${p.note}` : ''}
                </p>
                {joinable && p.memberPriceZar !== undefined && p.memberPriceZar < p.priceZar && (
                  <p className="small tse-pack-member">Members pay {money(p.memberPriceZar)}</p>
                )}
                <div className="tse-pack-actions">
                  {online && (
                    <button type="button" className={`btn ${rec ? 'btn-red' : 'btn-ghost'}`} onClick={() => void payNow(p)} disabled={busy !== null}>
                      {busy === p.id ? 'Opening payment' : 'Pay now'}
                    </button>
                  )}
                  <button
                    type="button"
                    className={`btn ${online ? 'btn-quiet' : rec ? 'btn-red' : 'btn-ghost'}`}
                    onClick={() => void request(p)}
                    disabled={busy !== null}
                  >
                    {online ? 'Request, pay at studio' : busy === p.id ? 'Sending' : 'Request pack'}
                  </button>
                </div>
              </article>
            );
          })}
        </div>
        <p className="small muted measure" style={{ margin: 0 }}>
          <Icon name="card" size={16} style={{ display: 'inline', verticalAlign: '-3px' }} />{' '}
          {online
            ? 'Pay now opens a secure payment page and your sessions load by themselves. Or request the pack and pay Ivan by EFT or card at the studio.'
            : 'Pay by EFT or card at the studio. Ivan confirms and your sessions load.'}
        </p>
        {joinable && (
          <p className="small silver measure" style={{ margin: 0 }}>
            Members pay {cfg!.membership.discountPercent}% less on packs. <Link to="/app/membership">See membership</Link>
          </p>
        )}

        <section aria-label="My pack requests">
          <div className="tse-sectionhead"><span className="eyebrow">My requests</span></div>
          {reqs.length === 0 ? (
            <EmptyState icon="card" title="No requests yet">Pick a pack above and Ivan will load your sessions once you have paid.</EmptyState>
          ) : (
            <div className="card card-tight">
              <ul className="tse-ledger">
                {reqs.map((r) => (
                  <li key={r.id}>
                    <div className="tse-ledger-main">
                      <div>{nameOf(r.packageId)} <span className="muted num">· {money(r.priceZar)}</span></div>
                      <div className="tiny muted num">
                        {formatDayTime(r.createdAt)} · {r.payMethod === 'online' ? 'Online payment' : 'Pay at studio'}{r.paymentReference ? ` · ${r.paymentReference}` : ''}
                      </div>
                    </div>
                    <span className={`badge ${BADGE[r.status].cls}`}>
                      {r.status === 'pending' && r.payMethod === 'online' ? 'Not paid yet' : BADGE[r.status].label}
                    </span>
                  </li>
                ))}
              </ul>
            </div>
          )}
        </section>
      </div>
    </>
  );
}

export default function Packs() {
  return (
    <ClientFrame>
      <PacksInner />
    </ClientFrame>
  );
}
