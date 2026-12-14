<?php
declare(strict_types=1);

namespace StretchEffect\Payments;

use StretchEffect\Config;
use StretchEffect\Contracts\DomainError;
use StretchEffect\Db;
use StretchEffect\Support\Time;

/** Config (server/config.php) and owner settings (settings table) of online payments, and the member price rule. */
final class PaymentSettings
{
    public const DISCOUNT_KEY = 'member_discount_percent';
    public const MONTHS_KEY = 'member_price_after_paid_months';
    public const DEFAULT_DISCOUNT = 10;
    public const DEFAULT_MONTHS = 1;

    public function __construct(private readonly Db $db, private readonly Config $config)
    {
    }

    // ---------- config ----------

    /**
     * Why the secret key cannot be used, or null when it can. A missing key matters most: an HMAC with an empty key is
     * something anybody can compute, so a webhook must never be accepted without a real key.
     */
    public function keyProblem(): ?string
    {
        $key = $this->secretKey();
        if ($key === '') {
            return 'No Paystack secret key is configured';
        }
        if (preg_match('/^sk_(test|live)_[A-Za-z0-9]+\z/', $key) !== 1) {
            return 'The Paystack secret key is not a valid key';
        }
        if (str_starts_with($key, 'sk_live_') && $this->config->get('app.env', 'dev') === 'dev') {
            return 'A live Paystack key is not allowed when app.env is dev';
        }
        return null;
    }

    public function secretKey(): string
    {
        $k = $this->config->get('paystack.secret_key', '');
        return is_string($k) ? trim($k) : '';
    }

    /** Checkout routes are open: switched on in config AND a usable key. */
    public function enabled(): bool
    {
        return $this->config->get('paystack.enabled', false) === true && $this->keyProblem() === null;
    }

    /** @return 'test'|'live' */
    public function mode(): string
    {
        return str_starts_with($this->secretKey(), 'sk_live_') ? 'live' : 'test';
    }

    public function planCode(): string
    {
        $p = $this->config->get('paystack.membership_plan_code', '');
        return is_string($p) ? trim($p) : '';
    }

    public function membershipEnabled(): bool
    {
        return $this->enabled() && $this->planCode() !== '';
    }

    public function membershipPriceZar(): int
    {
        $p = $this->config->get('paystack.membership_price_zar', 80);
        return is_int($p) && $p >= 1 ? $p : 80;
    }

    /** @return list<string> */
    public function webhookIps(): array
    {
        $ips = $this->config->get('paystack.webhook_ips', []);
        return is_array($ips) ? array_values(array_filter($ips, 'is_string')) : [];
    }

    /** @return array{name:string,email:string,phone:string,address:string} */
    public function business(): array
    {
        $b = [];
        foreach (['name', 'email', 'phone', 'address'] as $k) {
            $v = $this->config->get('business.' . $k, '');
            $b[$k] = is_string($v) ? $v : '';
        }
        return $b;
    }

    // ---------- owner settings ----------

    public function discountPercent(): int
    {
        return $this->intSetting(self::DISCOUNT_KEY, self::DEFAULT_DISCOUNT, 0, 50);
    }

    public function afterPaidMonths(): int
    {
        return $this->intSetting(self::MONTHS_KEY, self::DEFAULT_MONTHS, 1, 12);
    }

    /**
     * @param array<string,mixed> $patch discountPercent, memberPriceAfterPaidMonths
     * @throws DomainError validation
     */
    public function update(array $patch): void
    {
        if ($patch === []) {
            throw new DomainError('validation', 'Nothing to update');
        }
        $ranges = [
            'discountPercent' => [self::DISCOUNT_KEY, 0, 50],
            'memberPriceAfterPaidMonths' => [self::MONTHS_KEY, 1, 12],
        ];
        foreach ($patch as $k => $v) {
            if (!isset($ranges[$k])) {
                throw new DomainError('validation', 'Unknown setting: ' . $k);
            }
            if (!is_int($v) || $v < $ranges[$k][1] || $v > $ranges[$k][2]) {
                throw new DomainError('validation', "$k must be a whole number between {$ranges[$k][1]} and {$ranges[$k][2]}");
            }
        }
        foreach ($patch as $k => $v) {
            $this->put($ranges[$k][0], (string) $v);
        }
    }

    // ---------- member price ----------

    /** round(price x (100 - discount) / 100), in rand. */
    public function memberPrice(int $priceZar): int
    {
        return (int) round($priceZar * (100 - $this->discountPercent()) / 100);
    }

    /**
     * The member price applies while now < paid_until and paid_months >= the owner's join rule.
     * @param array<string,mixed>|null $membership memberships row
     */
    public function memberPriceActive(?array $membership): bool
    {
        if ($membership === null || $membership['paid_until'] === null) {
            return false;
        }
        return $this->db->now() < Time::fromDb((string) $membership['paid_until'])
            && (int) $membership['paid_months'] >= $this->afterPaidMonths();
    }

    // ---------- storage ----------

    private function intSetting(string $key, int $default, int $min, int $max): int
    {
        $v = $this->db->val('SELECT v FROM settings WHERE k = ?', [$key]);
        if ($v === null || preg_match('/^\d{1,3}\z/', (string) $v) !== 1) {
            return $default;
        }
        $n = (int) $v;
        return $n < $min || $n > $max ? $default : $n;
    }

    private function put(string $key, string $value): void
    {
        $now = Time::toDb($this->db->now());
        if ($this->db->run('UPDATE settings SET v = ?, updated_at = ? WHERE k = ?', [$value, $now, $key]) === 0) {
            try {
                $this->db->run('INSERT INTO settings (k, v, updated_at) VALUES (?,?,?)', [$key, $value, $now]);
            } catch (\PDOException) {
                $this->db->run('UPDATE settings SET v = ?, updated_at = ? WHERE k = ?', [$value, $now, $key]);
            }
        }
    }
}
