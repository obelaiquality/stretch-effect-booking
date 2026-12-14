<?php
declare(strict_types=1);

namespace StretchEffect\Payments;

use StretchEffect\Config;
use StretchEffect\Contracts\DomainError;
use StretchEffect\Crypto;
use StretchEffect\Db;
use StretchEffect\Google\HttpTransport;
use StretchEffect\Mail\Notifier;
use StretchEffect\Services\RateLimiter;
use StretchEffect\Support\Log;
use StretchEffect\Support\Presenter;
use StretchEffect\Support\Time;

/**
 * Online payments and membership (docs/PAYMENTS.md). The browser never sends an amount: every price is read or computed here.
 * Money state only changes through PaymentApplier, after a provider verify.
 */
final class PaymentService
{
    public const CONSENT_TEXT = 'Send me member offers and news by email. I can unsubscribe at any time.';
    public const CONSENT_VERSION = 'v1';
    public const CHECKOUTS_PER_HOUR = 10;
    public const PENDING_VERIFY_AFTER_MINUTES = 10;
    public const ABANDON_AFTER_HOURS = 24;
    public const RETURN_PER_10_MIN = 20;
    public const RECONCILE_BUDGET_SECONDS = 40.0;
    private const NOT_ON = 'Online payments are not switched on';

    private ?PaystackClient $client = null;

    public function __construct(
        private readonly Db $db,
        private readonly Config $config,
        private readonly Crypto $crypto,
        private readonly PaymentSettings $settings,
        private readonly PaymentApplier $applier,
        private readonly Notifier $notifier,
        private readonly RateLimiter $limiter,
        private readonly HttpTransport $transport,
    ) {
    }

    public function settings(): PaymentSettings
    {
        return $this->settings;
    }

    public function applier(): PaymentApplier
    {
        return $this->applier;
    }

    /** @throws DomainError conflict when the key is missing, malformed, or a live key in dev */
    public function client(): PaystackClient
    {
        if ($this->settings->keyProblem() !== null) {
            throw new DomainError('conflict', self::NOT_ON);
        }
        return $this->client ??= new PaystackClient($this->transport, $this->settings->secretKey());
    }

    // ---------- public config ----------

    /** @return array<string,mixed> PaymentConfig */
    public function config(): array
    {
        return [
            'onlinePayments' => $this->settings->enabled(),
            'mode' => $this->settings->mode(),
            'membership' => [
                'enabled' => $this->settings->membershipEnabled(),
                'priceZar' => $this->settings->membershipPriceZar(),
                'discountPercent' => $this->settings->discountPercent(),
                'memberPriceAfterPaidMonths' => $this->settings->afterPaidMonths(),
            ],
            'business' => $this->settings->business(),
            'offersConsentText' => self::CONSENT_TEXT,
            'offersConsentVersion' => self::CONSENT_VERSION,
        ];
    }

    /**
     * Adds memberPriceZar to each package while membership is on. It is the price a member pays, not a promise for this visitor.
     * @param list<array<string,mixed>> $packages @return list<array<string,mixed>>
     */
    public function withMemberPrices(array $packages): array
    {
        if (!$this->settings->membershipEnabled() || $this->settings->discountPercent() === 0) {
            return $packages;
        }
        foreach ($packages as $i => $p) {
            $packages[$i]['memberPriceZar'] = $this->settings->memberPrice((int) $p['priceZar']);
        }
        return $packages;
    }

    /** @param array<string,mixed> $patch @return array<string,mixed> PaymentConfig */
    public function updateSettings(array $patch): array
    {
        $this->settings->update($patch);
        return $this->config();
    }

    // ---------- checkouts ----------

