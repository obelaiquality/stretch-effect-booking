import { useCallback, useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { api } from '../../data/api';
import { ApiError, type Membership as MembershipT, type PaymentConfig } from '../../domain/types';
import { formatDay } from '../../lib/format';
import ClientFrame from '../../components/ClientFrame';
import { ListSkel } from '../../components/ClientSkeletons';
import ErrorState from '../../components/ErrorState';
import Modal from '../../components/Modal';
import PageHeader from '../../components/PageHeader';
import { useToast } from '../../components/Toast';
import { money } from './shared';
import { parseReturn, ReturnNotice, type PaymentReturn } from './payments';
import './client.css';

const STATUS: Record<MembershipT['status'], { label: string; cls: string }> = {
  none: { label: 'Not a member', cls: '' },
  pending: { label: 'Waiting for payment', cls: 'badge-warn' },
  active: { label: 'Active', cls: 'badge-ok' },
  cancelled: { label: 'Cancelled', cls: '' },
  attention: { label: 'Card needs attention', cls: 'badge-warn' },
  lapsed: { label: 'Ended', cls: '' },
};

function MembershipInner() {
  const toast = useToast();
  const [cfg, setCfg] = useState<PaymentConfig | null>(null);
  const [m, setM] = useState<MembershipT | null>(null);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [terms, setTerms] = useState(false);
  const [offers, setOffers] = useState(false);
  const [confirmCancel, setConfirmCancel] = useState(false);
  const [params, setParams] = useSearchParams();
  const [notice] = useState<PaymentReturn | null>(() => parseReturn(params.get('payment')));
  const [cardNote] = useState(() => params.get('card') === 'updated');

  const load = useCallback(async () => {
    setError('');
    try {
      const [c, mm] = await Promise.all([api.paymentConfig(), api.myMembership()]);
      setCfg(c);
      setM(mm);
    } catch {
      setError('Could not load your membership.');
    }
  }, []);
  useEffect(() => void load(), [load]);
  useEffect(() => {
    if (params.has('payment') || params.has('card')) setParams({}, { replace: true });
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  if (error) {
    return (
      <>
        <PageHeader title="Membership" />
        <ErrorState message={error} onRetry={() => void load()} />
      </>
    );
  }
  if (!cfg || !m) return <ListSkel />;
  if (!cfg.membership.enabled) {
    return (
      <>
        <PageHeader title="Membership" />
        <p className="muted measure">Membership is not switched on yet.</p>
      </>
    );
  }

  const fail = (e: unknown, fallback: string) => toast.push(e instanceof ApiError ? e.message : fallback, 'error');
  const { business, membership: mc } = cfg;
  const isMember = m.status === 'active' || m.status === 'attention' || m.status === 'cancelled';
  const until = m.paidUntil ? formatDay(m.paidUntil) : '';

  const join = async () => {
    setBusy(true);
    try {
      const { checkoutUrl } = await api.startMembershipCheckout({ acceptTerms: terms, offersOptIn: offers });
      window.location.assign(checkoutUrl);
    } catch (e) {
      fail(e, 'Could not start the payment.');
      setBusy(false);
    }
  };
  const cancel = async () => {
    setBusy(true);
    try {
      setM(await api.cancelMembership());
      setConfirmCancel(false);
      toast.push('Membership cancelled. You keep your member price until the paid-until date.', 'ok');
    } catch (e) {
      fail(e, 'Could not cancel. Please try again.');
    } finally {
      setBusy(false);
    }
  };
  const updateCard = async () => {
    setBusy(true);
    try {
      const { url } = await api.membershipCardUpdateLink();
      window.location.assign(url);
    } catch (e) {
      fail(e, 'Could not open the card page.');
      setBusy(false);
    }
  };
  const toggleOffers = async (on: boolean) => {
    try {
      setM(await api.setOffersOptIn(on));
    } catch (e) {
      fail(e, 'Could not save that.');
    }
  };

  const notices = (
    <>
      {notice && (
        <ReturnNotice kind={notice}>
          {notice === 'success' && (until ? `Your membership is active until ${until}.` : 'Your membership is active.')}
          {notice === 'pending' && 'The bank has not confirmed the payment yet. Your membership starts as soon as it does.'}
          {notice === 'failed' && 'Nothing was charged and you are not a member yet. You can try again.'}
        </ReturnNotice>
      )}
      {cardNote && (
        <ReturnNotice kind="success">Demo: on the live site the card page opens here. Nothing changed.</ReturnNotice>
      )}
    </>
  );

  // -------- Member view
  if (isMember) {
    const st = STATUS[m.status];
    return (
      <>
        <PageHeader title="Membership" />
        <div className="tse-stack rise">
          {notices}
          {m.status === 'attention' && (
            <section className="card tse-warn" aria-label="Payment problem" role="alert">
              <h2 className="h3">The last payment failed</h2>
              <p className="small silver measure">
                Your card was declined{m.lastFailureAt ? ` on ${formatDay(m.lastFailureAt)}` : ''}. Update your card so the membership keeps going.
                You keep your member price until {until}.
              </p>
              <div className="tse-actions">
                <button type="button" className="btn btn-red" onClick={() => void updateCard()} disabled={busy}>Update card</button>
              </div>
            </section>
          )}
          <section className="card tse-stack" aria-label="Your membership">
            <div className="tse-memberhead">
              <h2 className="h3" style={{ margin: 0 }}>Your membership</h2>
              <span className={`badge ${st.cls}`}>{st.label}</span>
            </div>
            <dl className="tse-statrow">
              <div><dt>Member until</dt><dd className="num">{until}</dd></div>
              <div><dt>Renews</dt><dd>{m.renews ? `${money(m.priceZar)} a month` : 'No, ends on that date'}</dd></div>
              <div><dt>Card</dt><dd className="num">{m.cardLast4 ? `Ends ${m.cardLast4}` : 'Not shown'}</dd></div>
              <div><dt>Months paid</dt><dd className="num">{m.paidMonths}</dd></div>
            </dl>
            <p className="small muted measure" style={{ margin: 0 }}>
              {m.memberPriceActive
                ? `Packs cost ${mc.discountPercent}% less while you are a member.`
                : `The member price starts after ${mc.memberPriceAfterPaidMonths} paid ${mc.memberPriceAfterPaidMonths === 1 ? 'month' : 'months'}.`}
            </p>
            <div className="tse-actions">
              {m.status !== 'attention' && (
                <button type="button" className="btn btn-ghost" onClick={() => void updateCard()} disabled={busy}>Update card</button>
              )}
              {m.status !== 'cancelled' && (
                <button type="button" className="btn btn-danger" onClick={() => setConfirmCancel(true)} disabled={busy}>Cancel membership</button>
              )}
              <Link to="/app/packs" className="btn btn-ghost">Buy a pack</Link>
            </div>
          </section>
          <section className="card tse-stack" aria-label="Offers">
            <h2 className="h3" style={{ margin: 0 }}>Offers and news</h2>
            <label className="row tse-checkrow tse-checks">
              <input type="checkbox" checked={m.offersOptIn} onChange={(e) => void toggleOffers(e.target.checked)} />
              <span className="small silver">{cfg.offersConsentText}</span>
            </label>
          </section>
        </div>
        <Modal
          open={confirmCancel}
          title="Cancel your membership?"
          onClose={() => setConfirmCancel(false)}
          footer={(
            <>
              <button type="button" className="btn btn-ghost" onClick={() => setConfirmCancel(false)} data-autofocus>Keep membership</button>
              <button type="button" className="btn btn-danger" onClick={() => void cancel()} disabled={busy}>{busy ? 'Cancelling' : 'Cancel membership'}</button>
            </>
          )}
        >
          <p>
            The next payment will not be taken. Your access stays until <strong>{until}</strong>, and you keep the member price on packs until then.
          </p>
        </Modal>
      </>
    );
  }

  // -------- Join view
  return (
    <>
      <PageHeader title="Membership">
        {m.status === 'lapsed' && until ? `Your membership ended on ${until}. You can join again.` : `${money(mc.priceZar)} a month. Cancel any time.`}
      </PageHeader>
      <div className="tse-stack rise">
        {notices}
        <section className="card tse-stack" aria-label="What membership gives">
          <h2 className="h3" style={{ margin: 0 }}>What you get</h2>
          <ul className="tse-benefits">
            <li>A member price on session packs: {mc.discountPercent}% off.</li>
            <li>
              {mc.memberPriceAfterPaidMonths <= 1
                ? 'It starts with your first payment.'
                : `It starts after ${mc.memberPriceAfterPaidMonths} paid months.`}
            </li>
            <li>{money(mc.priceZar)} a month by card. Cancel any time in the app.</li>
          </ul>
          <p className="small muted" style={{ margin: 0 }}>Example terms for the demo. Ivan decides the real discount and price.</p>
        </section>

        <section className="card tse-stack" aria-label="Review before you pay">
          <h2 className="h3" style={{ margin: 0 }}>Review before you pay</h2>
          <dl className="tse-terms">
            <div><dt>Sold by</dt><dd>{business.name}</dd></div>
            <div><dt>Email</dt><dd>{business.email}</dd></div>
            <div><dt>Phone</dt><dd>{business.phone}</dd></div>
            <div><dt>Address</dt><dd>{business.address}</dd></div>
            <div><dt>Full price</dt><dd className="num">{money(mc.priceZar)} a month, charged to your card each month</dd></div>
            <div><dt>Term</dt><dd>Month to month. Cancel any time in the app.</dd></div>
            <div><dt>Refunds</dt><dd>A month you have paid is not refunded. Cancelling stops the next charge, and you keep the member price until the end of the month you paid for.</dd></div>
          </dl>
          <div className="tse-checks">
            <label className="row tse-checkrow">
              <input type="checkbox" checked={terms} onChange={(e) => setTerms(e.target.checked)} required aria-required="true" />
              <span className="small">I agree to the terms and that the membership starts now</span>
            </label>
            <label className="row tse-checkrow tse-optional">
              <input type="checkbox" checked={offers} onChange={(e) => setOffers(e.target.checked)} />
              <span className="small silver">{cfg.offersConsentText}</span>
            </label>
          </div>
          <div className="tse-actions">
            <button type="button" className="btn btn-red" onClick={() => void join()} disabled={!terms || busy}>
              {busy ? 'Opening payment' : 'Continue to payment'}
            </button>
          </div>
        </section>
      </div>
    </>
  );
}

export default function Membership() {
  return (
    <ClientFrame>
      <MembershipInner />
    </ClientFrame>
  );
}
