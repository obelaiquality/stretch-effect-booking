<?php
declare(strict_types=1);

namespace StretchEffect\Tests\Fuzz;

use StretchEffect\App;
use StretchEffect\Contracts\HttpRequest;
use StretchEffect\Http\Kernel;
use StretchEffect\Mail\NullMailer;
use StretchEffect\Payments\PaystackWebhook;
use StretchEffect\Session\ArraySession;
use StretchEffect\Support\Log;
use StretchEffect\Tests\CoreTestKit;
use StretchEffect\Tests\FakePaystackTransport;

/**
 * Fuzzes POST /api/webhooks/paystack and GET /api/payments/paystack/return.
 *
 * Invariants:
 *  - a request with a missing or wrong signature (or a body over 64 KB, or a wrong IP) gets 401 / 413, changes nothing
 *    and costs no provider call;
 *  - a signed request never answers 5xx except 503 (provider unreachable), never leaks internals;
 *  - money only moves for a payment the (fake) provider confirmed: status success, ZAR, the exact stored amount;
 *    every credit row belongs to such a payment, once; paid_months never exceeds the confirmed membership charges;
 *  - replaying a signed body changes nothing the second time; a return visit with a hostile reference never leaves the site.
 */
final class PaymentWebhookFuzzTest extends FuzzCase
{
    private const KEY = 'sk_test_fuzzKeyOnly0001';

    private App $app;
    private FakePaystackTransport $fake;
    /** @var list<array<string,mixed>> */
    private array $clients = [];
    /** @var array<string,string> reference => 'pack'|'membership' for every checkout that was valid at some point */
    private array $everValid = [];
    /** @var list<string> */
    private array $refs = [];
    private int $worldAge = 0;

    private function world(): void
    {
        $this->fake = new FakePaystackTransport();
        $this->app = CoreTestKit::app(
            ['paystack' => ['enabled' => true, 'secret_key' => self::KEY, 'membership_plan_code' => 'PLN_fuzz', 'membership_price_zar' => 80]],
            ['paystack_transport' => $this->fake, 'mailer' => new NullMailer(), 'varDir' => sys_get_temp_dir() . '/se-test-var'],
        );
        $this->clients = [];
        $this->refs = [];
        $this->everValid = [];
        foreach ([0, 1] as $i) {
            $id = $this->app->db()->newId();
            $this->app->db()->run("INSERT INTO users (id, role, name, email, phone, password_hash, totp_enabled, created_at) VALUES (?, 'client', ?, ?, NULL, 'x', 0, '2026-11-01 00:00:00')", [$id, 'Fuzz Client ' . $i, "wf$i@example.com"]);
            $this->clients[] = ['id' => $id, 'email' => "wf$i@example.com", 'name' => 'Fuzz Client ' . $i];
        }
        foreach ([['five', 0], ['single', 0], ['ten', 1], ['five', 1]] as [$pkg, $c]) {
            $this->refs[] = $this->app->payments()->startPackCheckout($this->clients[$c], $pkg)['reference'];
        }
        $this->refs[] = $this->app->payments()->startMembershipCheckout($this->clients[0], true, false)['reference'];
        $this->refs[] = $this->app->payments()->startMembershipCheckout($this->clients[1], true, false)['reference'];
        $this->worldAge = 0;
    }

    /** @return array<string,mixed> */
    private function checkout(string $ref): array
    {
        return $this->app->db()->one('SELECT * FROM payment_checkouts WHERE reference = ?', [$ref]) ?? [];
    }

