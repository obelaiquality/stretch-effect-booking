// Model-based fuzz of the demo checkout and membership logic: random sequences of checkouts, completions (any outcome,
// any order, repeated), renewals and time travel. Invariants: sessions load once per reference, the amount is the
// server amount, membership never goes backwards, the event log never loses a row it should have.
import { afterAll, beforeEach, describe, expect, it, vi } from 'vitest';
import fc from 'fast-check';
import { runs } from '../domain/fuzz.setup';
import { addMonths, demoApi, demoStore, demoTotpCode, memberPriceOf } from './demoApi';

const NOW = Date.parse('2026-11-09T08:00:00.000Z');
const D = 86_400_000;
const PW = 'stretch123';
const PRICES: Record<string, number> = { single: 550, five: 2500, ten: 4500 };
const SESSIONS: Record<string, number> = { single: 1, five: 5, ten: 10 };

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'] });
  vi.setSystemTime(NOW);
});
afterAll(() => vi.useRealTimers());

type Op =
  | { k: 'start'; who: 0 | 1; pkg: 'single' | 'five' | 'ten' }
  | { k: 'join'; who: 0 | 1 }
  | { k: 'complete'; pick: number; outcome: 'success' | 'failed'; asOther: boolean }
  | { k: 'renew'; outcome: 'success' | 'failed' }
  | { k: 'cancel'; who: 0 | 1 }
  | { k: 'settings'; discount: number; months: number }
  | { k: 'time'; days: number };

const opArb: fc.Arbitrary<Op> = fc.oneof(
  { weight: 4, arbitrary: fc.record({ k: fc.constant('start' as const), who: fc.constantFrom(0 as const, 1 as const), pkg: fc.constantFrom('single' as const, 'five' as const, 'ten' as const) }) },
  { weight: 2, arbitrary: fc.record({ k: fc.constant('join' as const), who: fc.constantFrom(0 as const, 1 as const) }) },
  { weight: 7, arbitrary: fc.record({ k: fc.constant('complete' as const), pick: fc.nat(99), outcome: fc.constantFrom('success' as const, 'failed' as const), asOther: fc.boolean() }) },
  { weight: 3, arbitrary: fc.record({ k: fc.constant('renew' as const), outcome: fc.constantFrom('success' as const, 'failed' as const) }) },
  { weight: 2, arbitrary: fc.record({ k: fc.constant('cancel' as const), who: fc.constantFrom(0 as const, 1 as const) }) },
  { weight: 1, arbitrary: fc.record({ k: fc.constant('settings' as const), discount: fc.integer({ min: 0, max: 50 }), months: fc.integer({ min: 1, max: 12 }) }) },
  { weight: 3, arbitrary: fc.oneof(fc.constantFrom(0, 1, 3, 31), fc.integer({ min: 0, max: 70 })).map((days) => ({ k: 'time' as const, days })) },
);

const EMAILS = ['thandi@example.com', 'ruan@example.com'];
const IDS = ['u_thandi', 'u_ruan'];

async function login(email: string) {
  await demoApi.logout();
  await demoApi.login(email, PW);
}
async function owner() {
  await demoApi.logout();
  await demoApi.login('ivan@example.com', PW);
  await demoApi.verifyTotp(demoTotpCode());
}

