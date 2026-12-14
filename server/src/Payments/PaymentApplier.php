<?php
declare(strict_types=1);

namespace StretchEffect\Payments;

use DateTimeImmutable;
use StretchEffect\Contracts\DomainError;
use StretchEffect\Crypto;
use StretchEffect\Db;
use StretchEffect\Services\CreditService;
use StretchEffect\Support\Time;

/**
 * Applies provider facts to our tables. Every state change of a payment happens here, in one DB transaction with row locks,
 * so the webhook, the return route and the cron reconcile can race each other and still give value exactly once.
 * The caller has already verified the transaction with the provider (GET /transaction/verify): $data below is that answer.
 */
final class PaymentApplier
{
    public const PROVIDER = 'paystack';
    public const LAPSE_GRACE_DAYS = 3;

    public function __construct(
        private readonly Db $db,
        private readonly PaymentSettings $settings,
        private readonly CreditService $credits,
        private readonly Crypto $crypto,
    ) {
    }

    // ---------- events ----------

    public function eventSeen(string $key): bool
    {
        return $this->db->val('SELECT 1 FROM payment_events WHERE event_key = ?', [$key]) !== null;
    }

    /** Store an event once (the key is unique). Returns false when the key was already stored. */
    public function recordEvent(string $key, string $type, ?string $ref, ?string $userId, ?int $cents, string $outcome, ?string $note): bool
    {
        if ($this->eventSeen($key)) {
            return false;
        }
        $this->db->run(
            'INSERT INTO payment_events (provider, event_key, type, reference, user_id, amount_cents, outcome, note, received_at) VALUES (?,?,?,?,?,?,?,?,?)',
            [self::PROVIDER, mb_substr($key, 0, 190), mb_substr($type, 0, 60), $ref === null ? null : mb_substr($ref, 0, 100), $userId, $cents, $outcome,
                $note === null ? null : mb_substr($note, 0, 255), Time::toDb($this->db->now())]
        );
        return true;
    }

    /** One transaction: store a final outcome that changes no money state (unknown reference, ignored event). */
    public function recordOnly(string $key, string $type, ?string $ref, string $outcome, string $note): void
    {
        $this->db->transaction(fn () => $this->recordEvent($key, $type, $ref, null, null, $outcome, $note));
    }

    // ---------- charges ----------

    /** A charge we may act on: one of our checkouts, or the next charge of a known member (the provider makes those references). */
    public function isKnownCharge(string $reference, ?string $customerCode): bool
    {
        if ($this->db->val('SELECT 1 FROM payment_checkouts WHERE reference = ?', [$reference]) !== null) {
            return true;
        }
        return $customerCode !== null && $customerCode !== ''
            && $this->db->val('SELECT 1 FROM memberships WHERE customer_code = ?', [$customerCode]) !== null;
    }

    /**
     * @param array<string,mixed> $data the provider's verified transaction
     * @param bool $dedupe webhook events: when $eventKey is already stored, do nothing
     * @return array{outcome:string,kind:?string,userId:?string} outcome: applied | duplicate | rejected | pending
     */
    public function applyCharge(string $type, string $eventKey, array $data, bool $dedupe): array
    {
        try {
            return $this->db->transaction(fn (): array => $this->applyChargeLocked($type, $eventKey, $data, $dedupe));
        } catch (DomainError $e) {
            // Money was verified but the pack could not take it (already paid by the owner, cancelled, reference reused).
            // The transaction rolled back; keep the proof for the owner and close the checkout so cron does not retry it.
            $ref = (string) ($data['reference'] ?? '');
            $this->db->transaction(function () use ($eventKey, $type, $ref, $e): void {
                $co = $this->db->one('SELECT * FROM payment_checkouts WHERE reference = ?', [$ref]);
                $this->recordEvent($eventKey, $type, $ref, $co['user_id'] ?? null, $co === null ? null : (int) $co['amount_cents'], 'rejected',
                    'Verified payment could not be applied: ' . $e->getMessage());
                $this->closeCheckout($ref, 'failed');
            });
            return ['outcome' => 'rejected', 'kind' => 'pack', 'userId' => null];
        }
    }

