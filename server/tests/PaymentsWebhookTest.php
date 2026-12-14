<?php
declare(strict_types=1);

namespace StretchEffect\Tests;

use StretchEffect\Payments\PaystackWebhook;

/** The webhook door: signature, size, IP list, key problems, event keys. Nothing here may change state unless signed. */
final class PaymentsWebhookTest extends PaymentsTestCase
{
    /** Everything that money or access could depend on. */
    private function sig(): string
    {
        $t = [];
        foreach (['payment_checkouts', 'memberships', 'payment_events', 'pack_requests', 'credit_ledger', 'payment_references'] as $table) {
            $t[$table] = $this->app->db()->all("SELECT * FROM $table ORDER BY 1");
        }
        return md5(json_encode($t));
    }

    private function pending(): string
    {
        $ref = $this->startPack();
        $this->provider($ref, 250000);
        return $ref;
    }

    public function testBadSignatureIs401AndChangesNothing(): void
    {
        $ref = $this->pending();
        $before = $this->sig();
        $payload = ['event' => 'charge.success', 'data' => ['id' => 1, 'reference' => $ref]];
        $raw = json_encode($payload);
        foreach ([
            hash_hmac('sha512', $raw, 'sk_test_someOtherKey'),
            hash_hmac('sha512', $raw . ' ', self::KEY),
            hash_hmac('sha256', $raw, self::KEY),
            substr(self::sign($raw), 0, 127),
            self::sign($raw) . '0',
            'x', '', str_repeat('0', 128), strtoupper(self::sign($raw)) . "\n", ' ' . self::sign($raw),
        ] as $bad) {
            $r = $this->hook($payload, $bad, [], $raw);
            $this->assertSame(401, $r->status, $bad);
            $this->assertSame('{"error":{"code":"unauthorized","message":"Invalid signature"}}', $r->body);
        }
        $this->assertSame($before, $this->sig());
        $this->assertSame(0, $this->balance());
        $this->assertSame([], $this->fake->callsTo('verify'), 'an unsigned request costs no provider call');
    }

    public function testMissingSignatureIs401AndChangesNothing(): void
    {
        $ref = $this->pending();
        $before = $this->sig();
        $r = $this->hook(['event' => 'charge.success', 'data' => ['id' => 1, 'reference' => $ref]], null);
        $this->assertSame(401, $r->status);
        $this->assertSame($before, $this->sig());
        $this->assertSame(0, $this->balance());
    }

    public function testTheNewPaystackSignatureHeaderIsNotAccepted(): void
    {
        $ref = $this->pending();
        $raw = json_encode(['event' => 'charge.success', 'data' => ['id' => 1, 'reference' => $ref]]);
        $r = (new \StretchEffect\Http\Kernel($this->anon()))->handle(new \StretchEffect\Contracts\HttpRequest('POST', '/api/webhooks/paystack', ['paystack-signature' => self::sign($raw)], [], $raw, [], '203.0.113.5'));
        $this->assertSame(401, $r->status);
        $this->assertSame(0, $this->balance());
    }

    public function testUppercaseHexSignatureIsAccepted(): void
    {
        $ref = $this->pending();
        $raw = json_encode(['event' => 'charge.success', 'data' => ['id' => 1, 'reference' => $ref]]);
        $this->assertSame(200, $this->hook([], strtoupper(self::sign($raw)), [], $raw)->status);
        $this->assertSame(5, $this->balance());
    }

    public function testSignatureCoversTheExactRawBody(): void
    {
        $ref = $this->pending();
        $raw = '{"event":"charge.success",  "data":{"id":1,"reference":"' . $ref . '"}}'; // odd spacing: only the raw bytes verify
        $this->assertSame(200, $this->hook([], self::sign($raw), [], $raw)->status);
        $this->assertSame(5, $this->balance());
    }

    public function testNoKeyMeansNothingIsAcceptedEvenWithAnEmptyKeySignature(): void
    {
        $raw = json_encode(['event' => 'charge.success', 'data' => ['id' => 1, 'reference' => 'x']]);
        foreach ([['secret_key' => ''], ['secret_key' => 'sk_live_realKeyShapedValue1'], ['secret_key' => 'not-a-key'], ['secret_key' => 'sk_test_'], ['enabled' => false, 'secret_key' => '']] as $over) {
            $app = \StretchEffect\App::fromConfig(CoreTestKit::config(['paystack' => $over + ['enabled' => true]]), ['db' => $this->app->db(), 'paystack_transport' => $this->fake, 'session' => new \StretchEffect\Session\ArraySession()]);
            foreach ([hash_hmac('sha512', $raw, ''), hash_hmac('sha512', $raw, (string) $over['secret_key'])] as $sig) {
                $r = (new \StretchEffect\Http\Kernel($app))->handle(new \StretchEffect\Contracts\HttpRequest('POST', '/api/webhooks/paystack', ['x-paystack-signature' => $sig], [], $raw, [], '203.0.113.5'));
                $this->assertSame(401, $r->status, json_encode($over));
            }
        }
        $this->assertSame(0, $this->n('payment_events'));
    }

