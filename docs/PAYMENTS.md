# Online payments and membership (Paystack): spec

Status: example integration. Nothing in this branch ran against a real Paystack account. Nobody has a
Paystack account for the studio yet. The live code path is tested with a fake Paystack transport only.
Research and sources: `research/payments-subscriptions.md` (gitignored, main checkout).

## 1. What it does

- **Session packs, paid online.** The client picks a pack and pays on the payment page (card or instant EFT).
  The sessions load as soon as the payment is verified. The manual route (EFT or card at the studio, the
  owner marks the pack paid) stays.
- **Membership, R80 a month (example price).** A card charge each month through a Paystack plan.
  A member gets a member price on packs (example: 10% off). The member cancels at any time and keeps the
  member price until `paidUntil`.
- **Offers consent.** A separate box that is not ticked. It stores the time, the text version and the source.
  This branch does not send offer emails. Sending needs an email tool (Brevo) and the Opt-Out Registry check.

## 2. Rules that the code must keep

1. The server calculates every amount. The browser never sends a price or an amount.
2. Card data never touches our server. The client pays on the provider's hosted page.
3. The webhook reads the raw body and checks `X-Paystack-Signature`: hex HMAC-SHA512 of the raw body, with
   the secret key, compared with `hash_equals`. A request with a bad or missing signature gets 401 and changes nothing.
   The newer `Paystack-Signature` header is not supported yet: its algorithm is not confirmed (TODO in code).
4. Before the app gives value, it calls `GET /transaction/verify/{reference}` and checks: status `success`,
   currency `ZAR`, amount in cents equal to the stored checkout amount, and the reference is one of ours.
5. Each provider event is stored once in `payment_events` (unique key). A repeat is a no-op with 200.
6. A pack paid online loads sessions only through `CreditService::markPackPaid` with the reference
   `PAYSTACK-<reference>`. The `payment_references` table then blocks a double load from any path.
7. Membership uses `paid_until`. A member is a member while now < `paid_until`. No on/off flag.
8. The webhook route is the only new route without CSRF and without a session. The return route is a GET.
9. Membership sales stay out of the ChatGPT connector (MCP tools). The ChatGPT app rules do not allow them.
10. A charge that is not one of our checkouts counts as a membership renewal only when the verified transaction carries the
    membership plan code (`plan` or `plan_object`). A subscription event that names a subscription code acts only on the
    member whose stored code matches. A newer `subscription.create` switches the older subscription off at the provider.
11. Secrets live only in `server/config.php`. `config.example.php` holds empty placeholders.
    An `sk_live_` key is refused when `app.env` is `dev`.

## 3. Flows

### Pack, paid online

1. `POST /api/me/packs/checkout {packageId}`. The server creates a `pack_requests` row (`pending`,
   `pay_method = 'online'`, price = member price when it applies) and a `payment_checkouts` row
   (`kind = 'pack'`, amount in cents, new reference `se_<24 hex>`).
2. The server calls `POST /transaction/initialize` with email, amount (cents), currency ZAR, reference,
   `callback_url = <base_url>/api/payments/paystack/return`, channels `card` and `eft`, and metadata
   `{kind, user_id, pack_request_id}`. It returns `{checkoutUrl: authorization_url, reference}`.
3. The browser goes to the payment page. After payment, Paystack sends the browser to the return URL with
   the reference in the query. The exact way Paystack adds the reference is not confirmed, so the return
   route accepts `reference` or `trxref`.
4. `GET /api/payments/paystack/return?reference=` verifies (rule 4), applies the payment (idempotent),
   then answers 302 to `/#/packs?payment=success|pending|failed`. A HashRouter URL is never the callback.
5. The webhook `charge.success` does the same apply step. Whichever arrives first applies it. The other is a no-op.

### Membership

1. `POST /api/me/membership/checkout {acceptTerms: true, offersOptIn}`. `acceptTerms` must be true.
   The server stores the offers consent if `offersOptIn` is true (source `membership_checkout`).
2. The server calls `POST /transaction/initialize` with `plan = <membership_plan_code>`, email, reference,
   callback URL and metadata `{kind: 'membership', user_id}`. The plan sets the amount. The server stores
   the expected amount (`membership_price_zar` x 100) and checks it at verify time.
3. On a verified first charge: status `active`, `paid_months = 1`, `paid_until = paid_at + 1 calendar month`,
   `renews = true`.
4. `subscription.create`: store `subscription_code`, `email_token` (encrypted with `Crypto`), customer code.
5. A later `charge.success` for the same subscription (renewal): verify, `paid_months + 1`,
   `paid_until = max(paid_until, paid_at) + 1 month`, status `active`.
6. `invoice.payment_failed`: status `attention`, `last_failure_at`. Send the member the card-update link.
   Paystack does not retry a failed subscription charge.
7. `subscription.not_renew` or `subscription.disable`: `renews = false`, status `cancelled`.
8. `POST /api/me/membership/cancel`: calls `POST /subscription/disable {code, token}`, then `renews = false`,
   status `cancelled`. Access stays until `paid_until`.