    /** @param array<string,mixed> $data @return array{outcome:string,kind:?string,userId:?string} */
    private function applyChargeLocked(string $type, string $eventKey, array $data, bool $dedupe): array
    {
        if ($dedupe && $this->eventSeen($eventKey)) {
            return ['outcome' => 'duplicate', 'kind' => null, 'userId' => null];
        }
        $ref = is_string($data['reference'] ?? null) ? $data['reference'] : '';
        $status = is_string($data['status'] ?? null) ? $data['status'] : '';
        $paid = is_int($data['amount'] ?? null) ? $data['amount'] : null;
        $customer = $data['customer']['customer_code'] ?? null;
        $customer = is_string($customer) ? $customer : null;

        $co = $this->db->one('SELECT * FROM payment_checkouts WHERE reference = ?' . $this->db->forUpdate(), [$ref]);
        $member = null;
        if ($co === null) {
            // A renewal: the provider chose this reference. Only a charge for a known member's customer code qualifies.
            if ($customer !== null && $customer !== '') {
                $member = $this->db->one('SELECT * FROM memberships WHERE customer_code = ?' . $this->db->forUpdate(), [$customer]);
            }
            if ($member === null) {
                $this->recordEvent($eventKey, $type, $ref, null, $paid, 'rejected', 'Unknown reference');
                return ['outcome' => 'rejected', 'kind' => null, 'userId' => null];
            }
            $userId = (string) $member['user_id'];
            $kind = 'membership';
            $expected = $this->settings->membershipPriceZar() * 100;
        } else {
            $userId = (string) $co['user_id'];
            $kind = (string) $co['kind'];
            $expected = (int) $co['amount_cents'];
            if ($co['status'] === 'success') {
                $this->recordEvent($eventKey, $type, $ref, $userId, $paid, 'duplicate', 'Already applied');
                return ['outcome' => 'duplicate', 'kind' => $kind, 'userId' => $userId];
            }
        }

        if (in_array($status, ['ongoing', 'pending', 'processing', 'queued'], true)) {
            return ['outcome' => 'pending', 'kind' => $kind, 'userId' => $userId];
        }
        $problem = match (true) {
            $status !== 'success' => 'Payment did not succeed (' . mb_substr(preg_replace('/[^a-z_]/', '', $status) ?? '', 0, 20) . ')',
            ($data['currency'] ?? null) !== 'ZAR' => 'Wrong currency',
            $paid !== $expected => 'Amount does not match the checkout',
            // A renewal is the provider's own charge, so nothing of ours vouches for it. A payment link or invoice on the same customer
            // would otherwise extend the membership. The charge must carry the membership plan.
            $co === null && $this->settings->planCode() !== '' && self::chargePlanCode($data) !== $this->settings->planCode() => 'Charge is not for the membership plan',
            default => null,
        };
        if ($problem !== null) {
            $this->recordEvent($eventKey, $type, $ref, $userId, $paid, 'rejected', $problem);
            if ($co !== null) {
                $this->closeCheckout($ref, $status === 'abandoned' ? 'abandoned' : 'failed');
            }
            return ['outcome' => 'rejected', 'kind' => $kind, 'userId' => $userId];
        }

        if ($kind === 'pack') {
            // The only way an online payment loads sessions. payment_references then blocks a second load from any path.
            $this->credits->markPackPaid((string) $co['pack_request_id'], 'PAYSTACK-' . $ref, 'paystack');
            $note = 'Pack paid, sessions loaded';
        } else {
            $member ??= $this->db->one('SELECT * FROM memberships WHERE user_id = ?' . $this->db->forUpdate(), [$userId]);
            if ($co === null) {
                $this->db->run(
                    "INSERT INTO payment_checkouts (reference, user_id, kind, pack_request_id, amount_cents, status, created_at, completed_at) VALUES (?,?,'membership',NULL,?,'success',?,?)",
                    [$ref, $userId, $expected, Time::toDb($this->db->now()), Time::toDb($this->db->now())]
                );
            }
            $this->applyMembershipCharge($userId, $data, $co === null, $member);
            $note = $co === null ? 'Membership renewed' : 'Membership started';
        }
        if ($co !== null) {
            $this->closeCheckout($ref, 'success');
        }
        $this->recordEvent($eventKey, $type, $ref, $userId, $paid, 'applied', $note);
        return ['outcome' => 'applied', 'kind' => $kind, 'userId' => $userId];
    }

    /** The plan code of a verified transaction: `plan` as a string or an object, or `plan_object` (the exact shape is checked in test mode, docs/PAYMENTS.md section 8). @param array<string,mixed> $data */
    private static function chargePlanCode(array $data): ?string
    {
        foreach (['plan', 'plan_object'] as $k) {
            $v = $data[$k] ?? null;
            if (is_array($v)) {
                $v = $v['plan_code'] ?? null;
            }
            if (is_string($v) && $v !== '') {
                return $v;
            }
        }
        return null;
    }