    /**
     * @param array<string,mixed> $user
     * @return array{checkoutUrl:string,reference:string}
     */
    public function startPackCheckout(array $user, string $packageId): array
    {
        $this->requireEnabled();
        $pkg = $this->db->one('SELECT * FROM packages WHERE id = ? AND active = 1', [$packageId]);
        if ($pkg === null) {
            throw new DomainError('not_found', 'Package not found');
        }
        $userId = (string) $user['id'];
        $this->throttle($userId);
        $price = $this->priceFor($userId, (int) $pkg['price_zar']);
        $ref = self::newReference();
        $packRequestId = $this->db->transaction(function () use ($userId, $pkg, $price, $ref): string {
            // Reuse the pending online request for the same pack and price: pending rows must not pile up when a payment page is abandoned.
            $id = $this->db->val(
                "SELECT id FROM pack_requests WHERE user_id = ? AND package_id = ? AND status = 'pending' AND pay_method = 'online' AND price_zar = ? ORDER BY created_at DESC, id DESC LIMIT 1",
                [$userId, $pkg['id'], $price]
            );
            if ($id === null) {
                $id = $this->db->newId();
                $this->db->run(
                    "INSERT INTO pack_requests (id, user_id, package_id, sessions, price_zar, status, created_at, pay_method) VALUES (?,?,?,?,?,'pending',?,'online')",
                    [$id, $userId, $pkg['id'], $pkg['sessions'], $price, Time::toDb($this->db->now())]
                );
            }
            $this->insertCheckout($ref, $userId, 'pack', (string) $id, $price * 100);
            return (string) $id;
        });
        $url = $this->initialize($ref, [
            'email' => (string) $user['email'],
            'amount' => $price * 100,
            'currency' => 'ZAR',
            'channels' => ['card', 'eft'],
            'metadata' => ['kind' => 'pack', 'user_id' => $userId, 'pack_request_id' => $packRequestId],
        ]);
        return ['checkoutUrl' => $url, 'reference' => $ref];
    }

    /**
     * @param array<string,mixed> $user
     * @return array{checkoutUrl:string,reference:string}
     */
    public function startMembershipCheckout(array $user, bool $acceptTerms, bool $offersOptIn): array
    {
        $this->requireEnabled();
        if ($this->settings->planCode() === '') {
            throw new DomainError('conflict', 'Membership is not switched on');
        }
        if (!$acceptTerms) {
            throw new DomainError('validation', 'Please accept the membership terms to continue.');
        }
        $userId = (string) $user['id'];
        $m = $this->membershipRow($userId);
        if ($m !== null && (int) $m['renews'] === 1 && in_array($m['status'], ['active', 'attention'], true)) {
            throw new DomainError('conflict', 'You are already a member.');
        }
        $this->throttle($userId);
        if ($offersOptIn) {
            $this->setOffers($userId, true, 'membership_checkout');
        }
        $ref = self::newReference();
        $this->db->transaction(function () use ($userId, $ref): void {
            if ($this->db->val('SELECT 1 FROM memberships WHERE user_id = ?', [$userId]) === null) {
                $this->db->run("INSERT INTO memberships (user_id, status, renews, paid_months, updated_at) VALUES (?, 'pending', 0, 0, ?)", [$userId, Time::toDb($this->db->now())]);
            }
            $this->insertCheckout($ref, $userId, 'membership', null, $this->settings->membershipPriceZar() * 100);
        });
        $url = $this->initialize($ref, [
            'email' => (string) $user['email'],
            'plan' => $this->settings->planCode(),
            'channels' => ['card'],
            'metadata' => ['kind' => 'membership', 'user_id' => $userId],
        ]);
        return ['checkoutUrl' => $url, 'reference' => $ref];
    }

    private function requireEnabled(): void
    {
        if (!$this->settings->enabled()) {
            throw new DomainError('conflict', self::NOT_ON);
        }
    }

    private function throttle(string $userId): void
    {
        if (!$this->limiter->hit('checkout_user', $userId, self::CHECKOUTS_PER_HOUR, 3600)) {
            throw new DomainError('rate_limited', 'Too many payment attempts. Please try again later.');
        }
    }

    private static function newReference(): string
    {
        return 'se_' . bin2hex(random_bytes(12));
    }

    private function insertCheckout(string $ref, string $userId, string $kind, ?string $packRequestId, int $cents): void
    {
        $this->db->run(
            "INSERT INTO payment_checkouts (reference, user_id, kind, pack_request_id, amount_cents, status, created_at) VALUES (?,?,?,?,?,'pending',?)",
            [$ref, $userId, $kind, $packRequestId, $cents, Time::toDb($this->db->now())]
        );
    }

    /** @param array<string,mixed> $payload @return string the hosted payment page */
    private function initialize(string $ref, array $payload): string
    {
        $payload += ['reference' => $ref, 'callback_url' => $this->config->baseUrl() . '/api/payments/paystack/return'];
        try {
            $data = $this->client()->initialize($payload);
            $url = $data['authorization_url'] ?? null;
            if (!is_string($url) || !str_starts_with($url, 'https://') || ($data['reference'] ?? $ref) !== $ref) {
                throw new PaystackException('Paystack gave no payment page');
            }
            return $url;
        } catch (PaystackException $e) {
            $this->db->run("UPDATE payment_checkouts SET status = 'failed', completed_at = ? WHERE reference = ?", [Time::toDb($this->db->now()), $ref]);
            Log::error('Paystack initialize failed: ' . $e->getMessage());
            throw new DomainError('server', 'The payment page could not be opened. Please try again in a moment.');
        }
    }