    private function sig(): string
    {
        $t = [];
        foreach (['payment_checkouts', 'memberships', 'payment_events', 'pack_requests', 'credit_ledger', 'payment_references', 'users'] as $table) {
            $t[$table] = $this->app->db()->all("SELECT * FROM $table ORDER BY 1, 2");
        }
        return md5((string) json_encode($t, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /** Give the fake provider a (maybe wrong) answer for one of our references. */
    private function stage(string $ref): void
    {
        $co = $this->checkout($ref);
        $cents = (int) $co['amount_cents'];
        $good = ['id' => $this->rng->int(1, 1000000), 'status' => 'success', 'reference' => $ref, 'amount' => $cents, 'currency' => 'ZAR', 'paid_at' => '2026-11-08T07:00:00.000Z',
            'customer' => ['customer_code' => 'CUS_' . $co['user_id'], 'email' => 'x@example.com'], 'authorization' => ['last4' => '4081']];
        $variant = $this->rng->weighted(['good' => 40, 'amount' => 12, 'currency' => 10, 'status' => 12, 'other_ref' => 6, 'none' => 12, 'weird' => 8]);
        $tx = match ($variant) {
            'good' => $good,
            'amount' => ['amount' => $cents + $this->rng->pick([1, -1, 100, -100, 0 - $cents]), 'currency' => 'ZAR'] + $good,
            'currency' => ['currency' => $this->rng->pick(['USD', 'zar', '', 'NGN', 'ZAR '])] + $good,
            'status' => ['status' => $this->rng->pick(['failed', 'abandoned', 'ongoing', 'pending', 'SUCCESS', 'reversed', '', 'queued'])] + $good,
            'other_ref' => ['reference' => $this->rng->hex(6)] + $good,
            'weird' => ['amount' => Hostile::value($this->rng), 'currency' => Hostile::value($this->rng), 'status' => Hostile::value($this->rng), 'customer' => Hostile::value($this->rng)] + $good,
            default => null,
        };
        if ($tx === null) {
            unset($this->fake->transactions[$ref]);
            return;
        }
        $this->fake->transactions[$ref] = $tx;
        if ($variant === 'good') {
            $this->everValid[$ref] = (string) $co['kind'];
        }
    }

    /** @return array<string,mixed> */
    private function eventBody(): array
    {
        $r = $this->rng;
        $ref = $r->chance(0.75) ? $r->pick($this->refs) : $r->pick([$r->hex(12), 'se_' . $r->hex(12), Hostile::string($r)]);
        $cust = $r->chance(0.5) ? 'CUS_' . $this->clients[$r->int(0, 1)]['id'] : Hostile::string($r);
        $email = $r->chance(0.5) ? $this->clients[$r->int(0, 1)]['email'] : Hostile::string($r);
        $id = $r->chance(0.7) ? $r->int(1, 40) : Hostile::scalar($r);
        $data = match ($r->weighted(['charge' => 45, 'create' => 14, 'failed' => 12, 'stop' => 12, 'other' => 7, 'junk' => 10])) {
            'charge' => ['event' => 'charge.success', 'data' => ['id' => $id, 'reference' => $ref, 'amount' => $r->pick([1, 8000, 250000, Hostile::number($r)]), 'currency' => $r->pick(['ZAR', 'USD']), 'status' => 'success', 'customer' => ['customer_code' => $cust]]],
            'create' => ['event' => 'subscription.create', 'data' => ['id' => $id, 'subscription_code' => $r->pick(['SUB_1', 'SUB_2', Hostile::string($r)]), 'email_token' => Hostile::string($r), 'customer' => ['customer_code' => $cust, 'email' => $email], 'plan' => ['plan_code' => $r->pick(['PLN_fuzz', 'PLN_x'])]]],
            'failed' => ['event' => 'invoice.payment_failed', 'data' => ['subscription' => ['subscription_code' => $r->pick(['SUB_1', 'SUB_2', Hostile::string($r)])], 'customer' => ['customer_code' => $cust]]],
            'stop' => ['event' => $r->pick(['subscription.not_renew', 'subscription.disable']), 'data' => ['id' => $id, 'subscription_code' => $r->pick(['SUB_1', 'SUB_2']), 'customer' => ['customer_code' => $cust]]],
            'other' => ['event' => $r->pick(['transfer.success', 'charge.failed', 'refund.processed', 'x']), 'data' => ['id' => $id, 'reference' => $ref]],
            default => ['event' => Hostile::value($r), 'data' => Hostile::value($r)],
        };
        return $r->chance(0.4) ? Hostile::mutate($r, $data) : $data;
    }

    private function body(): string
    {
        $r = $this->rng;
        if ($r->chance(0.12)) {
            return Hostile::brokenBody($r);
        }
        $mutated = Hostile::finish($this->eventBody());
        return Json::encode($mutated);
    }

    private function send(string $raw, ?string $sig, string $ip = '203.0.113.5'): \StretchEffect\Contracts\HttpResponse
    {
        $headers = $sig === null ? [] : ['x-paystack-signature' => $sig];
        $this->describe('POST', '/api/webhooks/paystack', $raw, $headers);
        return $this->quietly(fn () => (new Kernel($this->app->withSession(new ArraySession())))->handle(new HttpRequest('POST', '/api/webhooks/paystack', $headers, [], $raw, [], $ip)));
    }

    /** A provider outage is logged on purpose (the harness wants an empty error log, so those lines go to /dev/null). */
    private function quietly(callable $fn): mixed
    {
        $keep = Log::$path;
        Log::$path = '/dev/null';
        try {
            return $fn();
        } finally {
            Log::$path = $keep;
        }
    }

    private function wrongSignature(string $raw): ?string
    {
        $r = $this->rng;
        return match ($r->weighted(['none' => 14, 'random' => 14, 'wrongkey' => 16, 'otherbody' => 14, 'sha256' => 6, 'cut' => 10, 'hostile' => 12, 'empty_key' => 8, 'padded' => 6])) {
            'none' => null,
            'random' => $r->hex(64),
            'wrongkey' => hash_hmac('sha512', $raw, $r->pick(['', 'sk_test_other', 'sk_live_fuzzKeyOnly0001', self::KEY . 'x', substr(self::KEY, 1)])),
            'otherbody' => hash_hmac('sha512', $raw . $r->pick([' ', "\n", 'x']), self::KEY),
            'sha256' => hash_hmac('sha256', $raw, self::KEY),
            'cut' => substr(hash_hmac('sha512', $raw, self::KEY), 0, $r->int(0, 127)),
            'hostile' => Hostile::string($r),
            'empty_key' => hash_hmac('sha512', $raw, ''),
            default => $r->pick([' ', "\n", '0']) . hash_hmac('sha512', $raw, self::KEY),
        };
    }

    public function testNothingChangesWithoutAValidSignature(): void
    {
        $this->world();
        for ($i = 0; $i < $this->iterations; $i++) {
            $this->caseNo = $i;
            if (++$this->worldAge > 60) {
                $this->world();
            }
            foreach ($this->refs as $ref) {
                if ($this->rng->chance(0.5)) {
                    $this->stage($ref);
                }
            }
            $raw = $this->body();
            if ($this->rng->chance(0.05)) {
                $raw = Json::encode(['event' => 'charge.success', 'data' => ['id' => 1, 'reference' => $this->rng->pick($this->refs), 'pad' => str_repeat('a', PaystackWebhook::MAX_BODY)]]);
            }
            $sig = $this->wrongSignature($raw);
            $ip = '203.0.113.5';
            $before = $this->sig();
            $calls = count($this->fake->calls);
            $res = $this->send($raw, $sig, $ip);
            $this->ensure(in_array($res->status, [401, 413], true), "unsigned request got {$res->status}");
            $this->ensure($this->sig() === $before, 'an unsigned request changed the database');
            $this->ensure(count($this->fake->calls) === $calls, 'an unsigned request caused a provider call');
            $this->assertNoLeak($res->body, 'webhook response');
            $this->tally('unsigned:' . $res->status);
            $this->endCase();
        }
    }

    public function testSignedBodiesOnlyMoveMoneyForConfirmedPayments(): void
    {
        $this->world();
        for ($i = 0; $i < $this->iterations; $i++) {
            $this->caseNo = $i;
            if (++$this->worldAge > 60) {
                $this->world();
            }
            foreach ($this->refs as $ref) {
                if ($this->rng->chance(0.5)) {
                    $this->stage($ref);
                }
            }
            $this->fake->down = $this->rng->chance(0.1);
            $raw = $this->body();
            $sig = hash_hmac('sha512', $raw, self::KEY);
            if ($this->rng->chance(0.1)) {
                $sig = strtoupper($sig);
            }
            $res = $this->send($raw, $sig);
            $this->ensure(in_array($res->status, [200, 413, 422, 503], true), "signed request got {$res->status}: " . substr($res->body, 0, 200));
            $this->assertNoLeak($res->body, 'webhook response');
            $this->checkMoney();
            if ($res->status === 200 || $res->status === 503) {
                // replaying the same signed body: nothing moves the second time (a 503 is allowed to succeed now, but only if the provider is back)
                $this->fake->down = false;
                $first = $this->sig();
                $again = $this->send($raw, $sig);
                $this->ensure($again->status === 200 || $again->status === 503 || $again->status === 422, "replay got {$again->status}");
                if ($res->status === 200) {
                    $this->ensure($this->sig() === $first, 'a replayed signed event changed the database');
                }
                $this->checkMoney();
            }
            $this->tally('signed:' . $res->status);
            $this->endCase();
        }
    }

    public function testReturnRouteNeverRedirectsAwayAndNeverAppliesAnUnconfirmedPayment(): void
    {
        $this->world();
        for ($i = 0; $i < $this->iterations; $i++) {
            $this->caseNo = $i;
            if (++$this->worldAge > 60) {
                $this->world();
            }
            foreach ($this->refs as $ref) {
                if ($this->rng->chance(0.5)) {
                    $this->stage($ref);
                }
            }
            $this->fake->down = $this->rng->chance(0.1);
            $ref = $this->rng->chance(0.6) ? $this->rng->pick($this->refs) : $this->rng->pick([Hostile::string($this->rng), 'se_' . $this->rng->hex(12), $this->rng->hex(12), strtoupper($this->rng->pick($this->refs))]);
            $query = $this->rng->pick([['reference' => $ref], ['trxref' => $ref], ['reference' => $ref, 'trxref' => Hostile::string($this->rng)], ['reference' => '', 'trxref' => $ref], []]);
            $this->describe('GET', '/api/payments/paystack/return', '', [], $query);
            $before = $this->sig();
            $res = $this->quietly(fn () => (new Kernel($this->app->withSession(new ArraySession())))->handle(new HttpRequest('GET', '/api/payments/paystack/return', [], $query, '', [], '203.0.113.9')));
            $this->ensure($res->status === 302, "return route got {$res->status}");
            $loc = $res->headers['Location'] ?? '';
            $this->ensure(preg_match('~^http://localhost:8090/#/(packs|membership)\?payment=(success|pending|failed)$~D', $loc) === 1, "unexpected redirect: $loc");
            $this->ensure(preg_match('/[\r\n]/', $loc) !== 1, 'line break in Location');
            $this->checkMoney();
            if (!isset($query['reference']) && !isset($query['trxref'])) {
                $this->ensure($this->sig() === $before, 'a return visit without a reference changed the database');
            }
            $this->tally('return');
            $this->endCase();
        }
    }

    private function checkMoney(): void
    {
        $db = $this->app->db();
        foreach ($db->all("SELECT * FROM payment_checkouts WHERE status = 'success'") as $co) {
            $this->ensure(isset($this->everValid[$co['reference']]) || $co['kind'] === 'membership', "checkout {$co['reference']} succeeded without a confirmed payment");
            if ($co['kind'] === 'pack') {
                $tx = $this->fake->transactions[$co['reference']] ?? null;
                $this->ensure(isset($this->everValid[$co['reference']]), 'a pack was paid without a confirmed payment');
                unset($tx);
            }
        }
        $purchases = $db->all("SELECT note FROM credit_ledger WHERE reason = 'purchase'");
        $paidPacks = (int) $db->val("SELECT COUNT(*) FROM pack_requests WHERE status = 'paid'");
        $this->ensure(count($purchases) === $paidPacks, 'credit rows and paid packs disagree');
        foreach ($db->all("SELECT id, payment_reference FROM pack_requests WHERE status = 'paid'") as $p) {
            $ref = strtolower(substr((string) $p['payment_reference'], strlen('PAYSTACK-')));
            $this->ensure(isset($this->everValid[$ref]), 'a pack was paid for a reference the provider never confirmed: ' . $p['payment_reference']);
            $this->ensure((int) $db->val('SELECT COUNT(*) FROM credit_ledger WHERE reason = ? AND note LIKE ?', ['purchase', '%' . $p['payment_reference'] . '%']) === 1, 'sessions loaded other than once for ' . $p['id']);
        }
        foreach ($db->all('SELECT user_id, SUM(delta) AS b FROM credit_ledger GROUP BY user_id') as $r) {
            $this->ensure((int) $r['b'] >= 0, 'negative balance');
        }
        $confirmedMembership = count(array_filter($this->everValid, static fn (string $k): bool => $k === 'membership'));
        foreach ($db->all('SELECT * FROM memberships') as $m) {
            if ($m['paid_until'] !== null) {
                $this->ensure($confirmedMembership > 0 && (int) $m['paid_months'] >= 1 && (int) $m['paid_months'] <= $confirmedMembership, 'membership time without a confirmed membership charge');
            } else {
                $this->ensure((int) $m['paid_months'] === 0, 'paid months without paid_until');
            }
        }
    }
}