    /** @param array<string,mixed> $data @param array<string,mixed>|null $m memberships row (locked) */
    private function applyMembershipCharge(string $userId, array $data, bool $renewal, ?array $m): void
    {
        $now = $this->db->now();
        $paidAt = Time::parseIso(is_string($data['paid_at'] ?? null) ? $data['paid_at'] : '') ?? $now;
        $paidAt = min($paidAt, $now); // never let a skewed provider clock give extra time
        $current = $m !== null && $m['paid_until'] !== null ? Time::fromDb((string) $m['paid_until']) : null;
        $stillMember = $current !== null && $current > $paidAt;
        $until = self::addMonth($stillMember ? $current : $paidAt);

        $customer = $data['customer']['customer_code'] ?? null;
        $customer = is_string($customer) && $customer !== '' ? mb_substr($customer, 0, 60) : null;
        $last4 = $data['authorization']['last4'] ?? null;
        $last4 = is_string($last4) && preg_match('/^\d{4}\z/', $last4) === 1 ? $last4 : null;

        if ($renewal && $m !== null) {
            $months = (int) $m['paid_months'] + 1;
            $renews = (int) $m['renews'];
            $status = $renews === 1 ? 'active' : 'cancelled';
            $started = $m['started_at'];
        } else {
            $renews = 1;
            $status = 'active';
            $months = $stillMember && $m !== null ? (int) $m['paid_months'] + 1 : 1;
            $started = $stillMember && $m !== null && $m['started_at'] !== null ? $m['started_at'] : Time::toDb($paidAt);
        }
        if ($m === null) {
            $this->db->run(
                'INSERT INTO memberships (user_id, status, paid_until, renews, paid_months, started_at, customer_code, card_last4, updated_at) VALUES (?,?,?,?,?,?,?,?,?)',
                [$userId, $status, Time::toDb($until), $renews, $months, $started, $customer, $last4, Time::toDb($now)]
            );
            return;
        }
        $this->db->run(
            'UPDATE memberships SET status = ?, paid_until = ?, renews = ?, paid_months = ?, started_at = ?, customer_code = COALESCE(?, customer_code),'
            . ' card_last4 = COALESCE(?, card_last4), last_failure_at = NULL, updated_at = ? WHERE user_id = ?',
            [$status, Time::toDb($until), $renews, $months, $started, $customer, $last4, Time::toDb($now), $userId]
        );
    }

    /** One calendar month later; 31 January gives 28 (or 29) February, never 3 March. */
    public static function addMonth(DateTimeImmutable $d): DateTimeImmutable
    {
        $first = $d->modify('first day of next month');
        $last = (int) $first->format('t');
        return $first->setDate((int) $first->format('Y'), (int) $first->format('n'), min((int) $d->format('j'), $last));
    }

    public function closeCheckout(string $ref, string $status): void
    {
        $this->db->run(
            "UPDATE payment_checkouts SET status = ?, completed_at = ? WHERE reference = ? AND status <> 'success'",
            [$status, Time::toDb($this->db->now()), $ref]
        );
    }

    // ---------- subscription events ----------

    /**
     * @param array<string,mixed> $data the event's data object
     * @return array{outcome:string,notifyUserId:?string,disable?:array{code:string,token:string}}
     */
    public function applySubscriptionEvent(string $event, string $key, array $data): array
    {
        return $this->db->transaction(function () use ($event, $key, $data): array {
            if ($this->eventSeen($key)) {
                return ['outcome' => 'duplicate', 'notifyUserId' => null];
            }
            $m = $this->findMembership($data, $event === 'subscription.create');
            if ($m === null) {
                $this->recordEvent($key, $event, null, null, null, 'ignored', 'No matching member');
                return ['outcome' => 'ignored', 'notifyUserId' => null];
            }
            $userId = (string) $m['user_id'];
            $now = Time::toDb($this->db->now());
            $notify = null;
            $disable = null;
            switch ($event) {
                case 'subscription.create':
                    $plan = $data['plan']['plan_code'] ?? null;
                    if (is_string($plan) && $this->settings->planCode() !== '' && $plan !== $this->settings->planCode()) {
                        $this->recordEvent($key, $event, null, $userId, null, 'ignored', 'Different plan');
                        return ['outcome' => 'ignored', 'notifyUserId' => null];
                    }
                    $code = $data['subscription_code'] ?? null;
                    if (!is_string($code) || preg_match('/^[A-Za-z0-9_\-]{1,60}\z/', $code) !== 1) {
                        $this->recordEvent($key, $event, null, $userId, null, 'rejected', 'No usable subscription code');
                        return ['outcome' => 'rejected', 'notifyUserId' => null];
                    }
                    if ($this->db->val('SELECT 1 FROM memberships WHERE subscription_code = ? AND user_id <> ?', [$code, $userId]) !== null) {
                        $this->recordEvent($key, $event, null, $userId, null, 'rejected', 'Subscription code belongs to another member');
                        return ['outcome' => 'rejected', 'notifyUserId' => null];
                    }
                    $token = $data['email_token'] ?? null;
                    $cust = $data['customer']['customer_code'] ?? null;
                    $note = 'Subscription stored';
                    if ($m['subscription_code'] !== null && $m['subscription_code'] !== $code && $m['email_token_enc'] !== null) {
                        // Two membership pages were paid, or the member rejoined. Only the newest subscription may keep billing: the caller switches the old one off.
                        $disable = ['code' => (string) $m['subscription_code'], 'token' => $this->crypto->decrypt((string) $m['email_token_enc'])];
                        $note = 'Subscription replaced, the old one is switched off. If this was a double payment, refund one month';
                    }
                    $this->db->run(
                        'UPDATE memberships SET subscription_code = ?, email_token_enc = COALESCE(?, email_token_enc), customer_code = COALESCE(?, customer_code), updated_at = ? WHERE user_id = ?',
                        [$code, is_string($token) && $token !== '' ? $this->crypto->encrypt($token) : null, is_string($cust) && $cust !== '' ? mb_substr($cust, 0, 60) : null, $now, $userId]
                    );
                    break;
                case 'invoice.payment_failed':
                    if (!in_array($m['status'], ['active', 'attention'], true)) {
                        $this->recordEvent($key, $event, null, $userId, null, 'ignored', 'Not an active member');
                        return ['outcome' => 'ignored', 'notifyUserId' => null];
                    }
                    $this->db->run("UPDATE memberships SET status = 'attention', last_failure_at = ?, updated_at = ? WHERE user_id = ?", [$now, $now, $userId]);
                    $notify = $userId;
                    $note = 'Renewal failed, member asked to update the card';
                    break;
                default: // subscription.not_renew, subscription.disable
                    $this->db->run(
                        "UPDATE memberships SET renews = 0, status = CASE WHEN status IN ('active','attention') THEN 'cancelled' ELSE status END, updated_at = ? WHERE user_id = ?",
                        [$now, $userId]
                    );
                    $note = 'Renewal stopped, access stays until paid_until';
            }
            $this->recordEvent($key, $event, null, $userId, null, 'applied', $note);
            return ['outcome' => 'applied', 'notifyUserId' => $notify] + ($disable === null ? [] : ['disable' => $disable]);
        });
    }

