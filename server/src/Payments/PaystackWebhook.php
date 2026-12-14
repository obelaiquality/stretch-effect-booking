<?php
declare(strict_types=1);

namespace StretchEffect\Payments;

use StretchEffect\Contracts\DomainError;
use StretchEffect\Contracts\HttpRequest;
use StretchEffect\Contracts\HttpResponse;
use StretchEffect\Support\Log;

/**
 * POST /api/webhooks/paystack. No session and no CSRF: the HMAC of the raw body is the only credential.
 *
 * Order: size, optional IP list, signature (401 and nothing else on failure), JSON shape, duplicate check, provider verify
 * (outside any DB transaction), then one transaction that stores the event and applies it. When the provider cannot be
 * reached nothing is stored and the answer is 503, so Paystack's retry gets a fresh chance.
 */
final class PaystackWebhook
{
    public const MAX_BODY = 65536;

    private const EVENTS = ['charge.success', 'subscription.create', 'invoice.payment_failed', 'subscription.not_renew', 'subscription.disable'];

    public function __construct(private readonly PaymentSettings $settings, private readonly PaymentApplier $applier, private readonly PaymentService $payments)
    {
    }

    public function handle(HttpRequest $req): HttpResponse
    {
        $raw = $req->rawBody;
        if (strlen($raw) > self::MAX_BODY) {
            return HttpResponse::json(['error' => ['code' => 'validation', 'message' => 'Body too large']], 413);
        }
        $this->authenticate($req, $raw);

        $body = json_decode($raw, true);
        $event = is_array($body) ? ($body['event'] ?? null) : null;
        $data = is_array($body) ? ($body['data'] ?? null) : null;
        if (!is_string($event) || preg_match('/^[a-z][a-z0-9_.]{0,59}\z/', $event) !== 1 || !is_array($data)) {
            throw new DomainError('validation', 'Unexpected event');
        }
        $key = $event . ':' . self::eventId($data, $raw);

        if (!in_array($event, self::EVENTS, true)) {
            $this->applier->recordOnly($key, $event, null, 'ignored', 'Event type not used by this app');
            return $this->ok();
        }
        if ($this->applier->eventSeen($key)) {
            return $this->ok(); // a repeat is a no-op
        }
        try {
            $event === 'charge.success' ? $this->charge($event, $key, $data) : $this->subscription($event, $key, $data);
        } catch (PaystackException $e) {
            Log::error('Paystack webhook ' . $event . ' could not be verified: ' . $e->getMessage());
            return HttpResponse::json(['error' => ['code' => 'server', 'message' => 'Temporarily unavailable']], 503);
        }
        return $this->ok();
    }

    private function ok(): HttpResponse
    {
        return HttpResponse::json(['ok' => true]);
    }

    /** @throws DomainError unauthorized */
    private function authenticate(HttpRequest $req, string $raw): void
    {
        $fail = new DomainError('unauthorized', 'Invalid signature');
        if ($this->settings->keyProblem() !== null) {
            throw $fail; // no usable key: nothing can be verified (an empty key would make the HMAC guessable)
        }
        $ips = $this->settings->webhookIps();
        if ($ips !== [] && !in_array($req->ip, $ips, true)) {
            throw $fail;
        }
        // TODO: Paystack's newer `Paystack-Signature` header. Its algorithm is not confirmed (docs/PAYMENTS.md section 8, point 3),
        // so it is NOT accepted here. Only X-Paystack-Signature (hex HMAC-SHA512 of the raw body) is.
        $given = $req->header('x-paystack-signature');
        if ($given === null || preg_match('/^[0-9a-fA-F]{128}\z/', $given) !== 1) {
            throw $fail;
        }
        $expected = hash_hmac('sha512', $raw, $this->settings->secretKey());
        if (!hash_equals($expected, strtolower($given))) {
            throw $fail;
        }
    }

    /** @param array<string,mixed> $data */
    private static function eventId(array $data, string $raw): string
    {
        $id = $data['id'] ?? null;
        if ((is_int($id) || is_string($id)) && preg_match('/^[A-Za-z0-9_.\-]{1,64}\z/', (string) $id) === 1) {
            return (string) $id;
        }
        return hash('sha256', $raw); // some events have no id: never share one key between different events
    }

    /** @param array<string,mixed> $data */
    private function charge(string $event, string $key, array $data): void
    {
        $ref = $data['reference'] ?? null;
        if (!is_string($ref) || preg_match('/^[A-Za-z0-9._=\-]{1,100}\z/', $ref) !== 1) {
            $this->applier->recordOnly($key, $event, null, 'rejected', 'Missing or malformed reference');
            return;
        }
        $customer = $data['customer']['customer_code'] ?? null;
        if (!$this->applier->isKnownCharge($ref, is_string($customer) ? $customer : null)) {
            $this->applier->recordOnly($key, $event, $ref, 'rejected', 'Unknown reference');
            return;
        }
        $verified = $this->payments->client()->verify($ref); // outside any transaction
        if (($verified['reference'] ?? null) !== $ref) {
            $this->applier->recordOnly($key, $event, $ref, 'rejected', 'Provider answered for a different reference');
            return;
        }
        $this->applier->applyCharge($event, $key, $verified, true);
    }

    /** @param array<string,mixed> $data */
    private function subscription(string $event, string $key, array $data): void
    {
        $r = $this->applier->applySubscriptionEvent($event, $key, $data);
        if ($r['notifyUserId'] !== null) {
            $this->payments->sendCardUpdateMail($r['notifyUserId']); // after commit; never fails the webhook
        }
        if (isset($r['disable'])) {
            $this->payments->disableReplaced($r['disable']['code'], $r['disable']['token']); // after commit; never fails the webhook
        }
    }
}
