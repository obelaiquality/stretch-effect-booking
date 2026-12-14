// Shared domain types. Both demoApi (browser) and httpApi (PHP backend) return these shapes.
// Times: ISO 8601 strings in UTC ("2026-11-09T06:00:00.000Z"). Display in Africa/Johannesburg.

export type Role = 'client' | 'owner';

export interface User {
  id: string;
  role: Role;
  name: string;
  email: string;
  phone?: string;
  createdAt: string;
  /** Owner only: 2FA enabled */
  totpEnabled?: boolean;
}

export type LedgerReason =
  | 'purchase'
  | 'booking'
  | 'cancel_refund'
  | 'owner_adjust'
  | 'chatgpt_adjust'
  | 'welcome_offer';

/** "How did you hear about us?" Keep in step with Router::HEARD_FROM on the server. */
export const HEARD_FROM = [
  { value: 'google', label: 'Google' },
  { value: 'ai_assistant', label: 'ChatGPT or another AI assistant' },
  { value: 'instagram', label: 'Instagram' },
  { value: 'friend', label: 'A friend' },
  { value: 'other', label: 'Other' },
] as const;
export type HeardFrom = (typeof HEARD_FROM)[number]['value'];

export interface LedgerEntry {
  id: string;
  userId: string;
  delta: number; // +n adds sessions, -n uses sessions
  reason: LedgerReason;
  note?: string;
  actor: string; // user id, or "chatgpt:<grantId>"
  createdAt: string;
}

export interface Package {
  id: 'single' | 'five' | 'ten' | string;
  name: string;
  sessions: number;
  priceZar: number;
  note?: string;
  /** Price for a member while the member price applies. Server-computed from the discount setting. */
  memberPriceZar?: number;
}

export type PackRequestStatus = 'pending' | 'paid' | 'cancelled';

export interface PackRequest {
  id: string;
  userId: string;
  packageId: string;
  sessions: number;
  priceZar: number;
  status: PackRequestStatus;
  createdAt: string;
  paidAt?: string;
  paymentReference?: string;
  /** 'manual' = EFT or card at the studio, owner marks it paid. 'online' = paid through the payment page. */
  payMethod?: 'manual' | 'online';
}

export type BookingStatus = 'confirmed' | 'cancelled' | 'completed' | 'no_show';
export type BookingSource = 'client' | 'owner' | 'chatgpt';

export interface Booking {
  id: string;
  userId: string;
  clientName: string;
  start: string; // UTC ISO
  end: string; // UTC ISO
  status: BookingStatus;
  createdBy: BookingSource;
  googleEventId?: string;
  cancelledAt?: string;
  cancelReason?: string;
  refunded?: boolean;
}

export interface Slot {
  start: string; // UTC ISO
  end: string; // UTC ISO
}

export interface BusyBlock {
  start: string;
  end: string;
  source: 'google' | 'booking';
  label?: string; // owner-only view, e.g. "Busy (Google Calendar)"
}

/** Weekday 0 = Sunday ... 6 = Saturday. Times are local "HH:MM" in Africa/Johannesburg. */
export interface WorkingDay {
  weekday: number;
  open: boolean;
  start: string; // "06:00"
  end: string; // "19:00"
}

export interface Settings {
  timezone: 'Africa/Johannesburg';
  sessionMinutes: number; // 60
  bufferMinutes: number; // 15
  slotStepMinutes: number; // 30
  bookingWindowDays: number; // 28
  minNoticeHours: number; // 12
  cancelFreeHours: number; // 24
  workingHours: WorkingDay[];
}

export interface ClientSummary {
  user: User;
  balance: number;
  upcoming: number; // count of upcoming confirmed bookings
  lastVisit?: string;
  pendingPacks: number;
  /** Owner view of one client only. */
  heardFrom?: HeardFrom;
}

export interface CalendarConnection {
  connected: boolean;
  accountEmail?: string;
  calendarId?: string;
  lastSyncAt?: string;
  mode: 'demo' | 'live';
}