9. Card update: `GET /subscription/{code}/manage/link` gives the URL.
10. Daily cron: verify checkouts that are still pending after 10 minutes; set `lapsed` when
    `paid_until` + 3 days has passed; fetch each active subscription and log a difference.

### Member price

- `memberPriceZar = round(priceZar x (100 - discountPercent) / 100)`.
- It applies when the membership is current (now < `paid_until`) and `paid_months >= memberPriceAfterPaidMonths`.
- Both settings are owner settings. Demo defaults: 10% and 1. The real values are a business decision.

## 4. HTTP endpoints (added to `docs/API.md`)

| Api method                 | HTTP                                                                  |
| -------------------------- | --------------------------------------------------------------------- |
| paymentConfig              | GET /api/payments/config                                              |
| myMembership               | GET /api/me/membership                                                |
| startPackCheckout          | POST /api/me/packs/checkout {packageId} -> {checkoutUrl, reference}   |
| startMembershipCheckout    | POST /api/me/membership/checkout {acceptTerms, offersOptIn}           |
| cancelMembership           | POST /api/me/membership/cancel                                        |
| membershipCardUpdateLink   | POST /api/me/membership/card-link -> {url}                            |
| setOffersOptIn             | POST /api/me/offers {optIn}                                           |
| adminMembers               | GET /api/admin/members                                                |
| adminSendCardUpdateLink    | POST /api/admin/members/{userId}/card-link                            |
| adminPaymentEvents         | GET /api/admin/payments?limit=                                        |
| adminUpdatePaymentSettings | PATCH /api/admin/payments/settings {discountPercent, memberPriceAfterPaidMonths} |
| (server only)              | GET /api/payments/paystack/return?reference= -> 302 to the app        |
| (server only)              | POST /api/webhooks/paystack (no CSRF, no session, signature required) |

Errors use the existing shape. When `paystack.enabled` is false, the checkout routes answer
`conflict` "Online payments are not switched on".

## 5. Data (`server/migrations/<driver>/005_payments.sql`)

The number 005 leaves 004 free for the AIO branch.

| Table or column | Content |
| --- | --- |
| `payment_checkouts` | `reference` PK, `user_id`, `kind` (pack, membership), `pack_request_id` NULL, `amount_cents`, `status` (pending, success, failed, abandoned), `created_at`, `completed_at` |
| `memberships` | `user_id` PK, `status`, `paid_until`, `renews`, `paid_months`, `started_at`, `customer_code`, `subscription_code` UNIQUE NULL, `email_token_enc`, `card_last4`, `last_failure_at`, `updated_at` |
| `payment_events` | `id` PK, `provider`, `event_key` UNIQUE, `type`, `reference`, `user_id`, `amount_cents`, `outcome`, `note`, `received_at` |
| `pack_requests.pay_method` | `manual` (default) or `online` |
| `users.offers_opt_in_at`, `offers_opt_in_source`, `offers_consent_version`, `offers_opt_out_at` | consent proof |
| settings keys | `member_discount_percent` (0..50), `member_price_after_paid_months` (1..12) |

`event_key`: `<event>:<data.id>` for webhooks, `return:<reference>` for the return route.

## 6. Config (`server/config.example.php`)

```php
'paystack' => [
    'enabled' => false,
    // sk_test_... while testing, sk_live_... for real money. Never commit it.
    'secret_key' => '',
    // Plan code from the Paystack dashboard: Products > Plans, R80 monthly, ZAR.
    'membership_plan_code' => '',
    'membership_price_zar' => 80,
    // Optional: only accept webhooks from these IPs. Empty = signature check only.
    'webhook_ips' => [],
],
'business' => [
    // ECTA s43 details, shown before payment.
    'name' => 'The Stretch Effect',
    'email' => '',
    'phone' => '',
    'address' => '',
],
```

## 7. Demo mode (GitHub Pages)

- No server and no keys. `demoApi` simulates the provider in localStorage.
- `checkoutUrl` is `#/demo-checkout/<reference>`. That page says "Demo payment page. No money moves."
  It shows the item and the amount, a "Pay" button and a "Simulate a declined card" button.
  It shows no card fields and does not copy Paystack's logo or look.
- The owner members page has demo buttons to simulate a renewal and a failed renewal.

## 8. Not known yet (check in Paystack test mode before launch)

1. How often South African banks stop an automatic renewal for 2FA.
2. Whether Paystack retries a failed subscription charge at the next billing date.
3. The algorithm of the new `Paystack-Signature` header.
4. Whether a plan and a different first amount work in one checkout.
5. The Starter account limit (R80,000 or R1,000,000). Register as Sole Proprietorship or Registered.
6. Whether subscriptions work on a Starter account.
7. How Paystack adds the reference to `callback_url`.
8. Where the plan code sits in the verify answer of a renewal (`plan` string, `plan.plan_code` or `plan_object.plan_code`). The code accepts all three. If none matches, real renewals are rejected: check this first in test mode.
