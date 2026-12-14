// The ONE interface the UI uses. Pages import `api` from here and never touch storage or fetch directly.
// demoApi.ts implements it in the browser (GitHub Pages). httpApi.ts calls the PHP backend (Afrihost).
import type {
  AuditEntry,
  Booking,
  BusinessSummary,
  BusyBlock,
  CalendarConnection,
  ClientSummary,
  ConnectorGrant,
  CheckoutStart,
  HeardFrom,
  LedgerEntry,
  MemberSummary,
  Membership,
  Package,
  PaymentConfig,
  PaymentEvent,
  PackRequest,
  Settings,
  Slot,
  User,
} from '../domain/types';

export interface SignupInput {
  name: string;
  email: string;
  phone?: string;
  password: string;
  heardFrom?: HeardFrom;
}

export interface LoginResult {
  user?: User;
  /** Owner accounts: password ok, now needs a 6-digit TOTP code */
  needsTotp?: boolean;
}

export interface PairingWindow {
  open: boolean;
  until: string | null;
}

export interface McpCallResult {
  ok: boolean;
  /** JSON result returned to ChatGPT */
  result?: unknown;
  /** One-line human summary */
  summary: string;
  error?: string;
}

export interface Api {
  mode: 'demo' | 'http';

  // ---- Auth
  me(): Promise<User | null>;
  signup(input: SignupInput): Promise<User>;
  login(email: string, password: string): Promise<LoginResult>;
  verifyTotp(code: string): Promise<User>;
  logout(): Promise<void>;

  // ---- Public
  packages(): Promise<Package[]>;
  settings(): Promise<Settings>;
  /** Free slots between two local dates (YYYY-MM-DD, inclusive). */
  availability(fromDate: string, toDate: string): Promise<Slot[]>;

  // ---- Client (signed in)
  myBalance(): Promise<number>;
  myLedger(): Promise<LedgerEntry[]>;
  myBookings(): Promise<Booking[]>;
  myPackRequests(): Promise<PackRequest[]>;
  requestPack(packageId: string): Promise<PackRequest>;
  book(slotStart: string): Promise<Booking>;
  cancelBooking(bookingId: string): Promise<{ booking: Booking; refunded: boolean }>;

  // ---- Owner (role = owner)
  adminClients(query?: string): Promise<ClientSummary[]>;
  adminClient(userId: string): Promise<{ summary: ClientSummary; ledger: LedgerEntry[]; bookings: Booking[]; packs: PackRequest[] }>;
  adminBookings(fromDate: string, toDate: string): Promise<Booking[]>;
  adminBusy(fromDate: string, toDate: string): Promise<BusyBlock[]>;
  adminAdjustCredits(userId: string, delta: number, note: string): Promise<LedgerEntry>;
  adminMarkPackPaid(packRequestId: string, paymentReference?: string): Promise<PackRequest>;
  adminBookFor(userId: string, slotStart: string): Promise<Booking>;
  adminCancelBooking(bookingId: string, refund: boolean, reason: string): Promise<Booking>;
  adminSetBookingStatus(bookingId: string, status: 'completed' | 'no_show'): Promise<Booking>;
  adminUpdateSettings(patch: Partial<Settings>): Promise<Settings>;
  adminCalendar(): Promise<CalendarConnection>;
  /** Live: returns Google consent URL to redirect to. Demo: simulates a connection. */
  adminConnectCalendar(): Promise<{ redirectUrl?: string; connection: CalendarConnection }>;
  adminDisconnectCalendar(): Promise<CalendarConnection>;
  adminSummary(period: 'week' | 'month'): Promise<BusinessSummary>;
  adminGrants(): Promise<ConnectorGrant[]>;
  adminRevokeGrant(grantId: string): Promise<void>;
  adminAudit(limit?: number): Promise<AuditEntry[]>;
  /** Pairing window: a NEW ChatGPT connection can only be approved while it is open (15 minutes). */
  adminPairing(): Promise<PairingWindow>;
  adminOpenPairing(): Promise<PairingWindow>;
  adminClosePairing(): Promise<PairingWindow>;

  // ---- Payments and membership (docs/PAYMENTS.md). The server computes every amount; the browser never sends one.
  paymentConfig(): Promise<PaymentConfig>;
  myMembership(): Promise<Membership>;
  /** Creates an online pack request at the server price (member price when it applies) and returns the payment page. */
  startPackCheckout(packageId: string): Promise<CheckoutStart>;
  /** acceptTerms must be true (ECTA review step). offersOptIn is the separate, unticked offers box. */
  startMembershipCheckout(input: { acceptTerms: boolean; offersOptIn: boolean }): Promise<CheckoutStart>;
  /** Stops renewal. The member keeps access until paidUntil. */
  cancelMembership(): Promise<Membership>;
  /** Link to the provider's page where the member replaces the card. */
  membershipCardUpdateLink(): Promise<{ url: string }>;
  setOffersOptIn(optIn: boolean): Promise<Membership>;
  adminMembers(): Promise<MemberSummary[]>;
  /** Emails the member the card-update link (provider limit: once per 24 h). */
  adminSendCardUpdateLink(userId: string): Promise<void>;
  adminPaymentEvents(limit?: number): Promise<PaymentEvent[]>;
  adminUpdatePaymentSettings(patch: { discountPercent?: number; memberPriceAfterPaidMonths?: number }): Promise<PaymentConfig>;

  // ---- Demo only: the simulated payment page and renewals (no money moves).
  demoCheckout?(reference: string): Promise<{ reference: string; kind: 'pack' | 'membership'; description: string; amountZar: number; status: 'pending' | 'success' | 'failed' }>;
  /** Simulates the provider's webhook for this checkout. Returns the in-app path to go back to. */
  demoCompleteCheckout?(reference: string, outcome: 'success' | 'failed'): Promise<{ returnTo: string }>;
  /** Simulates the next monthly charge for a member. */
  demoRenewal?(userId: string, outcome: 'success' | 'failed'): Promise<Membership>;

  // ---- Demo only: run an MCP tool the same way ChatGPT would (simulation page).
  demoCallTool?(tool: string, args: Record<string, unknown>): Promise<McpCallResult>;
  demoReset?(): Promise<void>;
}

import { demoApi } from './demoApi';
import { httpApi } from './httpApi';

export const api: Api = import.meta.env.VITE_API_MODE === 'http' ? httpApi : demoApi;
