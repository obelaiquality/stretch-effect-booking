<?php
declare(strict_types=1);

namespace StretchEffect\Tests;

use PHPUnit\Framework\TestCase;
use StretchEffect\App;
use StretchEffect\Contracts\HttpRequest;
use StretchEffect\Contracts\HttpResponse;
use StretchEffect\Http\Kernel;
use StretchEffect\Mail\Mailer;
use StretchEffect\Support\Time;

/** Records mail instead of writing it. */
final class RecordingMailer implements Mailer
{
    /** @var list<array{to:string,subject:string,text:string,html:string}> */
    public array $sent = [];

    public function send(string $to, string $subject, string $text, string $html): void
    {
        $this->sent[] = ['to' => $to, 'subject' => $subject, 'text' => $text, 'html' => $html];
    }
}

/** Shared setup for the payment tests: an app with a fake Paystack, a signed-in client and signed webhook helpers. */
abstract class PaymentsTestCase extends TestCase
{
    public const KEY = 'sk_test_unitTestKeyOnly0001';
    public const PLAN = 'PLN_test_plan';

    protected App $app;
    protected FakePaystackTransport $fake;
    protected RecordingMailer $mail;
    /** @var array<string,mixed> */
    protected array $client;

    protected function setUp(): void
    {
        ini_set('error_log', '/dev/null');
        $this->boot($this->config());
    }

    /** @return array<string,mixed> */
    protected function config(): array
    {
        return [
            'paystack' => ['enabled' => true, 'secret_key' => self::KEY, 'membership_plan_code' => self::PLAN, 'membership_price_zar' => 80, 'webhook_ips' => []],
            'business' => ['name' => 'The Stretch Effect', 'email' => 'hello@example.com', 'phone' => '021 000 0000', 'address' => '1 Test Street, Cape Town'],
        ];
    }

    /** @param array<string,mixed> $config */
    protected function boot(array $config): void
    {
        $this->fake = new FakePaystackTransport();
        $this->mail = new RecordingMailer();
        $this->app = CoreTestKit::app($config, ['paystack_transport' => $this->fake, 'mailer' => $this->mail]);
        $this->client = CoreTestKit::client($this->app);
        CoreTestKit::loginClient($this->app, $this->client);
    }

    // ---------- requests ----------

    /** @param array<string,mixed>|null $body @param array<string,string> $query @return array{status:int,json:mixed,body:string,headers:array<string,string>} */
    protected function call(string $method, string $path, ?array $body = null, array $query = []): array
    {
        return CoreTestKit::call($this->app, $method, $path, $body, $query);
    }

    protected function owner(): void
    {
        $owner = CoreTestKit::owner($this->app);
        $this->app = $this->app->withSession(new \StretchEffect\Session\ArraySession());
        CoreTestKit::loginOwner($this->app, $owner);
    }

    /** A second browser (anonymous). */
    protected function anon(): App
    {
        return $this->app->withSession(new \StretchEffect\Session\ArraySession());
    }

    public static function sign(string $raw, string $key = self::KEY): string
    {
        return hash_hmac('sha512', $raw, $key);
    }

    /**
     * POST a webhook straight at the kernel: raw body, no session, no CSRF token.
     * @param array<string,mixed> $payload @param array<string,string> $headers
     */
    protected function hook(array $payload, ?string $sig = 'auto', array $headers = [], ?string $raw = null, string $ip = '203.0.113.5'): HttpResponse
    {
        $raw ??= json_encode($payload, JSON_THROW_ON_ERROR);
        if ($sig === 'auto') {
            $sig = self::sign($raw);
        }
        if ($sig !== null) {
            $headers['X-Paystack-Signature'] = $sig;
        }
        return (new Kernel($this->anon()))->handle(new HttpRequest('POST', '/api/webhooks/paystack', array_change_key_case($headers, CASE_LOWER), [], $raw, [], $ip));
    }

    /** @param array<string,mixed> $data */
    protected function event(string $event, array $data): HttpResponse
    {
        return $this->hook(['event' => $event, 'data' => $data]);
    }

    // ---------- provider facts ----------

    /** @param array<string,mixed> $over @return array<string,mixed> */
    protected function tx(string $ref, int $cents, array $over = []): array
    {
        return array_replace_recursive([
            'id' => random_int(1000, 999999), 'status' => 'success', 'reference' => $ref, 'amount' => $cents, 'currency' => 'ZAR',
            'paid_at' => '2026-11-08T07:00:00.000Z',
            'customer' => ['customer_code' => 'CUS_abc', 'email' => $this->client['email']],
            'authorization' => ['last4' => '4081'],
        ], $over);
    }

    /** The provider has this transaction. Returns the data too. @param array<string,mixed> $over @return array<string,mixed> */
    protected function provider(string $ref, int $cents, array $over = []): array
    {
        return $this->fake->transactions[$ref] = $this->tx($ref, $cents, $over);
    }

    // ---------- flows ----------

    protected function startPack(string $pkg = 'five'): string
    {
        $r = $this->call('POST', '/api/me/packs/checkout', ['packageId' => $pkg]);
        $this->assertSame(201, $r['status'], $r['body']);
        return $r['json']['reference'];
    }

    protected function startMembership(bool $offers = false): string
    {
        $r = $this->call('POST', '/api/me/membership/checkout', ['acceptTerms' => true, 'offersOptIn' => $offers]);
        $this->assertSame(201, $r['status'], $r['body']);
        return $r['json']['reference'];
    }

    /** First membership charge applied through the webhook. Returns the reference. */
    protected function becomeMember(int $months = 1): string
    {
        $ref = $this->startMembership();
        $this->provider($ref, 8000);
        $this->assertSame(200, $this->event('charge.success', ['id' => 1, 'reference' => $ref, 'customer' => ['customer_code' => 'CUS_abc']])->status);
        $this->event('subscription.create', [
            'id' => 2, 'subscription_code' => 'SUB_one', 'email_token' => 'tok-secret', 'customer' => ['customer_code' => 'CUS_abc', 'email' => $this->client['email']],
            'plan' => ['plan_code' => self::PLAN],
        ]);
        for ($i = 2; $i <= $months; $i++) {
            $this->renew('renew_' . $i, 100 + $i);
        }
        return $ref;
    }

    protected function renew(string $ref, int $eventId, ?string $paidAt = null): HttpResponse
    {
        $this->provider($ref, 8000, ['paid_at' => $paidAt ?? Time::iso($this->app->db()->now()), 'plan' => ['plan_code' => self::PLAN]]);
        return $this->event('charge.success', ['id' => $eventId, 'reference' => $ref, 'customer' => ['customer_code' => 'CUS_abc']]);
    }

    protected function advance(string $modifier): void
    {
        $this->app->db()->freeze($this->app->db()->now()->modify($modifier));
    }

    /** @return array<string,mixed>|null */
    protected function row(string $sql, array $params = []): ?array
    {
        return $this->app->db()->one($sql, $params);
    }

    protected function balance(): int
    {
        return $this->app->credits()->balance($this->client['id']);
    }

    protected function n(string $table, string $where = '1=1'): int
    {
        return (int) $this->app->db()->val("SELECT COUNT(*) FROM $table WHERE $where");
    }
}
