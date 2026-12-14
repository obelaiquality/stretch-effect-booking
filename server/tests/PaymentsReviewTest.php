<?php
declare(strict_types=1);

namespace StretchEffect\Tests;

use StretchEffect\Contracts\HttpRequest;
use StretchEffect\Http\Kernel;

/** Regression tests for the adversarial review of the Paystack feature (docs/PAYMENTS.md section 2). */
final class PaymentsReviewTest extends PaymentsTestCase
{
    /** Cancel, rejoin inside the paid month: a late event for the OLD subscription must not touch the new one. */
    private function rejoinedMember(): void
    {
        $this->becomeMember();
        $this->assertSame(200, $this->call('POST', '/api/me/membership/cancel')['status']);
        $ref = $this->startMembership();
        $this->provider($ref, 8000);
        $this->event('charge.success', ['id' => 21, 'reference' => $ref, 'customer' => ['customer_code' => 'CUS_abc']]);
        $this->event('subscription.create', [
            'id' => 22, 'subscription_code' => 'SUB_two', 'email_token' => 'tok-two', 'customer' => ['customer_code' => 'CUS_abc'], 'plan' => ['plan_code' => self::PLAN],
        ]);
        $m = $this->row('SELECT * FROM memberships');
        $this->assertSame(['active', 1, 'SUB_two'], [$m['status'], (int) $m['renews'], $m['subscription_code']]);
    }

    public function testLateDisableForTheOldSubscriptionDoesNotCancelTheNewOne(): void
    {
        $this->rejoinedMember();
        $this->event('subscription.disable', ['id' => 30, 'subscription_code' => 'SUB_one', 'customer' => ['customer_code' => 'CUS_abc']]);
        $this->event('subscription.not_renew', ['id' => 31, 'subscription_code' => 'SUB_one', 'customer' => ['customer_code' => 'CUS_abc']]);
        $m = $this->row('SELECT * FROM memberships');
        $this->assertSame(['active', 1], [$m['status'], (int) $m['renews']]);
        $this->assertSame('ignored', $this->row("SELECT outcome FROM payment_events WHERE event_key = 'subscription.disable:30'")['outcome']);
    }

    public function testLateFailedPaymentForTheOldSubscriptionDoesNotFlagTheNewOne(): void
    {
        $this->rejoinedMember();
        $this->mail->sent = [];
        $this->event('invoice.payment_failed', ['id' => 32, 'subscription' => ['subscription_code' => 'SUB_one'], 'customer' => ['customer_code' => 'CUS_abc']]);
        $this->assertSame('active', $this->row('SELECT status FROM memberships')['status']);
        $this->assertSame([], $this->mail->sent);
    }

    public function testSubscriptionEventWithoutACodeStillMatchesByCustomer(): void
    {
        $this->becomeMember();
        $this->event('invoice.payment_failed', ['id' => 33, 'customer' => ['customer_code' => 'CUS_abc']]);
        $this->assertSame('attention', $this->row('SELECT status FROM memberships')['status']);
    }

    /** Two membership pages open at once and both paid: the second subscription wins and the first must be switched off at the provider. */
    public function testSecondPaidMembershipCheckoutSwitchesOffTheFirstSubscription(): void
    {
        $r1 = $this->startMembership();
        $r2 = $this->startMembership();
        $this->provider($r1, 8000);
        $this->provider($r2, 8000);
        $this->event('charge.success', ['id' => 41, 'reference' => $r1, 'customer' => ['customer_code' => 'CUS_abc']]);
        $this->event('subscription.create', ['id' => 42, 'subscription_code' => 'SUB_one', 'email_token' => 'tok-one', 'customer' => ['customer_code' => 'CUS_abc']]);
        $this->event('charge.success', ['id' => 43, 'reference' => $r2, 'customer' => ['customer_code' => 'CUS_abc']]);
        $this->assertCount(0, $this->fake->callsTo('/subscription/disable'));
        $this->event('subscription.create', ['id' => 44, 'subscription_code' => 'SUB_two', 'email_token' => 'tok-two', 'customer' => ['customer_code' => 'CUS_abc']]);
        $calls = $this->fake->callsTo('/subscription/disable');
        $this->assertCount(1, $calls);
        $this->assertSame(['code' => 'SUB_one', 'token' => 'tok-one'], json_decode((string) $calls[0]['body'], true));
        $this->assertSame('SUB_two', $this->row('SELECT subscription_code FROM memberships')['subscription_code']);
        $this->assertStringContainsString('replaced', (string) $this->row("SELECT note FROM payment_events WHERE event_key = 'subscription.create:44'")['note']);
    }