    // ---------- return route ----------

    /** The browser comes back from the payment page. Verifies with the provider, applies once, and says where to send the browser. */
    public function handleReturn(string $reference, string $ip = ''): string
    {
        $base = $this->config->baseUrl();
        $co = preg_match('/^se_[0-9a-f]{24}\z/', $reference) === 1
            ? $this->db->one('SELECT * FROM payment_checkouts WHERE reference = ?', [$reference])
            : null;
        if ($co === null) {
            return $base . '/#/packs?payment=failed';
        }
        $page = $co['kind'] === 'membership' ? '/#/membership' : '/#/packs';
        return $base . $page . '?payment=' . $this->returnState($co, $ip);
    }

    /** @param array<string,mixed> $co @return 'success'|'pending'|'failed' */
    private function returnState(array $co, string $ip): string
    {
        if ($co['status'] === 'success') {
            return 'success';
        }
        if ($this->settings->keyProblem() !== null) {
            return 'pending';
        }
        $ref = (string) $co['reference'];
        // Anonymous route, one provider call per hit: a reference holder cannot burn our provider quota or the shared host's time.
        if (!$this->limiter->hit('payment_return', $ip, self::RETURN_PER_10_MIN, 600)) {
            return 'pending'; // the webhook or the cron settles it
        }
        try {
            $verified = $this->client()->verify($ref);
        } catch (PaystackException) {
            return 'pending';
        }
        if (($verified['reference'] ?? null) !== $ref) {
            return 'failed';
        }
        $r = $this->applier->applyCharge('return.verify', 'return:' . $ref, $verified, false);
        return match ($r['outcome']) {
            'applied', 'duplicate' => 'success',
            'pending' => 'pending',
            default => 'failed',
        };
    }

    /** The price this user pays for a pack: the member price while it applies, else the list price. Online and manual requests both use it. */
    public function priceFor(string $userId, int $priceZar): int
    {
        return $this->settings->memberPriceActive($this->membershipRow($userId)) ? $this->settings->memberPrice($priceZar) : $priceZar;
    }

    // ---------- membership ----------

    /** @return array<string,mixed>|null */
    private function membershipRow(string $userId): ?array
    {
        return $this->db->one('SELECT * FROM memberships WHERE user_id = ?', [$userId]);
    }

    /** @return array<string,mixed> Membership */
    public function membership(string $userId): array
    {
        $m = $this->membershipRow($userId);
        $u = $this->db->one('SELECT offers_opt_in_at, offers_opt_out_at FROM users WHERE id = ?', [$userId]) ?? [];
        $out = ['status' => $m === null ? 'none' : (string) $m['status'], 'priceZar' => $this->settings->membershipPriceZar()];
        if ($m !== null && $m['paid_until'] !== null) {
            $out['paidUntil'] = Time::iso((string) $m['paid_until']);
        }
        if ($m !== null && $m['started_at'] !== null) {
            $out['startedAt'] = Time::iso((string) $m['started_at']);
        }
        $out['renews'] = $m !== null && (int) $m['renews'] === 1;
        $out['paidMonths'] = $m === null ? 0 : (int) $m['paid_months'];
        $out['memberPriceActive'] = $this->settings->memberPriceActive($m);
        if ($m !== null && $m['card_last4'] !== null) {
            $out['cardLast4'] = (string) $m['card_last4'];
        }
        if ($m !== null && $m['last_failure_at'] !== null) {
            $out['lastFailureAt'] = Time::iso((string) $m['last_failure_at']);
        }
        $in = $u['offers_opt_in_at'] ?? null;
        $out['offersOptIn'] = $in !== null && ($u['offers_opt_out_at'] ?? null) === null;
        if ($in !== null && $out['offersOptIn']) {
            $out['offersOptInAt'] = Time::iso((string) $in);
        }
        return $out;
    }

    /** @return list<array<string,mixed>> MemberSummary */
    public function members(): array
    {
        $out = [];
        foreach ($this->db->all('SELECT user_id FROM memberships ORDER BY updated_at DESC, user_id LIMIT 500') as $r) {
            $user = $this->db->one('SELECT * FROM users WHERE id = ?', [$r['user_id']]);
            if ($user !== null) {
                $out[] = ['user' => Presenter::user($user), 'membership' => $this->membership((string) $r['user_id'])];
            }
        }
        return $out;
    }