export type Scope = 'bookings:read' | 'bookings:write' | 'clients:read' | 'credits:write';

export interface ConnectorGrant {
  id: string;
  clientName: string; // e.g. "ChatGPT"
  scopes: Scope[];
  createdAt: string;
  lastUsedAt?: string;
  revokedAt?: string;
}

export interface AuditEntry {
  id: string;
  at: string;
  grantId: string;
  tool: string;
  args: Record<string, unknown>; // redacted
  status: 'ok' | 'denied' | 'error' | 'rate_limited' | 'replayed';
  summary: string;
}

export interface BusinessSummary {
  period: 'week' | 'month';
  from: string;
  to: string;
  bookedSessions: number;
  completedSessions: number;
  cancelledSessions: number;
  freeSlotHours: number;
  creditsSold: number;
  newClients: number;
}

export class ApiError extends Error {
  constructor(
    public code:
      | 'unauthorized'
      | 'forbidden'
      | 'not_found'
      | 'validation'
      | 'conflict'
      | 'no_credits'
      | 'rate_limited'
      | 'server',
    message: string,
  ) {
    super(message);
  }
}

// ---------- Payments and membership (Paystack). Spec: docs/PAYMENTS.md ----------

/** none: never joined. pending: checkout started, not paid. active: paid, renews. cancelled: renewal stopped (member until paidUntil).
 *  attention: the last renewal charge failed, card update needed. lapsed: paidUntil passed. */
export type MembershipStatus = 'none' | 'pending' | 'active' | 'cancelled' | 'attention' | 'lapsed';

export interface Membership {
  status: MembershipStatus;
  /** Monthly price in rand (example R80). */
  priceZar: number;
  /** Member while now < paidUntil. Never a plain on/off flag. */
  paidUntil?: string;
  startedAt?: string;
  /** false after the member cancels: access stays to paidUntil. */
  renews: boolean;
  /** Number of successful monthly charges. */
  paidMonths: number;
  /** Server-computed: member now, and the join rule (memberPriceAfterPaidMonths) is met. */
  memberPriceActive: boolean;
  cardLast4?: string;
  lastFailureAt?: string;
  /** Separate, unticked consent for offer emails (POPIA s69). Never required for membership. */
  offersOptIn: boolean;
  offersOptInAt?: string;
}

export interface BusinessDetails {
  name: string;
  email: string;
  phone: string;
  address: string;
}

export interface PaymentConfig {
  /** false: the site shows only the manual (EFT / pay at studio) route. */
  onlinePayments: boolean;
  /** demo: simulated payment page, no money moves. test: Paystack test keys. live: real money. */
  mode: 'demo' | 'test' | 'live';
  membership: {
    enabled: boolean;
    priceZar: number;
    /** Member discount on packs, percent 0..50 (example 10). */
    discountPercent: number;
    /** Successful monthly charges before the member price applies (join-buy-cancel control). 1 = from the first payment. */
    memberPriceAfterPaidMonths: number;
  };
  /** ECTA s43: shown before payment. */
  business: BusinessDetails;
  /** Exact text of the offers consent box, and its version. Stored with each opt-in. */
  offersConsentText: string;
  offersConsentVersion: string;
}

export interface CheckoutStart {
  /** Live/test: the Paystack hosted payment page. Demo: "#/demo-checkout/<reference>". Redirect the browser here. */
  checkoutUrl: string;
  reference: string;
}

export interface MemberSummary {
  user: User;
  membership: Membership;
}

export interface PaymentEvent {
  id: string;
  /** e.g. charge.success, invoice.payment_failed, subscription.disable, demo.checkout */
  type: string;
  reference?: string;
  userId?: string;
  amountZar?: number;
  /** applied | duplicate | ignored | rejected */
  outcome: 'applied' | 'duplicate' | 'ignored' | 'rejected';
  note?: string;
  receivedAt: string;
}