    public function testDisabledSwitchStillAppliesVerifiedPaymentsAlreadyInFlight(): void
    {
        $ref = $this->pending();
        $app = \StretchEffect\App::fromConfig(CoreTestKit::config(['paystack' => ['enabled' => false, 'secret_key' => self::KEY]]), ['db' => $this->app->db(), 'paystack_transport' => $this->fake, 'session' => new \StretchEffect\Session\ArraySession()]);
        $raw = json_encode(['event' => 'charge.success', 'data' => ['id' => 1, 'reference' => $ref]]);
        $r = (new \StretchEffect\Http\Kernel($app))->handle(new \StretchEffect\Contracts\HttpRequest('POST', '/api/webhooks/paystack', ['x-paystack-signature' => self::sign($raw)], [], $raw, [], '203.0.113.5'));
        $this->assertSame(200, $r->status);
        $this->assertSame(5, $this->balance());
    }

    public function testBodyLimitIs64KB(): void
    {
        $pad = fn (int $bytes): string => json_encode(['event' => 'x.y', 'data' => ['id' => 1, 'pad' => str_repeat('a', $bytes - strlen('{"event":"x.y","data":{"id":1,"pad":""}}'))]]);
        $ok = $pad(PaystackWebhook::MAX_BODY);
        $this->assertSame(PaystackWebhook::MAX_BODY, strlen($ok));
        $this->assertSame(200, $this->hook([], self::sign($ok), [], $ok)->status);
        $big = $pad(PaystackWebhook::MAX_BODY + 1);
        $this->assertSame(PaystackWebhook::MAX_BODY + 1, strlen($big));
        $before = $this->sig();
        $r = $this->hook([], self::sign($big), [], $big);
        $this->assertSame(413, $r->status);
        $this->assertSame($before, $this->sig());
        $this->assertSame(65536, PaystackWebhook::MAX_BODY);
    }

    public function testIpAllowListWhenConfigured(): void
    {
        $this->boot(array_replace_recursive($this->config(), ['paystack' => ['webhook_ips' => ['52.31.139.75', '52.49.173.169']]]));
        $ref = $this->pending();
        $raw = json_encode(['event' => 'charge.success', 'data' => ['id' => 1, 'reference' => $ref]]);
        $this->assertSame(401, $this->hook([], self::sign($raw), [], $raw, '203.0.113.9')->status);
        $this->assertSame(0, $this->balance());
        $this->assertSame(200, $this->hook([], self::sign($raw), [], $raw, '52.49.173.169')->status);
        $this->assertSame(5, $this->balance());
    }

    public function testEmptyAllowListMeansSignatureOnly(): void
    {
        $ref = $this->pending();
        $this->assertSame(200, $this->event('charge.success', ['id' => 1, 'reference' => $ref])->status);
        $this->assertSame(5, $this->balance());
    }

    public function testSignedButMalformedBodiesGet4xxAndStoreNothing(): void
    {
        $before = $this->sig();
        foreach (['', 'not json', '[]', '"x"', '{"event":5,"data":{}}', '{"event":"charge.success"}', '{"data":{}}', '{"event":"Charge.Success","data":{}}', '{"event":"a b","data":{}}', '{"event":"charge.success","data":"x"}', '{"event":"' . str_repeat('a', 61) . '","data":{}}', '{"event":"","data":{}}'] as $raw) {
            $r = $this->hook([], self::sign($raw), [], $raw);
            $this->assertSame(422, $r->status, $raw);
        }
        $this->assertSame($before, $this->sig());
    }

    public function testUnknownEventsAreStoredOnceAsIgnored(): void
    {
        $this->assertSame(200, $this->event('transfer.success', ['id' => 5, 'amount' => 100])->status);
        $this->assertSame(200, $this->event('transfer.success', ['id' => 5, 'amount' => 100])->status);
        $this->assertSame(200, $this->event('customeridentification.failed', ['id' => 6])->status);
        $rows = $this->app->db()->all('SELECT * FROM payment_events ORDER BY id');
        $this->assertCount(2, $rows);
        $this->assertSame(['transfer.success:5', 'transfer.success', 'ignored', 'Event type not used by this app'], [$rows[0]['event_key'], $rows[0]['type'], $rows[0]['outcome'], $rows[0]['note']]);
        $this->assertSame([], $this->fake->calls);
    }