    /** @return array<string,mixed> Membership */
    public function cancelMembership(string $userId): array
    {
        $m = $this->membershipRow($userId);
        if ($m === null || $m['subscription_code'] === null || $m['email_token_enc'] === null) {
            throw new DomainError('conflict', 'There is no membership to cancel.');
        }
        if ((int) $m['renews'] === 0) {
            return $this->membership($userId); // already cancelled
        }
        try {
            $this->client()->disableSubscription((string) $m['subscription_code'], $this->crypto->decrypt((string) $m['email_token_enc']));
        } catch (PaystackException $e) {
            Log::error('Paystack cancel failed: ' . $e->getMessage());
            throw new DomainError('server', 'We could not cancel just now. Please try again in a moment.');
        }
        $this->db->transaction(function () use ($userId): void {
            $now = Time::toDb($this->db->now());
            $this->db->run(
                "UPDATE memberships SET renews = 0, status = CASE WHEN status IN ('active','attention') THEN 'cancelled' ELSE status END, updated_at = ? WHERE user_id = ?",
                [$now, $userId]
            );
            $this->applier->recordEvent('cancel:' . $userId . ':' . $now, 'membership.cancel', null, $userId, null, 'applied', 'Member cancelled, access stays until paid_until');
        });
        return $this->membership($userId);
    }

    /** @return string the provider's page where the member replaces the card */
    public function cardUpdateLink(string $userId): string
    {
        $m = $this->membershipRow($userId);
        if ($m === null || $m['subscription_code'] === null) {
            throw new DomainError('conflict', 'There is no membership to update.');
        }
        try {
            return $this->client()->manageLink((string) $m['subscription_code']);
        } catch (PaystackException $e) {
            Log::error('Paystack manage link failed: ' . $e->getMessage());
            throw new DomainError('server', 'We could not open the card page just now. Please try again in a moment.');
        }
    }

    /** Owner action: Paystack emails the member the card-update link. At most once per 24 hours per member. */
    public function sendCardUpdateEmail(string $userId): void
    {
        $m = $this->membershipRow($userId);
        if ($m === null || $m['subscription_code'] === null) {
            throw new DomainError('not_found', 'That person has no membership subscription.');
        }
        if (!$this->limiter->hit('card_link_member', $userId, 1, 86400)) {
            throw new DomainError('rate_limited', 'A card link was already sent to this member in the last 24 hours.');
        }
        try {
            $this->client()->sendManageEmail((string) $m['subscription_code']);
        } catch (PaystackException $e) {
            $this->limiter->reset('card_link_member', $userId);
            Log::error('Paystack manage email failed: ' . $e->getMessage());
            throw new DomainError('server', 'The card link could not be sent just now. Please try again in a moment.');
        }
    }

    /** Best effort, after commit: switch off a subscription that a newer one replaced. The provider may say it is off already. */
    public function disableReplaced(string $code, string $token): void
    {
        try {
            $this->client()->disableSubscription($code, $token);
        } catch (PaystackException | DomainError $e) {
            Log::error('Paystack could not switch off a replaced subscription: ' . $e->getMessage());
        }
    }

    /** After a failed renewal: our own email with the card-update link. Never throws. */
    public function sendCardUpdateMail(string $userId): void
    {
        try {
            $user = $this->db->one('SELECT * FROM users WHERE id = ?', [$userId]);
            if ($user === null) {
                return;
            }
            try {
                $url = $this->cardUpdateLink($userId);
            } catch (DomainError) {
                $url = null;
            }
            $this->notifier->cardUpdate($user, $url);
        } catch (\Throwable $e) {
            Log::error('Card update mail failed: ' . $e->getMessage());
        }
    }

    // ---------- offers consent (POPIA s69) ----------

    /** @return array<string,mixed> Membership */
    public function setOffersOptIn(string $userId, bool $optIn): array
    {
        $this->setOffers($userId, $optIn, 'account');
        return $this->membership($userId);
    }

