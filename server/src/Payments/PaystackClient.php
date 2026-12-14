<?php
declare(strict_types=1);

namespace StretchEffect\Payments;

use StretchEffect\Google\HttpTransport;

/**
 * The few Paystack calls this app needs, over a fakeable transport (the same interface as the Google calls).
 * Base URL https://api.paystack.co, `Authorization: Bearer <secret key>`. The key is never logged or put in an exception.
 */
final class PaystackClient
{
    public const BASE = 'https://api.paystack.co';

    public function __construct(private readonly HttpTransport $transport, private readonly string $secretKey)
    {
    }

    /**
     * POST /transaction/initialize
     * @param array<string,mixed> $payload email, amount (cents), currency, reference, callback_url, channels, metadata, plan
     * @return array<string,mixed> data: authorization_url, access_code, reference
     */
    public function initialize(array $payload): array
    {
        return $this->data('POST', '/transaction/initialize', $payload);
    }

    /** GET /transaction/verify/{reference} @return array<string,mixed> data */
    public function verify(string $reference): array
    {
        return $this->data('GET', '/transaction/verify/' . rawurlencode($reference));
    }

    /** POST /subscription/disable: stops renewals. */
    public function disableSubscription(string $code, string $emailToken): void
    {
        $this->data('POST', '/subscription/disable', ['code' => $code, 'token' => $emailToken]);
    }

    /** GET /subscription/{code}/manage/link: the page where the member replaces the card. */
    public function manageLink(string $code): string
    {
        $d = $this->data('GET', '/subscription/' . rawurlencode($code) . '/manage/link');
        $link = $d['link'] ?? null;
        if (!is_string($link) || !str_starts_with($link, 'https://')) {
            throw new PaystackException('Paystack gave no card-update link');
        }
        return $link;
    }

    /** GET /subscription/{code} @return array<string,mixed> data */
    public function fetchSubscription(string $code): array
    {
        return $this->data('GET', '/subscription/' . rawurlencode($code));
    }

    /** POST /subscription/{code}/manage/email: Paystack emails the customer the card-update link. */
    public function sendManageEmail(string $code): void
    {
        $this->data('POST', '/subscription/' . rawurlencode($code) . '/manage/email', []);
    }

    /**
     * @param array<string,mixed>|null $body
     * @return array<string,mixed>
     */
    private function data(string $method, string $path, ?array $body = null): array
    {
        $headers = ['Authorization' => 'Bearer ' . $this->secretKey, 'Accept' => 'application/json'];
        $json = null;
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            $json = $body === [] ? '{}' : json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        try {
            $res = $this->transport->request($method, self::BASE . $path, $headers, $json);
        } catch (\RuntimeException) {
            throw new PaystackException('Paystack could not be reached');
        }
        $decoded = json_decode($res['body'], true);
        if ($res['status'] < 200 || $res['status'] >= 300 || !is_array($decoded) || ($decoded['status'] ?? false) !== true) {
            throw new PaystackException('Paystack answered with HTTP ' . $res['status'], $res['status']);
        }
        $data = $decoded['data'] ?? [];
        return is_array($data) ? $data : [];
    }
}
