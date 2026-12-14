<?php
declare(strict_types=1);

namespace StretchEffect\Tests;

use StretchEffect\Google\HttpTransport;

/** A fake Paystack API. No test reaches the network: initialize, verify, subscription calls are answered from these arrays. */
final class FakePaystackTransport implements HttpTransport
{
    /** @var list<array{method:string,url:string,headers:array<string,string>,body:?string}> */
    public array $calls = [];
    /** @var array<string,array<string,mixed>> reference => the data object verify returns (unknown reference: 404) */
    public array $transactions = [];
    /** @var array<string,array<string,mixed>> subscription code => data */
    public array $subscriptions = [];
    /** @var array<string,array<string,mixed>> reference => the initialize body we were sent */
    public array $initialized = [];
    public bool $down = false;
    public bool $failInitialize = false;
    public bool $failDisable = false;
    public bool $failManage = false;
    public string $manageLink = 'https://paystack.test/manage/sub1';

    public function request(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        $this->calls[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
        if ($this->down) {
            throw new \RuntimeException('connection refused');
        }
        $path = (string) substr($url, strlen('https://api.paystack.co'));
        $in = $body === null ? [] : (json_decode($body, true) ?? []);
        if ($method === 'POST' && $path === '/transaction/initialize') {
            if ($this->failInitialize) {
                return $this->fail(400);
            }
            $this->initialized[(string) $in['reference']] = $in;
            return $this->ok(['authorization_url' => 'https://checkout.paystack.test/' . $in['reference'], 'access_code' => 'ac', 'reference' => $in['reference']]);
        }
        if ($method === 'GET' && str_starts_with($path, '/transaction/verify/')) {
            $ref = rawurldecode(substr($path, strlen('/transaction/verify/')));
            return isset($this->transactions[$ref]) ? $this->ok($this->transactions[$ref]) : $this->fail(404);
        }
        if ($method === 'POST' && $path === '/subscription/disable') {
            return $this->failDisable ? $this->fail(400) : ['status' => 200, 'body' => json_encode(['status' => true, 'message' => 'Subscription disabled successfully'])];
        }
        if ($method === 'GET' && preg_match('#^/subscription/([^/]+)/manage/link$#', $path)) {
            return $this->failManage ? $this->fail(500) : $this->ok(['link' => $this->manageLink]);
        }
        if ($method === 'POST' && preg_match('#^/subscription/([^/]+)/manage/email$#', $path)) {
            return $this->failManage ? $this->fail(500) : ['status' => 200, 'body' => json_encode(['status' => true, 'message' => 'Email successfully sent'])];
        }
        if ($method === 'GET' && preg_match('#^/subscription/([^/]+)$#', $path, $m)) {
            $code = rawurldecode($m[1]);
            return isset($this->subscriptions[$code]) ? $this->ok($this->subscriptions[$code]) : $this->fail(404);
        }
        return $this->fail(404);
    }

    /** @param array<string,mixed> $data @return array{status:int,body:string} */
    private function ok(array $data): array
    {
        return ['status' => 200, 'body' => json_encode(['status' => true, 'message' => 'ok', 'data' => $data], JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR)];
    }

    /** @return array{status:int,body:string} */
    private function fail(int $code): array
    {
        return ['status' => $code, 'body' => json_encode(['status' => false, 'message' => 'secret provider detail'])];
    }

    /** @return list<array{method:string,url:string,headers:array<string,string>,body:?string}> */
    public function callsTo(string $needle): array
    {
        return array_values(array_filter($this->calls, static fn (array $c): bool => str_contains($c['url'], $needle)));
    }
}
