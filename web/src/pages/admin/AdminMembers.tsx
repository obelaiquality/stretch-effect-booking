import { useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import { api } from '../../data/api';
import type { MemberSummary, Membership, PaymentConfig, PaymentEvent } from '../../domain/types';
import { formatDay, formatDayTime, formatRand } from '../../lib/format';
import './admin.css';
import { AdminFrame, AdminHead, CardSkel, Empty, ErrorState, errText, useLoad, useToast } from './ui';

const STATUS: Record<Membership['status'], { label: string; cls: string }> = {
  none: { label: 'None', cls: '' },
  pending: { label: 'Waiting for payment', cls: 'badge-warn' },
  active: { label: 'Active', cls: 'badge-ok' },
  cancelled: { label: 'Cancelled', cls: '' },
  attention: { label: 'Card needs attention', cls: 'badge-warn' },
  lapsed: { label: 'Ended', cls: '' },
};
const OUTCOME: Record<PaymentEvent['outcome'], string> = { applied: 'badge-ok', duplicate: '', ignored: 'badge-warn', rejected: 'badge-red' };
const MODE: Record<PaymentConfig['mode'], { label: string; cls: string }> = {
  demo: { label: 'Demo: no money moves', cls: 'badge-warn' },
  test: { label: 'Test mode: test keys', cls: 'badge-warn' },
  live: { label: 'Live: real money', cls: 'badge-red' },
};

function StatusBadge({ s }: { s: Membership['status'] }) {
  return <span className={`badge ${STATUS[s].cls}`}>{STATUS[s].label}</span>;
}

interface Data { members: MemberSummary[]; events: PaymentEvent[]; cfg: PaymentConfig; names: Map<string, string> }

async function loadAll(): Promise<Data> {
  const [members, events, cfg, clients] = await Promise.all([
    api.adminMembers(), api.adminPaymentEvents(50), api.paymentConfig(), api.adminClients(),
  ]);
  return { members, events, cfg, names: new Map(clients.map((c) => [c.user.id, c.user.name])) };
}

export default function AdminMembers() {
  const { data, error, reload } = useLoad(loadAll);
  const { show, node } = useToast();
  const [busy, setBusy] = useState<string | null>(null);

  const run = async (key: string, fn: () => Promise<unknown>, okText: string) => {
    setBusy(key);
    try {
      await fn();
      show(okText);
      reload();
    } catch (e) {
      show(errText(e), true);
    } finally {
      setBusy(null);
    }
  };

  const demo = data?.cfg.mode === 'demo' && !!api.demoRenewal;

  return (
    <AdminFrame>
      <AdminHead title="Members">
        {data && <span className={`badge ${MODE[data.cfg.mode].cls}`}>{MODE[data.cfg.mode].label}</span>}
      </AdminHead>
      {error && <ErrorState message={error} onRetry={reload} />}
      {!data && !error && <div className="card"><CardSkel lines={6} /></div>}
      {data && (
        <div className="stack members-page">
          <section className="card" style={{ padding: 0 }} aria-label="Members">
            {data.members.length === 0 ? (
              <div style={{ padding: 'var(--s5)' }}><Empty>No members yet. They appear here when a client joins.</Empty></div>
            ) : (
              <>
                <div className="table-scroll only-wide">
                  <table className="table">
                    <thead>
                      <tr>
                        <th>Member</th><th>Status</th><th>Paid until</th><th>Renews</th><th>Paid months</th><th>Offers</th><th><span className="sr-only">Actions</span></th>
                      </tr>
                    </thead>
                    <tbody>
                      {data.members.map((m) => (
                        <tr key={m.user.id}>
                          <td><Link to={`/admin/clients/${m.user.id}`}><strong>{m.user.name}</strong></Link><div className="muted small">{m.user.email}</div></td>
                          <td><StatusBadge s={m.membership.status} /></td>
                          <td className="num">{m.membership.paidUntil ? formatDay(m.membership.paidUntil) : 'None'}</td>
                          <td className="nw">{m.membership.renews ? 'Yes' : 'No'}</td>
                          <td className="num">{m.membership.paidMonths}</td>
                          <td className="nw">{m.membership.offersOptIn ? 'Opted in' : 'No'}</td>
                          <td><Actions m={m} demo={demo} busy={busy} run={run} /></td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
                <div className="only-narrow" style={{ padding: 'var(--s3)' }}><ul className="a-list">
                  {data.members.map((m) => (
                    <li key={m.user.id} className="card card-tight stack">
                      <div className="row">
                        <strong>{m.user.name}</strong>
                        <span className="spacer" />
                        <StatusBadge s={m.membership.status} />
                      </div>
                      <div className="small silver num">
                        {m.membership.paidUntil ? `Until ${formatDay(m.membership.paidUntil)}` : 'No paid month'} · {m.membership.renews ? 'renews' : 'does not renew'} · {m.membership.paidMonths} paid · offers {m.membership.offersOptIn ? 'on' : 'off'}
                      </div>
                      <Actions m={m} demo={demo} busy={busy} run={run} />
                    </li>
                  ))}
                </ul></div>
              </>
            )}
          </section>

          <SettingsCard cfg={data.cfg} onSaved={reload} show={show} />

          <section className="card" aria-label="Payment events">
            <h2 className="a-h">Payment events</h2>
            {data.events.length === 0 ? (
              <Empty>No payment events yet.</Empty>
            ) : (
              <>
                <div className="table-scroll only-wide">
                  <table className="table">
                    <thead><tr><th>When</th><th>Event</th><th>Client</th><th>Amount</th><th>Outcome</th><th>Note</th></tr></thead>
                    <tbody>
                      {data.events.map((e) => (
                        <tr key={e.id}>
                          <td className="num nowrap">{formatDayTime(e.receivedAt)}</td>
                          <td><span className="pe-mono">{e.type}</span>{e.reference && <div className="pe-mono muted">{e.reference}</div>}</td>
                          <td>{e.userId ? data.names.get(e.userId) ?? e.userId : ''}</td>
                          <td className="num">{e.amountZar !== undefined ? formatRand(e.amountZar) : ''}</td>
                          <td><span className={`badge ${OUTCOME[e.outcome]}`}>{e.outcome}</span></td>
                          <td className="small muted">{e.note}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
                <div className="only-narrow"><ul className="a-list">
                  {data.events.map((e) => (
                    <li key={e.id} className="card card-tight stack">
                      <div className="row"><span className="pe-mono">{e.type}</span><span className="spacer" /><span className={`badge ${OUTCOME[e.outcome]}`}>{e.outcome}</span></div>
                      <div className="small silver num">{formatDayTime(e.receivedAt)}{e.userId ? ` · ${data.names.get(e.userId) ?? e.userId}` : ''}{e.amountZar !== undefined ? ` · ${formatRand(e.amountZar)}` : ''}</div>
                      {e.note && <div className="small muted">{e.note}</div>}
                    </li>
                  ))}
                </ul></div>
              </>
            )}
          </section>
        </div>
      )}
      {node}
    </AdminFrame>
  );
}

function Actions({ m, demo, busy, run }: { m: MemberSummary; demo: boolean; busy: string | null; run: (key: string, fn: () => Promise<unknown>, ok: string) => Promise<void> }) {
  const s = m.membership.status;
  const id = m.user.id;
  const canLink = s === 'attention' || s === 'active';
  const canRenew = (s === 'active' || s === 'attention' || s === 'lapsed') && m.membership.renews;
  const off = busy !== null;
  return (
    <div className="row members-actions">
      <button
        type="button" className="btn btn-ghost btn-sm" disabled={!canLink || off}
        title={canLink ? undefined : 'Only for a member with a card on file'}
        onClick={() => void run(`link-${id}`, () => api.adminSendCardUpdateLink(id), 'Card-update link sent.')}
      >
        Send card-update link
      </button>
      {demo && (
        <>
          <button type="button" className="btn btn-ghost btn-sm" disabled={!canRenew || off} onClick={() => void run(`ok-${id}`, () => api.demoRenewal!(id, 'success'), 'Renewal simulated.')}>
            Simulate renewal
          </button>
          <button type="button" className="btn btn-ghost btn-sm" disabled={!canRenew || off} onClick={() => void run(`bad-${id}`, () => api.demoRenewal!(id, 'failed'), 'Failed renewal simulated.')}>
            Simulate failed renewal
          </button>
        </>
      )}
    </div>
  );
}

function SettingsCard({ cfg, onSaved, show }: { cfg: PaymentConfig; onSaved: () => void; show: (t: string, bad?: boolean) => void }) {
  const [discount, setDiscount] = useState(String(cfg.membership.discountPercent));
  const [months, setMonths] = useState(String(cfg.membership.memberPriceAfterPaidMonths));
  const [saving, setSaving] = useState(false);
  const dNum = Number(discount);
  const mNum = Number(months);
  const dBad = discount.trim() === '' || !Number.isInteger(dNum) || dNum < 0 || dNum > 50;
  const mBad = months.trim() === '' || !Number.isInteger(mNum) || mNum < 1 || mNum > 12;
  const dirty = dNum !== cfg.membership.discountPercent || mNum !== cfg.membership.memberPriceAfterPaidMonths;
  const example = useMemo(() => Math.round((2500 * (100 - (dBad ? 0 : dNum))) / 100), [dBad, dNum]);

  const save = async () => {
    setSaving(true);
    try {
      await api.adminUpdatePaymentSettings({ discountPercent: dNum, memberPriceAfterPaidMonths: mNum });
      show('Member price settings saved.');
      onSaved();
    } catch (e) {
      show(errText(e), true);
    } finally {
      setSaving(false);
    }
  };

  return (
    <section className="card" aria-label="Member price settings">
      <h2 className="a-h">Member price settings</h2>
      <p className="small muted measure">Example values. Ivan must decide the real discount and how many paid months come first.</p>
      <div className="row" style={{ alignItems: 'flex-start', gap: 'var(--s5)' }}>
        <div className="field" style={{ width: 200 }}>
          <label htmlFor="disc">Discount on packs, percent (0 to 50)</label>
          <input id="disc" className="input" type="number" inputMode="numeric" min={0} max={50} step={1} value={discount} onChange={(e) => setDiscount(e.target.value)} aria-invalid={dBad} aria-describedby="disc-hint" />
          <span id="disc-hint" className={`tiny ${dBad ? 'error-text' : 'muted'}`}>{dBad ? 'Whole number from 0 to 50.' : `A R2,500 pack costs ${formatRand(example)} for a member.`}</span>
        </div>
        <div className="field" style={{ width: 240 }}>
          <label htmlFor="mths">Member price after N paid months (1 to 12)</label>
          <input id="mths" className="input" type="number" inputMode="numeric" min={1} max={12} step={1} value={months} onChange={(e) => setMonths(e.target.value)} aria-invalid={mBad} aria-describedby="mths-hint" />
          <span id="mths-hint" className={`tiny ${mBad ? 'error-text' : 'muted'}`}>{mBad ? 'Whole number from 1 to 12.' : '1 means from the first payment.'}</span>
        </div>
      </div>
      <div className="row" style={{ marginTop: 'var(--s4)' }}>
        <button type="button" className="btn btn-red" disabled={dBad || mBad || !dirty || saving} onClick={() => void save()}>{saving ? 'Saving' : 'Save settings'}</button>
      </div>
    </section>
  );
}