    /**
     * Match by subscription code, then customer code (the other way round for subscription.create). It can arrive before the first charge: then the
     * customer's email decides, but only for a user who started a membership checkout.
     * @param array<string,mixed> $data @return array<string,mixed>|null memberships row (locked)
     */
    private function findMembership(array $data, bool $isCreate): ?array
    {
        $sub = $data['subscription_code'] ?? ($data['subscription']['subscription_code'] ?? null);
        $cust = $data['customer']['customer_code'] ?? null;
        $lookups = [];
        if (is_string($sub) && $sub !== '') {
            $lookups[] = ['subscription_code', $sub];
        }
        if (is_string($cust) && $cust !== '') {
            $lookups[] = ['customer_code', $cust];
        }
        if ($isCreate) {
            $lookups = array_reverse($lookups); // a new subscription belongs to the customer who paid, whatever code it carries
        }
        $hasCode = is_string($sub) && $sub !== '';
        foreach ($lookups as [$col, $val]) {
            $m = $this->db->one("SELECT * FROM memberships WHERE $col = ?" . $this->db->forUpdate(), [$val]);
            // An event for subscription X must not act on the member's newer subscription Y just because the customer is the same
            // (a late disable of the old subscription after a rejoin would otherwise cancel the new one).
            if ($m !== null && ($isCreate || $col === 'subscription_code' || !$hasCode || $m['subscription_code'] === null)) {
                return $m;
            }
        }
        $email = $data['customer']['email'] ?? null;
        if (!$isCreate || !is_string($email) || $email === '') {
            return null;
        }
        $uid = $this->db->val("SELECT u.id FROM users u WHERE LOWER(u.email) = ? AND EXISTS (SELECT 1 FROM payment_checkouts c WHERE c.user_id = u.id AND c.kind = 'membership')", [strtolower($email)]);
        if ($uid === null) {
            return null;
        }
        $m = $this->db->one('SELECT * FROM memberships WHERE user_id = ?' . $this->db->forUpdate(), [$uid]);
        if ($m === null) {
            $this->db->run("INSERT INTO memberships (user_id, status, renews, paid_months, updated_at) VALUES (?, 'pending', 0, 0, ?)", [$uid, Time::toDb($this->db->now())]);
            $m = $this->db->one('SELECT * FROM memberships WHERE user_id = ?', [$uid]);
        }
        return $m;
    }

    // ---------- housekeeping ----------

    /** Members whose paid_until + 3 days has passed. @return int rows changed */
    public function lapseExpired(): int
    {
        $limit = Time::toDb($this->db->now()->modify('-' . self::LAPSE_GRACE_DAYS . ' days'));
        return $this->db->run(
            "UPDATE memberships SET status = 'lapsed', updated_at = ? WHERE status IN ('active','attention','cancelled') AND paid_until IS NOT NULL AND paid_until < ?",
            [Time::toDb($this->db->now()), $limit]
        );
    }
}