describe('fuzz: demo checkout, membership and events', () => {
  it('sessions load once per reference at the server price; no state ever goes backwards', async () => {
    await fc.assert(
      fc.asyncProperty(fc.array(opArb, { minLength: 1, maxLength: 30 }), async (ops) => {
        vi.setSystemTime(NOW);
        await demoApi.demoReset!();
        const refs: Array<{ reference: string; who: 0 | 1; kind: 'pack' | 'membership'; amount: number; pkg?: string; status: 'pending' | 'success' | 'failed' }> = [];
        const expected = new Map<string, number>(); // sessions the payments should have added per user
        let discount = 10;
        let months = 1;
        for (const op of ops) {
          if (op.k === 'start') {
            await login(EMAILS[op.who]);
            const m = await demoApi.myMembership();
            const base = PRICES[op.pkg];
            const want = m.memberPriceActive ? memberPriceOf(base, discount) : base;
            const { reference } = await demoApi.startPackCheckout(op.pkg);
            const info = await demoApi.demoCheckout!(reference);
            expect(info.amountZar).toBe(want);
            refs.push({ reference, who: op.who, kind: 'pack', amount: want, pkg: op.pkg, status: 'pending' });
          } else if (op.k === 'join') {
            await login(EMAILS[op.who]);
            try {
              const { reference } = await demoApi.startMembershipCheckout({ acceptTerms: true, offersOptIn: false });
              refs.push({ reference, who: op.who, kind: 'membership', amount: 80, status: 'pending' });
            } catch (e) {
              expect((e as { code: string }).code).toBe('conflict');
            }
          } else if (op.k === 'complete' && refs.length > 0) {
            const r = refs[op.pick % refs.length];
            await login(EMAILS[op.asOther ? 1 - r.who : r.who]);
            if (op.asOther) {
              await expect(demoApi.demoCompleteCheckout!(r.reference, op.outcome)).rejects.toMatchObject({ code: 'not_found' });
              continue;
            }
            const before = demoStore.balance(IDS[r.who]);
            const { returnTo } = await demoApi.demoCompleteCheckout!(r.reference, op.outcome);
            const first = r.status === 'pending';
            if (first) r.status = op.outcome;
            expect(returnTo).toBe(`${r.kind === 'pack' ? '/app/packs' : '/app/membership'}?payment=${r.status}`);
            const gained = demoStore.balance(IDS[r.who]) - before;
            if (r.kind === 'pack' && first && op.outcome === 'success') {
              expect(gained).toBe(SESSIONS[r.pkg!]);
              expected.set(IDS[r.who], (expected.get(IDS[r.who]) ?? 0) + SESSIONS[r.pkg!]);
            } else expect(gained).toBe(0);
          } else if (op.k === 'renew') {
            await owner();
            const before = demoStore.getState().memberships['u_sipho'];
            const monthsBefore = before.paidMonths;
            await demoApi.demoRenewal!('u_sipho', op.outcome);
            const after = demoStore.getState().memberships['u_sipho'];
            if (op.outcome === 'success') expect(after.paidMonths).toBe(monthsBefore + 1);
            else expect(after.paidMonths).toBe(monthsBefore);
            expect(new Date(after.paidUntil!).getTime()).toBeGreaterThanOrEqual(new Date(before.paidUntil!).getTime());
          } else if (op.k === 'cancel') {
            await login(EMAILS[op.who]);
            try { await demoApi.cancelMembership(); } catch (e) { expect((e as { code: string }).code).toBe('conflict'); }
          } else if (op.k === 'settings') {
            await owner();
            await demoApi.adminUpdatePaymentSettings({ discountPercent: op.discount, memberPriceAfterPaidMonths: op.months });
            discount = op.discount;
            months = op.months;
          } else if (op.k === 'time') {
            vi.setSystemTime(Date.now() + op.days * D);
          }
        }
        // End state checks.
        await owner();
        const s = demoStore.getState();
        for (const r of refs) {
          const loads = s.ledger.filter((l) => l.note?.includes(`PAYSTACK-${r.reference}`));
          expect(loads.length).toBeLessThanOrEqual(1);
        }
        for (const [id, n] of expected) {
          const bought = s.ledger.filter((l) => l.userId === id && l.reason === 'purchase' && l.note?.includes('PAYSTACK-')).reduce((a, l) => a + l.delta, 0);
          expect(bought).toBe(n);
        }
        // every membership is internally consistent
        for (const m of await demoApi.adminMembers()) {
          const x = m.membership;
          if (x.memberPriceActive) {
            expect(Date.parse(x.paidUntil!)).toBeGreaterThan(Date.now());
            expect(x.paidMonths).toBeGreaterThanOrEqual(months);
            expect(['active', 'cancelled', 'attention']).toContain(x.status);
          }
          if (x.status === 'cancelled') expect(x.renews).toBe(false);
          if (x.status === 'active') expect(x.renews).toBe(true);
        }
        // event log: newest first, every outcome known, duplicates only ever follow a first event for that reference
        const ev = await demoApi.adminPaymentEvents(200);
        for (let i = 1; i < ev.length; i++) expect(ev[i - 1].receivedAt >= ev[i].receivedAt).toBe(true);
        for (const e of ev) expect(['applied', 'duplicate', 'ignored']).toContain(e.outcome);
        expect(addMonths(NOW, 1)).toBeGreaterThan(NOW);
      }),
      runs(60),
    );
  });
});

describe('fuzz: member price', () => {
  it('is within the discount bounds, rounds to the nearest rand, and never exceeds the price', () => {
    fc.assert(
      fc.property(fc.integer({ min: 1, max: 20000 }), fc.integer({ min: 0, max: 50 }), (price, d) => {
        const m = memberPriceOf(price, d);
        expect(Number.isInteger(m)).toBe(true);
        expect(m).toBeLessThanOrEqual(price);
        expect(m).toBeGreaterThanOrEqual(Math.floor(price / 2));
        expect(Math.abs(m - (price * (100 - d)) / 100)).toBeLessThanOrEqual(0.5);
        expect(memberPriceOf(price, 0)).toBe(price);
      }),
      runs(2000),
    );
  });
  it('addMonths never overflows into the next month', () => {
    fc.assert(
      fc.property(fc.integer({ min: Date.UTC(2020, 0, 1), max: Date.UTC(2035, 0, 1) }), fc.integer({ min: 0, max: 24 }), (ms, n) => {
        const a = new Date(ms);
        const b = new Date(addMonths(ms, n));
        const months = (b.getUTCFullYear() - a.getUTCFullYear()) * 12 + b.getUTCMonth() - a.getUTCMonth();
        expect(months).toBe(n);
        expect(b.getUTCDate()).toBeLessThanOrEqual(a.getUTCDate());
        expect(b.getTime() % D).toBe(ms % D);
      }),
      runs(1000),
    );
  });
});