    private function setOffers(string $userId, bool $optIn, string $source): void
    {
        $u = $this->db->one('SELECT offers_opt_in_at, offers_opt_out_at FROM users WHERE id = ?', [$userId]);
        if ($u === null) {
            throw new DomainError('not_found', 'User not found');
        }
        $now = Time::toDb($this->db->now());
        if ($optIn) {
            if ($u['offers_opt_in_at'] !== null && $u['offers_opt_out_at'] === null) {
                return; // already opted in: keep the first proof
            }
            $this->db->run(
                'UPDATE users SET offers_opt_in_at = ?, offers_opt_in_source = ?, offers_consent_version = ?, offers_opt_out_at = NULL WHERE id = ?',
                [$now, $source, self::CONSENT_VERSION, $userId]
            );
            return;
        }
        $this->db->run('UPDATE users SET offers_opt_out_at = ? WHERE id = ?', [$now, $userId]);
    }

    // ---------- owner ----------

    /** @return list<array<string,mixed>> PaymentEvent */
    public function events(int $limit = 100): array
    {
        $rows = $this->db->all('SELECT * FROM payment_events ORDER BY id DESC LIMIT ' . max(1, min(500, $limit)));
        return array_map(static function (array $r): array {
            $e = ['id' => (string) $r['id'], 'type' => (string) $r['type']];
            if ($r['reference'] !== null) {
                $e['reference'] = (string) $r['reference'];
            }
            if ($r['user_id'] !== null) {
                $e['userId'] = (string) $r['user_id'];
            }
            if ($r['amount_cents'] !== null) {
                $c = (int) $r['amount_cents'];
                $e['amountZar'] = $c % 100 === 0 ? intdiv($c, 100) : $c / 100;
            }
            $e['outcome'] = (string) $r['outcome'];
            if ($r['note'] !== null && $r['note'] !== '') {
                $e['note'] = (string) $r['note'];
            }
            $e['receivedAt'] = Time::iso((string) $r['received_at']);
            return $e;
        }, $rows);
    }

    // ---------- cron ----------

    /** @return array<string,int> */
    public function reconcile(float $budgetSeconds = self::RECONCILE_BUDGET_SECONDS): array
    {
        // Every provider call can take 8 s and the cron runs on shared hosting: stop at the budget, the next run carries on.
        $deadline = microtime(true) + $budgetSeconds;
        $out = ['lapsed' => $this->applier->lapseExpired(), 'verified' => 0, 'applied' => 0, 'abandoned' => 0, 'errors' => 0, 'differences' => 0, 'truncated' => 0];
        if ($this->settings->keyProblem() !== null) {
            return $out;
        }
        $now = $this->db->now();
        $due = $this->db->all(
            "SELECT reference, created_at FROM payment_checkouts WHERE status = 'pending' AND created_at < ? ORDER BY created_at LIMIT 50",
            [Time::toDb($now->modify('-' . self::PENDING_VERIFY_AFTER_MINUTES . ' minutes'))]
        );
        $abandonBefore = Time::toDb($now->modify('-' . self::ABANDON_AFTER_HOURS . ' hours'));
        foreach ($due as $row) {
            if (microtime(true) >= $deadline) {
                $out['truncated'] = 1;
                return $out;
            }
            $ref = (string) $row['reference'];
            $state = 'pending';
            try {
                $verified = $this->client()->verify($ref);
                $out['verified']++;
                if (($verified['reference'] ?? null) === $ref) {
                    $state = $this->applier->applyCharge('cron.verify', 'cron:' . $ref, $verified, false)['outcome'];
                }
            } catch (PaystackException $e) {
                if ($e->httpStatus !== 404) { // 404: the customer never reached the payment page
                    $out['errors']++;
                    continue;
                }
            }
            if ($state === 'applied') {
                $out['applied']++;
            } elseif ($state === 'pending' && (string) $row['created_at'] < $abandonBefore) {
                $this->applier->closeCheckout($ref, 'abandoned');
                $out['abandoned']++;
            }
        }
        foreach ($this->db->all("SELECT user_id, subscription_code, renews FROM memberships WHERE status IN ('active','attention') AND subscription_code IS NOT NULL ORDER BY user_id LIMIT 100") as $m) {
            if (microtime(true) >= $deadline) {
                $out['truncated'] = 1;
                break;
            }
            try {
                $remote = $this->client()->fetchSubscription((string) $m['subscription_code']);
            } catch (PaystackException) {
                $out['errors']++;
                continue;
            }
            $status = (string) ($remote['status'] ?? '');
            if ((int) $m['renews'] === 1 && in_array($status, ['cancelled', 'complete', 'non-renewing'], true)) {
                $out['differences']++;
                Log::error('Paystack reconcile: member ' . $m['user_id'] . ' renews here but the subscription is ' . $status . ' at the provider');
            }
        }
        return $out;
    }
}