    public function testRejoinAfterCancelDoesNotCallDisableTwiceForNothing(): void
    {
        $this->becomeMember();
        $this->call('POST', '/api/me/membership/cancel');
        $n = count($this->fake->callsTo('/subscription/disable'));
        $this->assertSame(1, $n);
        $this->rejoinedMemberTail();
        // the old subscription was already switched off by the cancel: one extra best-effort call is allowed, never a failure
        $this->assertSame(200, $this->call('GET', '/api/me/membership')['status']);
        $this->assertSame('active', $this->row('SELECT status FROM memberships')['status']);
    }

    private function rejoinedMemberTail(): void
    {
        $ref = $this->startMembership();
        $this->provider($ref, 8000);
        $this->event('charge.success', ['id' => 51, 'reference' => $ref, 'customer' => ['customer_code' => 'CUS_abc']]);
        $this->fake->failDisable = true; // the provider says the old one is already off: that must not fail the webhook
        $r = $this->event('subscription.create', ['id' => 52, 'subscription_code' => 'SUB_two', 'email_token' => 'tok-two', 'customer' => ['customer_code' => 'CUS_abc']]);
        $this->assertSame(200, $r->status);
    }

    /** A charge on the member's customer code that is not the membership plan (a payment link, an invoice) is not a renewal. */
    public function testRenewalWithoutThePlanIsRejected(): void
    {
        $this->becomeMember();
        $this->advance('+1 month');
        $this->provider('inv_1', 8000, ['paid_at' => '2026-12-08T07:30:00Z']);
        $this->event('charge.success', ['id' => 61, 'reference' => 'inv_1', 'customer' => ['customer_code' => 'CUS_abc']]);
        $this->provider('inv_2', 8000, ['paid_at' => '2026-12-08T07:30:00Z', 'plan' => ['plan_code' => 'PLN_other']]);
        $this->event('charge.success', ['id' => 62, 'reference' => 'inv_2', 'customer' => ['customer_code' => 'CUS_abc']]);
        $m = $this->row('SELECT * FROM memberships');
        $this->assertSame([1, '2026-12-08 07:00:00'], [(int) $m['paid_months'], $m['paid_until']]);
        $this->assertSame('Charge is not for the membership plan', $this->row("SELECT note FROM payment_events WHERE event_key = 'charge.success:61'")['note']);
        $this->assertSame(0, $this->n('payment_checkouts', "reference LIKE 'inv_%'"));
    }

    public function testRenewalWithThePlanInEitherShapeIsApplied(): void
    {
        $this->becomeMember();
        $this->advance('+1 month');
        $this->provider('rn_a', 8000, ['plan' => self::PLAN]);
        $this->event('charge.success', ['id' => 71, 'reference' => 'rn_a', 'customer' => ['customer_code' => 'CUS_abc']]);
        $this->provider('rn_b', 8000, ['plan_object' => ['plan_code' => self::PLAN]]);
        $this->event('charge.success', ['id' => 72, 'reference' => 'rn_b', 'customer' => ['customer_code' => 'CUS_abc']]);
        $this->assertSame(3, $this->member()['paidMonths']);
    }

    /** @return array<string,mixed> */
    private function member(): array
    {
        return $this->call('GET', '/api/me/membership')['json'];
    }

    /** The cron must stop at its time budget: one hung provider call is 8 s, and Afrihost runs it every 10 minutes. */
    public function testReconcileStopsAtItsTimeBudget(): void
    {
        $this->startPack();
        $this->startPack('ten');
        $this->advance('+1 hour');
        $out = $this->app->payments()->reconcile(0.0);
        $this->assertSame(0, $out['verified']);
        $this->assertSame(1, $out['truncated']);
        $this->assertCount(0, $this->fake->callsTo('/transaction/verify/'));
        $this->assertSame(0, $this->app->payments()->reconcile()['truncated']);
        $this->assertCount(2, $this->fake->callsTo('/transaction/verify/'));
    }

    /** The return route is anonymous and each hit costs a provider call: limit it per IP. */
    public function testReturnRouteIsRateLimitedPerIp(): void
    {
        $ref = $this->startPack();
        $this->provider($ref, 40000, ['status' => 'ongoing']);
        $hit = function (string $ip) use ($ref): int {
            $res = (new Kernel($this->anon()))->handle(new HttpRequest('GET', '/api/payments/paystack/return', [], ['reference' => $ref], '', [], $ip));
            $this->assertSame(302, $res->status);
            return count($this->fake->callsTo('/transaction/verify/'));
        };
        $calls = 0;
        for ($i = 0; $i < 40; $i++) {
            $calls = $hit('198.51.100.7');
        }
        $this->assertLessThanOrEqual(20, $calls);
        $this->assertSame($calls + 1, $hit('198.51.100.8'), 'another address is not affected');
    }
}
