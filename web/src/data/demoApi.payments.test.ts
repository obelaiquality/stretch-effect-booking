// Deterministic tests of the demo payments logic (docs/PAYMENTS.md): member price, one load per reference,
// membership states, cancel, renewal, consent, events.
import { afterAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { addMonths, demoApi, demoStore, demoTotpCode, memberPriceOf, OFFERS_CONSENT_TEXT } from './demoApi';
import { ApiError } from '../domain/types';

const NOW = Date.parse('2026-11-09T08:00:00.000Z');
const D = 86_400_000;
const PW = 'stretch123';
const st = () => demoStore.getState();

async function code(p: Promise<unknown>): Promise<string> {
  try { await p; } catch (e) { expect(e).toBeInstanceOf(ApiError); return (e as ApiError).code; }
  return 'NO_ERROR';
}
const asClient = async (email = 'thandi@example.com') => { await demoApi.logout(); const r = await demoApi.login(email, PW); return r.user!; };
const asOwner = async () => { await demoApi.logout(); await demoApi.login('ivan@example.com', PW); return demoApi.verifyTotp(demoTotpCode()); };
const balance = (id: string) => demoStore.balance(id);
const THANDI = 'u_thandi';
const SIPHO = 'u_sipho';

beforeEach(async () => {
  vi.useFakeTimers({ toFake: ['Date'] });
  vi.setSystemTime(NOW);
  await demoApi.demoReset!();
});
afterAll(() => vi.useRealTimers());

describe('pure helpers', () => {
  it('member price rounds half up from the discount', () => {
    expect(memberPriceOf(2500, 10)).toBe(2250);
    expect(memberPriceOf(550, 10)).toBe(495);
    expect(memberPriceOf(4500, 10)).toBe(4050);
    expect(memberPriceOf(555, 10)).toBe(500); // 499.5 rounds up
    expect(memberPriceOf(100, 0)).toBe(100);
    expect(memberPriceOf(100, 50)).toBe(50);
  });
  it('addMonths clamps to the end of a shorter month', () => {
    const iso = (ms: number) => new Date(ms).toISOString();
    expect(iso(addMonths(Date.UTC(2027, 0, 31, 8), 1))).toBe('2027-02-28T08:00:00.000Z');
    expect(iso(addMonths(Date.UTC(2028, 0, 31, 8), 1))).toBe('2028-02-29T08:00:00.000Z');
    expect(iso(addMonths(Date.UTC(2026, 11, 15, 8), 1))).toBe('2027-01-15T08:00:00.000Z');
    expect(iso(addMonths(Date.UTC(2026, 10, 30, 8), 3))).toBe('2027-02-28T08:00:00.000Z');
    expect(iso(addMonths(Date.UTC(2026, 10, 9, 8), 0))).toBe('2026-11-09T08:00:00.000Z');
  });
});

describe('paymentConfig', () => {
  it('describes demo mode with example business details and the exact consent text', async () => {
    const c = await demoApi.paymentConfig();
    expect(c).toMatchObject({
      mode: 'demo', onlinePayments: true,
      membership: { enabled: true, priceZar: 80, discountPercent: 10, memberPriceAfterPaidMonths: 1 },
      offersConsentText: 'Send me member offers and news by email. I can unsubscribe at any time.', offersConsentVersion: 'v1',
    });
    expect(OFFERS_CONSENT_TEXT).toBe(c.offersConsentText);
    expect(c.business.email).toMatch(/@example\.com$/);
    for (const v of [c.business.name, c.business.phone, c.business.address]) expect(v).toContain('(example)');
  });
});

describe('packages and the member price', () => {
  it('lists the member price from the discount setting', async () => {
    const p = await demoApi.packages();
    expect(p.map((x) => x.memberPriceZar)).toEqual([495, 2250, 4050]);
    await asOwner();
    await demoApi.adminUpdatePaymentSettings({ discountPercent: 20 });
    expect((await demoApi.packages()).map((x) => x.memberPriceZar)).toEqual([440, 2000, 3600]);
  });
  it('a non-member pays the full price, online and manual, and the request records how it was made', async () => {
    await asClient();
    expect((await demoApi.myMembership()).memberPriceActive).toBe(false);
    const { reference } = await demoApi.startPackCheckout('five');
    expect((await demoApi.demoCheckout!(reference)).amountZar).toBe(2500);
    const reqs = await demoApi.myPackRequests();
    expect(reqs[0]).toMatchObject({ priceZar: 2500, status: 'pending', payMethod: 'online' });
    const manual = await demoApi.requestPack('five');
    expect(manual).toMatchObject({ priceZar: 2500, payMethod: 'manual' });
  });
  it('a current member with enough paid months pays the member price', async () => {
    await asClient('sipho@example.com');
    expect((await demoApi.myMembership()).memberPriceActive).toBe(true);
    const { reference } = await demoApi.startPackCheckout('five');
    expect((await demoApi.demoCheckout!(reference)).amountZar).toBe(2250);
    expect((await demoApi.myPackRequests())[0].priceZar).toBe(2250);
    expect((await demoApi.requestPack('ten')).priceZar).toBe(4050);
  });
  it('memberPriceAfterPaidMonths: not active until that many months are paid', async () => {
    await asOwner();
    await demoApi.adminUpdatePaymentSettings({ memberPriceAfterPaidMonths: 4 });
    await asClient('sipho@example.com'); // 3 paid months
    expect((await demoApi.myMembership()).memberPriceActive).toBe(false);
    expect((await demoApi.demoCheckout!((await demoApi.startPackCheckout('five')).reference)).amountZar).toBe(2500);
    await asOwner();
    await demoApi.demoRenewal!(SIPHO, 'success'); // month 4
    await asClient('sipho@example.com');
    expect((await demoApi.myMembership()).memberPriceActive).toBe(true);
    expect((await demoApi.demoCheckout!((await demoApi.startPackCheckout('five')).reference)).amountZar).toBe(2250);
  });
  it('the boundary is exact: paidMonths equal to the setting counts', async () => {
    await asOwner();
    await demoApi.adminUpdatePaymentSettings({ memberPriceAfterPaidMonths: 3 });
    await asClient('sipho@example.com');
    expect((await demoApi.myMembership()).memberPriceActive).toBe(true);
  });
  it('the member price stops at paidUntil', async () => {
    await asClient('sipho@example.com');
    const until = Date.parse((await demoApi.myMembership()).paidUntil!);
    vi.setSystemTime(until - 1);
    expect((await demoApi.myMembership()).memberPriceActive).toBe(true);
    vi.setSystemTime(until);
    expect((await demoApi.myMembership()).memberPriceActive).toBe(false);
  });
  it('the discount is applied at checkout time using the current setting', async () => {
    await asOwner();
    await demoApi.adminUpdatePaymentSettings({ discountPercent: 0 });
    await asClient('sipho@example.com');
    expect((await demoApi.demoCheckout!((await demoApi.startPackCheckout('five')).reference)).amountZar).toBe(2500);
  });
  it('unknown package and signed-out calls are refused', async () => {
    await asClient();
    expect(await code(demoApi.startPackCheckout('nope'))).toBe('not_found');
    await demoApi.logout();
    expect(await code(demoApi.startPackCheckout('five'))).toBe('unauthorized');
    expect(await code(demoApi.myMembership())).toBe('unauthorized');
  });
});

describe('pack checkout: the amount never comes from the caller, sessions load once', () => {
  it('ignores extra fields a caller smuggles in', async () => {
    await asClient();
    const evil = demoApi.startPackCheckout as unknown as (id: string, amount: number) => Promise<{ reference: string }>;
    const { reference } = await evil('five', 1);
    expect((await demoApi.demoCheckout!(reference)).amountZar).toBe(2500);
  });
  it('success loads the sessions with the PAYSTACK- reference, once', async () => {
    await asClient();
    const before = balance(THANDI);
    const { reference, checkoutUrl } = await demoApi.startPackCheckout('five');
    expect(checkoutUrl).toBe(`#/demo-checkout/${reference}`);
    expect(reference).toMatch(/^se_[0-9a-f]{24}$/);
    expect(balance(THANDI)).toBe(before);
    expect(await demoApi.demoCompleteCheckout!(reference, 'success')).toEqual({ returnTo: '/app/packs?payment=success' });
    expect(balance(THANDI)).toBe(before + 5);
    const pr = (await demoApi.myPackRequests())[0];
    expect(pr).toMatchObject({ status: 'paid', paymentReference: `PAYSTACK-${reference}`, payMethod: 'online' });
    expect(st().ledger.filter((l) => l.note?.includes(`PAYSTACK-${reference}`))).toHaveLength(1);
    // second completion, either outcome, is a no-op
    expect(await demoApi.demoCompleteCheckout!(reference, 'success')).toEqual({ returnTo: '/app/packs?payment=success' });
    expect(await demoApi.demoCompleteCheckout!(reference, 'failed')).toEqual({ returnTo: '/app/packs?payment=success' });
    expect(balance(THANDI)).toBe(before + 5);
    expect((await demoApi.myPackRequests())[0].status).toBe('paid');
    expect((await demoApi.demoCheckout!(reference)).status).toBe('success');
  });
  it('a declined card loads nothing and cancels the open request; a later success is a no-op', async () => {
    await asClient();
    const before = balance(THANDI);
    const { reference } = await demoApi.startPackCheckout('ten');
    expect(await demoApi.demoCompleteCheckout!(reference, 'failed')).toEqual({ returnTo: '/app/packs?payment=failed' });
    expect(balance(THANDI)).toBe(before);
    expect((await demoApi.myPackRequests())[0].status).toBe('cancelled');
    expect((await demoApi.demoCheckout!(reference)).status).toBe('failed');
    expect(await demoApi.demoCompleteCheckout!(reference, 'success')).toEqual({ returnTo: '/app/packs?payment=failed' });
    expect(balance(THANDI)).toBe(before);
  });
  it('if the owner marked the request paid first, the online success loads nothing more', async () => {
    await asClient();
    const before = balance(THANDI);
    const { reference } = await demoApi.startPackCheckout('five');
    const prId = (await demoApi.myPackRequests())[0].id;
    await asOwner();
    await demoApi.adminMarkPackPaid(prId, 'EFT-1234');
    await asClient();
    await demoApi.demoCompleteCheckout!(reference, 'success');
    expect(balance(THANDI)).toBe(before + 5);
    const ev = (await (async () => { await asOwner(); return demoApi.adminPaymentEvents(5); })())[0];
    expect(ev).toMatchObject({ reference, outcome: 'ignored' });
  });
  it("another client's reference and unknown references are not found", async () => {
    await asClient();
    const { reference } = await demoApi.startPackCheckout('five');
    await asClient('ruan@example.com');
    expect(await code(demoApi.demoCheckout!(reference))).toBe('not_found');
    expect(await code(demoApi.demoCompleteCheckout!(reference, 'success'))).toBe('not_found');
    expect(await code(demoApi.demoCheckout!('se_unknown'))).toBe('not_found');
    expect(balance('u_ruan')).toBe(0);
  });
});

describe('membership', () => {
  it('non-member is none; the seed member is active with a card', async () => {
    await asClient();
    expect(await demoApi.myMembership()).toMatchObject({ status: 'none', priceZar: 80, renews: false, paidMonths: 0, memberPriceActive: false, offersOptIn: false });
    await asClient('sipho@example.com');
    expect(await demoApi.myMembership()).toMatchObject({ status: 'active', renews: true, paidMonths: 3, cardLast4: '4242', offersOptIn: true, memberPriceActive: true });
  });
  it('checkout needs acceptTerms === true and does not change a membership until it is paid', async () => {
    await asClient();
    expect(await code(demoApi.startMembershipCheckout({ acceptTerms: false, offersOptIn: true }))).toBe('validation');
    expect(await code(demoApi.startMembershipCheckout({} as never))).toBe('validation');
    expect(st().offers[THANDI]).toBeUndefined();
    const { reference } = await demoApi.startMembershipCheckout({ acceptTerms: true, offersOptIn: false });
    const m = await demoApi.myMembership();
    expect(m).toMatchObject({ status: 'pending', memberPriceActive: false });
    expect(m.paidUntil).toBeUndefined();
    expect(await demoApi.demoCheckout!(reference)).toMatchObject({ kind: 'membership', amountZar: 80, status: 'pending' });
  });
  it('a paid first month makes an active member for one calendar month', async () => {
    await asClient();
    const { reference } = await demoApi.startMembershipCheckout({ acceptTerms: true, offersOptIn: false });
    expect(await demoApi.demoCompleteCheckout!(reference, 'success')).toEqual({ returnTo: '/app/membership?payment=success' });
    const m = await demoApi.myMembership();
    expect(m).toMatchObject({ status: 'active', renews: true, paidMonths: 1, cardLast4: '4242', memberPriceActive: true });
    expect(m.startedAt).toBe(new Date(NOW).toISOString());
    expect(m.paidUntil).toBe(new Date(addMonths(NOW, 1)).toISOString());
    // second completion changes nothing
    await demoApi.demoCompleteCheckout!(reference, 'success');
    expect((await demoApi.myMembership()).paidMonths).toBe(1);
  });
  it('a declined first payment leaves the person a non-member', async () => {
    await asClient();
    const { reference } = await demoApi.startMembershipCheckout({ acceptTerms: true, offersOptIn: false });
    expect(await demoApi.demoCompleteCheckout!(reference, 'failed')).toEqual({ returnTo: '/app/membership?payment=failed' });
    const m = await demoApi.myMembership();
    expect(m.memberPriceActive).toBe(false);
    expect(m.paidMonths).toBe(0);
    expect(m.status).toBe('pending'); // the checkout was started; no money, no access
  });
  it('an active or attention member cannot start a second membership', async () => {
    await asClient('sipho@example.com');
    expect(await code(demoApi.startMembershipCheckout({ acceptTerms: true, offersOptIn: false }))).toBe('conflict');
    await asOwner();
    await demoApi.demoRenewal!(SIPHO, 'failed');
    await asClient('sipho@example.com');
    expect(await code(demoApi.startMembershipCheckout({ acceptTerms: true, offersOptIn: false }))).toBe('conflict');
  });
  it('cancel keeps access until paidUntil, then lapses; cancel twice is harmless', async () => {
    await asClient('sipho@example.com');
    const before = await demoApi.myMembership();
    const m = await demoApi.cancelMembership();
    expect(m).toMatchObject({ status: 'cancelled', renews: false, memberPriceActive: true, paidUntil: before.paidUntil, paidMonths: 3 });
    expect(await demoApi.cancelMembership()).toMatchObject({ status: 'cancelled' });
    const until = Date.parse(before.paidUntil!);
    vi.setSystemTime(until - 1);
    expect(await demoApi.myMembership()).toMatchObject({ status: 'cancelled', memberPriceActive: true });
    expect((await demoApi.demoCheckout!((await demoApi.startPackCheckout('five')).reference)).amountZar).toBe(2250);
    vi.setSystemTime(until);
    expect(await demoApi.myMembership()).toMatchObject({ status: 'lapsed', memberPriceActive: false, renews: false });
  });
  it('cancel is refused for non-members', async () => {
    await asClient();
    expect(await code(demoApi.cancelMembership())).toBe('conflict');
  });
  it('an active member who is not renewed lapses 3 days after paidUntil, not before', async () => {
    await asClient('sipho@example.com');
    const until = Date.parse((await demoApi.myMembership()).paidUntil!);
    vi.setSystemTime(until + 3 * D - 1);
    expect(await demoApi.myMembership()).toMatchObject({ status: 'active', memberPriceActive: false });
    vi.setSystemTime(until + 3 * D);
    expect(await demoApi.myMembership()).toMatchObject({ status: 'lapsed', memberPriceActive: false });
  });
  it('rejoining after a lapse starts again at one paid month; rejoining while cancelled keeps the count', async () => {
    await asClient('sipho@example.com');
    await demoApi.cancelMembership();
    const until = Date.parse((await demoApi.myMembership()).paidUntil!);
    // rejoin while time is left
    vi.setSystemTime(until - 2 * D);
    let { reference } = await demoApi.startMembershipCheckout({ acceptTerms: true, offersOptIn: false });
    await demoApi.demoCompleteCheckout!(reference, 'success');
    let m = await demoApi.myMembership();
    expect(m).toMatchObject({ status: 'active', paidMonths: 4, renews: true });
    expect(m.paidUntil).toBe(new Date(addMonths(until, 1)).toISOString());
    // cancel, let it lapse, rejoin
    await demoApi.cancelMembership();
    vi.setSystemTime(Date.parse(m.paidUntil!) + 10 * D);
    expect((await demoApi.myMembership()).status).toBe('lapsed');
    ({ reference } = await demoApi.startMembershipCheckout({ acceptTerms: true, offersOptIn: false }));
    await demoApi.demoCompleteCheckout!(reference, 'success');
    m = await demoApi.myMembership();
    expect(m).toMatchObject({ status: 'active', paidMonths: 1 });
    expect(Date.parse(m.startedAt!)).toBe(Date.now());
    expect(m.paidUntil).toBe(new Date(addMonths(Date.now(), 1)).toISOString());
  });
  it('the card-update link exists for members only', async () => {
    await asClient();
    expect(await code(demoApi.membershipCardUpdateLink())).toBe('conflict');
    await asClient('sipho@example.com');
    expect(await demoApi.membershipCardUpdateLink()).toEqual({ url: '#/app/membership?card=updated' });
    await demoApi.cancelMembership();
    expect((await demoApi.membershipCardUpdateLink()).url).toContain('membership');
    vi.setSystemTime(NOW + 60 * D);
    expect(await code(demoApi.membershipCardUpdateLink())).toBe('conflict'); // lapsed
  });
});

describe('renewals (owner simulation)', () => {
  it('a renewal extends from max(paidUntil, now) and adds a paid month', async () => {
    await asOwner();
    const before = (await demoApi.adminMembers()).find((m) => m.user.id === SIPHO)!.membership;
    const m = await demoApi.demoRenewal!(SIPHO, 'success');
    expect(m).toMatchObject({ status: 'active', paidMonths: 4 });
    expect(m.paidUntil).toBe(new Date(addMonths(Date.parse(before.paidUntil!), 1)).toISOString());
    expect(m.startedAt).toBe(before.startedAt);
  });
  it('a late renewal (inside the 3 days) extends from now', async () => {
    await asOwner();
    const until = Date.parse((await demoApi.adminMembers()).find((x) => x.user.id === SIPHO)!.membership.paidUntil!);
    vi.setSystemTime(until + 2 * D);
    const m = await demoApi.demoRenewal!(SIPHO, 'success');
    expect(m.paidUntil).toBe(new Date(addMonths(until + 2 * D, 1)).toISOString());
    expect(m.status).toBe('active');
  });
  it('a failed renewal puts the member in attention but keeps access until paidUntil', async () => {
    await asOwner();
    const m = await demoApi.demoRenewal!(SIPHO, 'failed');
    expect(m).toMatchObject({ status: 'attention', renews: true, memberPriceActive: true, paidMonths: 3 });
    expect(m.lastFailureAt).toBe(new Date(NOW).toISOString());
    // card fixed: next renewal clears it and clears nothing else wrongly
    const ok = await demoApi.demoRenewal!(SIPHO, 'success');
    expect(ok.status).toBe('active');
    expect(ok.paidMonths).toBe(4);
  });
  it('an attention member who never fixes the card lapses after the grace days', async () => {
    await asOwner();
    await demoApi.demoRenewal!(SIPHO, 'failed');
    const until = Date.parse((await demoApi.adminMembers()).find((x) => x.user.id === SIPHO)!.membership.paidUntil!);
    vi.setSystemTime(until + 3 * D);
    expect((await demoApi.adminMembers()).find((x) => x.user.id === SIPHO)!.membership.status).toBe('lapsed');
    // a paid renewal (card fixed) brings a lapsed-but-renewing member back
    const m = await demoApi.demoRenewal!(SIPHO, 'success');
    expect(m).toMatchObject({ status: 'active', paidMonths: 4 });
    expect(m.paidUntil).toBe(new Date(addMonths(until + 3 * D, 1)).toISOString());
  });
  it('renewal is ignored for non-members, pending and cancelled members, and logged as ignored', async () => {
    await asClient();
    await demoApi.startMembershipCheckout({ acceptTerms: true, offersOptIn: false });
    await asOwner();
    expect((await demoApi.demoRenewal!(THANDI, 'success')).status).toBe('pending');
    expect((await demoApi.demoRenewal!('u_ruan', 'failed')).status).toBe('none');
    await asClient('sipho@example.com');
    await demoApi.cancelMembership();
    await asOwner();
    const m = await demoApi.demoRenewal!(SIPHO, 'success');
    expect(m).toMatchObject({ status: 'cancelled', paidMonths: 3 });
    const ev = (await demoApi.adminPaymentEvents(4)).filter((e) => e.type !== 'subscription.disable');
    expect(ev.map((e) => [e.type, e.outcome, e.userId])).toEqual([
      ['charge.success', 'ignored', SIPHO], ['invoice.payment_failed', 'ignored', 'u_ruan'], ['charge.success', 'ignored', THANDI],
    ]);
  });
});

describe('offers consent', () => {
  it('opt-in at checkout stores time, source and version; unticked stores nothing', async () => {
    await asClient();
    await demoApi.startMembershipCheckout({ acceptTerms: true, offersOptIn: false });
    expect(st().offers[THANDI]).toBeUndefined();
    await demoApi.startMembershipCheckout({ acceptTerms: true, offersOptIn: true });
    expect(st().offers[THANDI]).toEqual({ optedIn: true, optInAt: new Date(NOW).toISOString(), source: 'membership_checkout', version: 'v1' });
    expect(await demoApi.myMembership()).toMatchObject({ offersOptIn: true, offersOptInAt: new Date(NOW).toISOString() });
  });
  it('offersOptIn must be exactly true to count', async () => {
    await asClient();
    await demoApi.startMembershipCheckout({ acceptTerms: true, offersOptIn: 'yes' as never });
    expect(st().offers[THANDI]).toBeUndefined();
  });
  it('the toggle stores the time and source; opting out stores the time and keeps the proof of the opt-in', async () => {
    await asClient();
    expect((await demoApi.setOffersOptIn(true)).offersOptIn).toBe(true);
    expect(st().offers[THANDI]).toEqual({ optedIn: true, optInAt: new Date(NOW).toISOString(), source: 'account_settings', version: 'v1' });
    vi.setSystemTime(NOW + D);
    const out = await demoApi.setOffersOptIn(false);
    expect(out.offersOptIn).toBe(false);
    expect(out.offersOptInAt).toBeUndefined();
    expect(st().offers[THANDI]).toEqual({
      optedIn: false, optInAt: new Date(NOW).toISOString(), source: 'account_settings', version: 'v1', optOutAt: new Date(NOW + D).toISOString(),
    });
    vi.setSystemTime(NOW + 2 * D);
    await demoApi.setOffersOptIn(true);
    expect(st().offers[THANDI]).toEqual({ optedIn: true, optInAt: new Date(NOW + 2 * D).toISOString(), source: 'account_settings', version: 'v1' });
  });
  it('opting out when never opted in still records the time', async () => {
    await asClient();
    await demoApi.setOffersOptIn(false);
    expect(st().offers[THANDI]).toEqual({ optedIn: false, optOutAt: new Date(NOW).toISOString() });
  });
});

describe('owner views and settings', () => {
  it('owner-only methods refuse clients and signed-out callers', async () => {
    await asClient();
    expect(await code(demoApi.adminMembers())).toBe('forbidden');
    expect(await code(demoApi.adminPaymentEvents())).toBe('forbidden');
    expect(await code(demoApi.adminSendCardUpdateLink(SIPHO))).toBe('forbidden');
    expect(await code(demoApi.adminUpdatePaymentSettings({ discountPercent: 5 }))).toBe('forbidden');
    expect(await code(demoApi.demoRenewal!(SIPHO, 'success'))).toBe('forbidden');
    await demoApi.logout();
    expect(await code(demoApi.adminMembers())).toBe('unauthorized');
  });
  it('lists members with a record, sorted by name, without password hashes', async () => {
    await asClient();
    await demoApi.startMembershipCheckout({ acceptTerms: true, offersOptIn: false });
    await asOwner();
    const list = await demoApi.adminMembers();
    expect(list.map((m) => [m.user.name, m.membership.status])).toEqual([['Sipho Dlamini', 'active'], ['Thandi Mokoena', 'pending']]);
    expect(JSON.stringify(list)).not.toContain('passwordHash');
  });
  it('card-update link: only for members, once per 24 hours, logged', async () => {
    await asOwner();
    expect(await code(demoApi.adminSendCardUpdateLink('u_ruan'))).toBe('conflict');
    await demoApi.adminSendCardUpdateLink(SIPHO);
    expect(await code(demoApi.adminSendCardUpdateLink(SIPHO))).toBe('rate_limited');
    vi.setSystemTime(NOW + 24 * 3600000 - 1);
    expect(await code(demoApi.adminSendCardUpdateLink(SIPHO))).toBe('rate_limited');
    vi.setSystemTime(NOW + 24 * 3600000);
    await demoApi.adminSendCardUpdateLink(SIPHO);
    const ev = await demoApi.adminPaymentEvents(10);
    expect(ev.filter((e) => e.type === 'card_link.sent')).toHaveLength(2);
  });
  it('settings: ranges 0-50 and 1-12, whole numbers, partial patches, returned as config', async () => {
    await asOwner();
    for (const bad of [-1, 51, 1.5, NaN]) expect(await code(demoApi.adminUpdatePaymentSettings({ discountPercent: bad }))).toBe('validation');
    for (const bad of [0, 13, 2.5, NaN]) expect(await code(demoApi.adminUpdatePaymentSettings({ memberPriceAfterPaidMonths: bad }))).toBe('validation');
    expect((await demoApi.paymentConfig()).membership).toMatchObject({ discountPercent: 10, memberPriceAfterPaidMonths: 1 });
    const a = await demoApi.adminUpdatePaymentSettings({ discountPercent: 0 });
    expect(a.membership).toMatchObject({ discountPercent: 0, memberPriceAfterPaidMonths: 1 });
    const b = await demoApi.adminUpdatePaymentSettings({ discountPercent: 50, memberPriceAfterPaidMonths: 12 });
    expect(b.membership).toMatchObject({ discountPercent: 50, memberPriceAfterPaidMonths: 12 });
    const c = await demoApi.adminUpdatePaymentSettings({ memberPriceAfterPaidMonths: 1 });
    expect(c.membership).toMatchObject({ discountPercent: 50, memberPriceAfterPaidMonths: 1 });
    // a rejected patch changes nothing
    expect(await code(demoApi.adminUpdatePaymentSettings({ discountPercent: 20, memberPriceAfterPaidMonths: 99 }))).toBe('validation');
    expect((await demoApi.paymentConfig()).membership.discountPercent).toBe(50);
  });
});

describe('payment events', () => {
  it('logs applied, duplicate and ignored outcomes, newest first, and honours the limit', async () => {
    await asClient();
    const { reference } = await demoApi.startPackCheckout('five');
    await demoApi.demoCompleteCheckout!(reference, 'success');
    vi.setSystemTime(NOW + 1000);
    await demoApi.demoCompleteCheckout!(reference, 'success');
    await asOwner();
    const ev = await demoApi.adminPaymentEvents();
    expect(ev[0]).toMatchObject({ type: 'charge.success', reference, userId: THANDI, amountZar: 2500, outcome: 'duplicate' });
    expect(ev[1]).toMatchObject({ type: 'charge.success', reference, outcome: 'applied' });
    for (let i = 1; i < ev.length; i++) expect(ev[i - 1].receivedAt >= ev[i].receivedAt).toBe(true);
    expect(await demoApi.adminPaymentEvents(2)).toHaveLength(2);
    expect((await demoApi.adminPaymentEvents()).length).toBe(5); // 3 seeded + applied + duplicate
  });
  it('declines and failed renewals are applied events with the right type', async () => {
    await asClient();
    const { reference } = await demoApi.startPackCheckout('single');
    await demoApi.demoCompleteCheckout!(reference, 'failed');
    await asOwner();
    await demoApi.demoRenewal!(SIPHO, 'failed');
    const ev = await demoApi.adminPaymentEvents(2);
    expect(ev[0]).toMatchObject({ type: 'invoice.payment_failed', userId: SIPHO, outcome: 'applied' });
    expect(ev[1]).toMatchObject({ type: 'charge.failed', reference, userId: THANDI, amountZar: 550, outcome: 'applied' });
  });
  it('the log is capped at 200 rows', async () => {
    await asOwner();
    for (let i = 0; i < 205; i++) await demoApi.demoRenewal!('u_ruan', 'success');
    expect(st().paymentEvents).toHaveLength(200);
  });
  it('is a copy: changing a returned row does not change the store', async () => {
    await asOwner();
    (await demoApi.adminPaymentEvents(1))[0].outcome = 'rejected';
    expect((await demoApi.adminPaymentEvents(1))[0].outcome).toBe('applied');
  });
});

describe('storage version', () => {
  it('seed state is version 2 and has the new tables', () => {
    expect(st().version).toBe(2);
    expect(st().memberships[SIPHO]).toBeTruthy();
    expect(st().memberships[THANDI]).toBeUndefined();
    expect(st().payment).toEqual({ discountPercent: 10, memberPriceAfterPaidMonths: 1 });
  });
});