    public function testEventsWithoutAnIdGetADistinctKeyPerBody(): void
    {
        $this->assertSame(200, $this->event('subscription.disable', ['subscription_code' => 'SUB_a'])->status);
        $this->assertSame(200, $this->event('subscription.disable', ['subscription_code' => 'SUB_b'])->status);
        $this->assertSame(200, $this->event('subscription.disable', ['subscription_code' => 'SUB_a'])->status);
        $keys = array_column($this->app->db()->all('SELECT event_key FROM payment_events ORDER BY id'), 'event_key');
        $this->assertCount(2, $keys);
        $this->assertMatchesRegularExpression('/^subscription\.disable:[0-9a-f]{64}$/', $keys[0]);
        $this->assertNotSame($keys[0], $keys[1]);
        foreach ([['id' => ['x']], ['id' => 'has space'], ['id' => str_repeat('1', 65)], ['id' => null], ['id' => 1.5]] as $i => $d) {
            $this->event('transfer.failed', $d + ['n' => $i]);
        }
        $this->assertSame(5, $this->n('payment_events', "event_key LIKE 'transfer.failed:%' AND LENGTH(event_key) = 80"));
        $this->event('transfer.failed', ['id' => str_repeat('1', 64)]);
        $this->assertSame(1, $this->n('payment_events', "event_key = 'transfer.failed:" . str_repeat('1', 64) . "'"));
        $this->event('transfer.failed', ['id' => 'a.b_c-D9']);
        $this->assertSame(1, $this->n('payment_events', "event_key = 'transfer.failed:a.b_c-D9'"));
    }

    public function testResponsesNeverLeakInternals(): void
    {
        $ref = $this->pending();
        $this->fake->down = true;
        foreach ([$this->event('charge.success', ['id' => 1, 'reference' => $ref]), $this->hook(['event' => 'charge.success', 'data' => []], 'bad'), $this->hook([], self::sign('{}'), [], '{}')] as $r) {
            $this->assertStringNotContainsString(self::KEY, $r->body);
            $this->assertStringNotContainsString('refused', $r->body);
            $this->assertStringNotContainsString('.php', $r->body);
            $this->assertStringNotContainsString('PDO', $r->body);
            $this->assertStringNotContainsString('SQLSTATE', $r->body);
        }
    }

    public function testWebhookNeedsNeitherSessionNorCsrf(): void
    {
        $ref = $this->pending();
        $raw = json_encode(['event' => 'charge.success', 'data' => ['id' => 1, 'reference' => $ref]]);
        // no cookie, no CSRF header: the kernel is called with a bare request
        $r = (new \StretchEffect\Http\Kernel($this->anon()))->handle(new \StretchEffect\Contracts\HttpRequest('POST', '/api/webhooks/paystack', ['x-paystack-signature' => self::sign($raw)], [], $raw, [], '203.0.113.5'));
        $this->assertSame(200, $r->status);
    }

    public function testOtherWritesStillNeedCsrfSoOnlyTheWebhookIsExempt(): void
    {
        foreach (['/api/me/offers', '/api/me/membership/cancel', '/api/me/membership/checkout', '/api/me/membership/card-link'] as $p) {
            $this->assertSame(403, CoreTestKit::call($this->app, 'POST', $p, ['optIn' => true], [], false)['status'], $p);
        }
        $this->owner();
        $this->assertSame(403, CoreTestKit::call($this->app, 'PATCH', '/api/admin/payments/settings', ['discountPercent' => 5], [], false)['status']);
        $this->assertSame(403, CoreTestKit::call($this->app, 'POST', '/api/admin/members/' . str_repeat('a', 16) . '/card-link', null, [], false)['status']);
        // and the webhook path only answers POST
        $this->assertSame(404, $this->call('GET', '/api/webhooks/paystack')['status']);
    }

    public function testEventsWithoutAUsableCustomerCannotMoveMoney(): void
    {
        // a signed charge for a reference that is not ours and a customer that is not a member
        $this->provider('rogue_1', 8000, ['customer' => ['customer_code' => 'CUS_nobody']]);
        $this->event('charge.success', ['id' => 40, 'reference' => 'rogue_1', 'customer' => ['customer_code' => 'CUS_nobody']]);
        $this->assertSame(0, $this->n('memberships'));
        $this->assertSame(0, $this->n('payment_checkouts'));
        $this->assertSame('rejected', $this->row('SELECT outcome FROM payment_events')['outcome']);
    }
}
