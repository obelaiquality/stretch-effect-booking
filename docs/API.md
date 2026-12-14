# HTTP API (PHP backend, live mode)

Same origin as the web app. JSON in and out, `credentials: same-origin`. Errors: `{"error":{"code","message"}}`
with `code` one of `unauthorized | forbidden | not_found | validation | conflict | no_credits | rate_limited | server`.
State-changing requests (POST, PATCH, DELETE) must send `X-CSRF-Token`, the value from `GET /api/csrf` (`{"token"}`).
`GET /api/me` returns the user object, or `{"user":null}`/401 when signed out.
Times are UTC ISO strings; dates in queries are local `YYYY-MM-DD` (Africa/Johannesburg).
Shapes are the TypeScript types in `web/src/domain/types.ts`.
The client is `web/src/data/httpApi.ts`; the `Api` interface is `web/src/data/api.ts`.

| Api method              | HTTP                                                          |
| ----------------------- | ------------------------------------------------------------- |
| me                      | GET /api/me                                                   |
| signup                  | POST /api/auth/signup                                         |
| login                   | POST /api/auth/login -> {user} or {needsTotp:true}            |
| verifyTotp              | POST /api/auth/totp {code}                                    |
| logout                  | POST /api/auth/logout                                         |
| packages                | GET /api/packages                                             |
| settings                | GET /api/settings                                             |
| availability            | GET /api/availability?from=&to=                               |
| myBalance               | GET /api/me/balance -> {balance}                              |
| myLedger                | GET /api/me/ledger                                            |
| myBookings              | GET /api/me/bookings                                          |
| myPackRequests          | GET /api/me/packs                                             |
| requestPack             | POST /api/me/packs {packageId}                                |
| book                    | POST /api/me/bookings {start}                                 |
| cancelBooking           | POST /api/me/bookings/{id}/cancel -> {booking, refunded}      |
| adminClients            | GET /api/admin/clients?q=                                     |
| adminClient             | GET /api/admin/clients/{id}                                   |
| adminBookings           | GET /api/admin/bookings?from=&to=                             |
| adminBusy               | GET /api/admin/busy?from=&to=                                 |
| adminAdjustCredits      | POST /api/admin/clients/{id}/credits {delta,note}             |
| adminMarkPackPaid       | POST /api/admin/packs/{id}/paid {paymentReference}            |
| adminBookFor            | POST /api/admin/bookings {userId,start}                       |
| adminCancelBooking      | POST /api/admin/bookings/{id}/cancel {refund,reason}          |
| adminSetBookingStatus   | POST /api/admin/bookings/{id}/status {status}                 |
| adminUpdateSettings     | PATCH /api/admin/settings                                     |
| adminCalendar           | GET /api/admin/calendar                                       |
| adminConnectCalendar    | POST /api/admin/calendar/connect -> {redirectUrl, connection} |
| adminDisconnectCalendar | POST /api/admin/calendar/disconnect                           |
| adminSummary            | GET /api/admin/summary?period=                                |
| adminGrants             | GET /api/admin/grants                                         |
| adminRevokeGrant        | POST /api/admin/grants/{id}/revoke                            |
| adminAudit              | GET /api/admin/audit?limit=                                   |
| adminConnectorPairing   | GET /api/admin/connector/pairing -> {open, until}             |
| adminOpenPairing        | POST /api/admin/connector/pairing -> {open, until}            |
| adminClosePairing       | POST /api/admin/connector/pairing/close -> {open, until}      |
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

**Pairing window** (owner only, CSRF required on the POSTs). `POST /api/admin/connector/pairing` opens a 15-minute window in which `/oauth/authorize` accepts a ChatGPT client that has no active grant yet; `until` is an ISO UTC time (`null` when closed). The window closes by itself after 15 minutes, when the owner closes it, and as soon as a grant is created for a new client (single use). Clients that already have a non-revoked grant can re-authorise without it. Opening and closing are written to the audit log (`connector_pairing_open`, `connector_pairing_close`), as are refused authorisations (`oauth_pairing_refused`). Setting key: `connector_pairing_until` in the `settings` table.

`POST /api/auth/signup`: `name` is 1-80 characters of letters (any script), spaces, apostrophe, hyphen and full stop only.

`GET /api/csrf` -> `{token}` (no auth needed).

**Online payments and membership** (spec: [PAYMENTS.md](PAYMENTS.md)). When `paystack.enabled` is false, or the key is missing or an `sk_live_` key runs with `app.env` `dev`, both checkout routes answer `conflict` "Online payments are not switched on". The server computes every amount; a body field such as `amount` is never read. Checkout starts are limited to 10 an hour per user. `GET /api/packages` adds `memberPriceZar` while membership is switched on and the discount is above 0. `POST /api/me/membership/checkout` needs `acceptTerms: true` (`offersOptIn` is optional and defaults to false). `PaymentConfig.mode` is `test` for an `sk_test_` key and `live` for `sk_live_`. `PATCH /api/admin/payments/settings` takes `discountPercent` (whole number 0 to 50) and `memberPriceAfterPaidMonths` (whole number 1 to 12), answers the new `PaymentConfig`, and writes an audit row (`payments.settings`). `POST /api/admin/members/{userId}/card-link` has Paystack email the member the card-update link, at most once per 24 hours per member (429 after that), and writes `payments.card_link`.

`GET /api/payments/paystack/return` takes `reference` or `trxref`, verifies the payment with Paystack, applies it once, and answers 302 to `/#/packs?payment=success|pending|failed` (or `/#/membership?...` for a membership checkout). An unknown or malformed reference gives `failed` and no provider call. The target is always built from `app.base_url`.

`POST /api/webhooks/paystack` is the only route besides `cronSync` without CSRF and without a session. Header `X-Paystack-Signature` is the hex HMAC-SHA512 of the raw body with the secret key (the newer `Paystack-Signature` header is not accepted yet). Answers: 200 `{ok:true}` (also for a repeat and for an ignored or rejected event, so Paystack stops retrying), 401 for a missing or bad signature, a missing key, or an IP outside `paystack.webhook_ips`, 413 above 64 KB, 422 for a signed but malformed body, 503 when Paystack could not be reached to verify (nothing is stored, so the retry works). Handled events: `charge.success`, `subscription.create`, `invoice.payment_failed`, `subscription.not_renew`, `subscription.disable`; others are stored as `ignored`. Each event is stored once in `payment_events`.

`POST /api/cron/sync` and `bin/cron.php` also run the payment step (`payments` in the answer): verify checkouts that are still pending after 10 minutes, close checkouts that never completed after 24 hours, set `lapsed` when `paid_until` + 3 days has passed, and log a member who renews here but not at Paystack.
