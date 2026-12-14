<?php
declare(strict_types=1);

namespace StretchEffect\Tests;

use StretchEffect\Payments\PaymentApplier;

/** Membership: checkout, first charge, renewals, failures, cancel, lapse, member price and offers consent. */
final class PaymentsMembershipTest extends PaymentsTestCase
{
    private function member(): array
    {
        return $this->call('GET', '/api/me/membership')['json'];
    }

    public function testNoMembershipShape(): void
    {
        $r = $this->call('GET', '/api/me/membership');
        $this->assertSame(200, $r['status']);
        $this->assertSame(['status' => 'none', 'priceZar' => 80, 'renews' => false, 'paidMonths' => 0, 'memberPriceActive' => false, 'offersOptIn' => false], $r['json']);
        $this->assertSame(401, CoreTestKit::call($this->anon(), 'GET', '/api/me/membership')['status']);
    }

    public function testMembershipCheckoutAsksForThePlanNotAnAmount(): void
    {
        $r = $this->call('POST', '/api/me/membership/checkout', ['acceptTerms' => true, 'offersOptIn' => false, 'amount' => 1]);
        $this->assertSame(201, $r['status']);
        $ref = $r['json']['reference'];
        $init = $this->fake->initialized[$ref];
        $this->assertSame(self::PLAN, $init['plan']);
        $this->assertArrayNotHasKey('amount', $init);
        $this->assertSame(['card'], $init['channels']);
        $this->assertSame(['kind' => 'membership', 'user_id' => $this->client['id']], $init['metadata']);
        $this->assertSame('http://localhost:8090/api/payments/paystack/return', $init['callback_url']);
        $co = $this->row('SELECT * FROM payment_checkouts');
        $this->assertSame(['membership', 8000, 'pending'], [$co['kind'], (int) $co['amount_cents'], $co['status']]);
        $this->assertNull($co['pack_request_id']);
        $m = $this->row('SELECT * FROM memberships');
        $this->assertSame(['pending', 0, 0], [$m['status'], (int) $m['renews'], (int) $m['paid_months']]);
        $this->assertSame('pending', $this->member()['status']);
        $this->assertFalse($this->member()['memberPriceActive']);
    }

    public function testMembershipPriceFollowsConfigNotTheBrowser(): void
    {
        $this->boot(array_replace_recursive($this->config(), ['paystack' => ['membership_price_zar' => 95]]));
        $this->startMembership();
        $this->assertSame(9500, (int) $this->row('SELECT amount_cents FROM payment_checkouts')['amount_cents']);
        $this->assertSame(95, $this->member()['priceZar']);
        $this->assertSame(95, $this->call('GET', '/api/payments/config')['json']['membership']['priceZar']);
    }

    public function testTermsMustBeAcceptedAndBeABoolean(): void
    {
        foreach ([['acceptTerms' => false], [], ['acceptTerms' => 'true'], ['acceptTerms' => 1], ['acceptTerms' => null]] as $body) {
            $r = $this->call('POST', '/api/me/membership/checkout', $body);
            $this->assertSame(422, $r['status'], json_encode($body));
        }
        $this->assertSame('Please accept the membership terms to continue.', $this->call('POST', '/api/me/membership/checkout', ['acceptTerms' => false])['json']['error']['message']);
        $this->assertSame(422, $this->call('POST', '/api/me/membership/checkout', ['acceptTerms' => true, 'offersOptIn' => 'yes'])['status']);
        $this->assertSame(0, $this->n('payment_checkouts'));
        $this->assertSame([], $this->fake->calls);
        $this->assertSame(0, $this->n('memberships'));
    }

    public function testMembershipNeedsAPlanCode(): void
    {
        $this->boot(array_replace_recursive($this->config(), ['paystack' => ['membership_plan_code' => '']]));
        $r = $this->call('POST', '/api/me/membership/checkout', ['acceptTerms' => true]);
        $this->assertSame(409, $r['status']);
        $this->assertSame('Membership is not switched on', $r['json']['error']['message']);
        $this->assertFalse($this->call('GET', '/api/payments/config')['json']['membership']['enabled']);
        $this->assertTrue($this->call('GET', '/api/payments/config')['json']['onlinePayments']);
    }

    public function testFirstChargeStartsTheMembership(): void
    {
        $ref = $this->startMembership();
        $this->provider($ref, 8000);
        $this->assertSame(200, $this->event('charge.success', ['id' => 1, 'reference' => $ref])->status);
        $m = $this->row('SELECT * FROM memberships');
        $this->assertSame(['active', 1, 1, '2026-11-08 07:00:00', '2026-12-08 07:00:00', 'CUS_abc', '4081', null], [$m['status'], (int) $m['renews'], (int) $m['paid_months'], $m['started_at'], $m['paid_until'], $m['customer_code'], $m['card_last4'], $m['last_failure_at']]);
        $this->assertSame([
            'status' => 'active', 'priceZar' => 80, 'paidUntil' => '2026-12-08T07:00:00Z', 'startedAt' => '2026-11-08T07:00:00Z', 'renews' => true,
            'paidMonths' => 1, 'memberPriceActive' => true, 'cardLast4' => '4081', 'offersOptIn' => false,
        ], $this->member());
        $this->assertSame('Membership started', $this->row('SELECT note FROM payment_events')['note']);
        $this->assertSame(0, $this->balance(), 'a membership charge loads no sessions');
        // a repeat of the same charge (another event id, same reference) is a duplicate, not a renewal
        $this->event('charge.success', ['id' => 2, 'reference' => $ref]);
        $this->assertSame(1, $this->member()['paidMonths']);
        $this->assertSame('duplicate', $this->row("SELECT outcome FROM payment_events WHERE event_key = 'charge.success:2'")['outcome']);
    }

    public function testFirstChargeWithWrongAmountOrCurrencyIsRejected(): void
    {
        $ref = $this->startMembership();
        $this->provider($ref, 7999);
        $this->event('charge.success', ['id' => 1, 'reference' => $ref]);
        $this->assertSame('pending', $this->member()['status']);
        $this->assertSame('rejected', $this->row('SELECT outcome FROM payment_events')['outcome']);
        $ref = $this->startMembership();
        $this->provider($ref, 8000, ['currency' => 'NGN']);
        $this->event('charge.success', ['id' => 2, 'reference' => $ref]);
        $this->assertSame('pending', $this->member()['status']);
        $this->assertNull($this->row('SELECT paid_until FROM memberships')['paid_until']);
    }

    public function testReturnRouteAppliesTheFirstChargeToo(): void
    {
        $ref = $this->startMembership();
        $this->provider($ref, 8000);
        $this->call('GET', '/api/payments/paystack/return', null, ['reference' => $ref]);
        $this->assertSame('active', $this->member()['status']);
        $this->event('charge.success', ['id' => 3, 'reference' => $ref]);
        $this->assertSame(1, $this->member()['paidMonths']);
    }

    public function testSubscriptionCreateStoresTheCodeAndEncryptsTheToken(): void
    {
        $this->becomeMember();
        $m = $this->row('SELECT * FROM memberships');
        $this->assertSame('SUB_one', $m['subscription_code']);
        $this->assertNotNull($m['email_token_enc']);
        $this->assertStringNotContainsString('tok-secret', (string) $m['email_token_enc']);
        $this->assertSame('tok-secret', $this->app->crypto()->decrypt($m['email_token_enc']));
        $this->assertSame('Subscription stored', $this->row("SELECT note FROM payment_events WHERE type = 'subscription.create'")['note']);
        $this->assertStringNotContainsString('tok-secret', json_encode($this->call('GET', '/api/me/membership')['json']));
    }

    public function testSubscriptionCreateBeforeTheFirstChargeMatchesByEmail(): void
    {
        $ref = $this->startMembership();
        $this->app->db()->run('DELETE FROM memberships'); // the order of events is not guaranteed: no row exists yet
        $r = $this->event('subscription.create', [
            'id' => 2, 'subscription_code' => 'SUB_early', 'email_token' => 'tok-early', 'customer' => ['customer_code' => 'CUS_abc', 'email' => strtoupper($this->client['email'])],
            'plan' => ['plan_code' => self::PLAN],
        ]);
        $this->assertSame(200, $r->status);
        $m = $this->row('SELECT * FROM memberships');
        $this->assertSame(['pending', 'SUB_early', 'CUS_abc'], [$m['status'], $m['subscription_code'], $m['customer_code']]);
        $this->provider($ref, 8000);
        $this->event('charge.success', ['id' => 1, 'reference' => $ref]);
        $m = $this->row('SELECT * FROM memberships');
        $this->assertSame(['active', 'SUB_early', 1], [$m['status'], $m['subscription_code'], (int) $m['paid_months']]);
        $this->assertSame(1, $this->n('memberships'));
    }

    public function testSubscriptionCreateForAnUnknownEmailOrAWrongPlanChangesNothing(): void
    {
        $this->startMembership();
        $stranger = CoreTestKit::client($this->app, 'stranger@example.com');
        $this->assertNotEmpty($stranger['id']);
        $r = $this->event('subscription.create', ['id' => 1, 'subscription_code' => 'SUB_x', 'email_token' => 't', 'customer' => ['customer_code' => 'CUS_z', 'email' => 'stranger@example.com'], 'plan' => ['plan_code' => self::PLAN]]);
        $this->assertSame(200, $r->status);
        $this->assertNull($this->row('SELECT subscription_code FROM memberships')['subscription_code']);
        $this->assertSame('No matching member', $this->row('SELECT note FROM payment_events')['note']);
        $this->event('subscription.create', ['id' => 2, 'subscription_code' => 'SUB_y', 'email_token' => 't', 'customer' => ['customer_code' => 'CUS_a', 'email' => $this->client['email']], 'plan' => ['plan_code' => 'PLN_other']]);
        $this->assertNull($this->row('SELECT subscription_code FROM memberships')['subscription_code']);
        $this->assertSame('Different plan', $this->row("SELECT note FROM payment_events WHERE event_key = 'subscription.create:2'")['note']);
        foreach ([null, '', 'bad code!', str_repeat('A', 61), 5] as $i => $code) {
            $this->event('subscription.create', ['id' => 10 + $i, 'subscription_code' => $code, 'customer' => ['customer_code' => 'CUS_a', 'email' => $this->client['email']]]);
        }
        $this->assertNull($this->row('SELECT subscription_code FROM memberships')['subscription_code']);
    }

    public function testSubscriptionCodeCannotMoveToAnotherMember(): void
    {
        $this->becomeMember();
        $other = CoreTestKit::client($this->app, 'other@example.com');
        $this->app->db()->run("INSERT INTO memberships (user_id, status, renews, paid_months, customer_code, updated_at) VALUES (?, 'pending', 0, 0, 'CUS_other', '2026-11-08 08:00:00')", [$other['id']]);
        $this->event('subscription.create', ['id' => 50, 'subscription_code' => 'SUB_one', 'email_token' => 'x', 'customer' => ['customer_code' => 'CUS_other']]);
        $this->assertSame(1, $this->n('memberships', "subscription_code = 'SUB_one'"));
        $this->assertSame('Subscription code belongs to another member', $this->row("SELECT note FROM payment_events WHERE event_key = 'subscription.create:50'")['note']);
    }

    public function testRenewalExtendsFromTheLaterOfPaidUntilAndPaidAt(): void
    {
        $this->becomeMember(); // paid_until 2026-12-08 07:00
        // paid late: paid_at after paid_until
        $this->advance('+1 month');
        $this->assertSame(200, $this->renew('rn_1', 11, '2026-12-08T07:30:00Z')->status);
        $m = $this->row('SELECT * FROM memberships');
        $this->assertSame(['2027-01-08 07:30:00', 2, 'active'], [$m['paid_until'], (int) $m['paid_months'], $m['status']]);
        $this->assertSame('Membership renewed', $this->row("SELECT note FROM payment_events WHERE event_key = 'charge.success:11'")['note']);
        $this->assertSame('success', $this->row("SELECT status FROM payment_checkouts WHERE reference = 'rn_1'")['status']);
        $this->assertSame('membership', $this->row("SELECT kind FROM payment_checkouts WHERE reference = 'rn_1'")['kind']);
        // paid early: paid_at before paid_until, so the month is added to paid_until, not to paid_at
        $this->advance('+20 days');
        $this->renew('rn_2', 12, '2026-12-28T08:00:00Z');
        $m = $this->row('SELECT * FROM memberships');
        $this->assertSame(['2027-02-08 07:30:00', 3], [$m['paid_until'], (int) $m['paid_months']]);
    }

    public function testRenewalReferenceIsOnlyAppliedOnce(): void
    {
        $this->becomeMember();
        $this->advance('+1 month');
        $this->renew('rn_1', 11);
        $this->event('charge.success', ['id' => 99, 'reference' => 'rn_1', 'customer' => ['customer_code' => 'CUS_abc']]); // another event id, same charge
        $this->assertSame(2, $this->member()['paidMonths']);
        $this->assertSame('duplicate', $this->row("SELECT outcome FROM payment_events WHERE event_key = 'charge.success:99'")['outcome']);
        $this->renew('rn_1', 11); // the same event again
        $this->assertSame(2, $this->member()['paidMonths']);
    }

    public function testRenewalChecksAmountCurrencyAndCustomer(): void
    {
        $this->becomeMember();
        $this->advance('+1 month');
        $this->provider('rn_bad1', 7000);
        $this->provider('rn_bad2', 8000, ['currency' => 'USD']);
        $this->provider('rn_bad3', 8000, ['customer' => ['customer_code' => 'CUS_someoneelse']]);
        $this->provider('rn_bad4', 8000, ['status' => 'failed']);
        foreach (['rn_bad1' => 'CUS_abc', 'rn_bad2' => 'CUS_abc', 'rn_bad3' => 'CUS_abc', 'rn_bad4' => 'CUS_abc'] as $ref => $cust) {
            $this->event('charge.success', ['id' => random_int(1000, 9999), 'reference' => $ref, 'customer' => ['customer_code' => $cust]]);
        }
        $this->assertSame(1, $this->member()['paidMonths']);
        $this->assertSame(0, $this->n('payment_checkouts', "reference LIKE 'rn_bad%' AND status = 'success'"));
        $notes = array_column($this->app->db()->all("SELECT note FROM payment_events WHERE outcome = 'rejected' ORDER BY id"), 'note');
        $this->assertSame(['Amount does not match the checkout', 'Wrong currency', 'Unknown reference', 'Payment did not succeed (failed)'], $notes);
    }

    public function testRenewalAfterCancelKeepsTheMemberCancelled(): void
    {
        $this->becomeMember();
        $this->call('POST', '/api/me/membership/cancel');
        $this->advance('+1 day');
        $this->renew('rn_late', 21); // a charge that was already in flight
        $m = $this->row('SELECT * FROM memberships');
        $this->assertSame(['cancelled', 0, 2], [$m['status'], (int) $m['renews'], (int) $m['paid_months']]);
    }

    public function testFailedRenewalSetsAttentionAndEmailsTheCardLink(): void
    {
        $this->becomeMember();
        $this->advance('+1 month');
        $r = $this->event('invoice.payment_failed', ['subscription' => ['subscription_code' => 'SUB_one'], 'customer' => ['customer_code' => 'CUS_abc']]);
        $this->assertSame(200, $r->status);
        $m = $this->row('SELECT * FROM memberships');
        $this->assertSame(['attention', '2026-12-08 08:00:00'], [$m['status'], $m['last_failure_at']]);
        $this->assertCount(1, $this->mail->sent);
        $mail = $this->mail->sent[0];
        $this->assertSame($this->client['email'], $mail['to']);
        $this->assertSame('Please update your card - The Stretch Effect', $mail['subject']);
        $this->assertStringContainsString('https://paystack.test/manage/sub1', $mail['text']);
        $this->assertStringContainsString('href="https://paystack.test/manage/sub1"', $mail['html']);
        $this->assertStringContainsString('Hi Test Client', $mail['text']);
        $this->assertSame('attention', $this->member()['status']);
        $this->assertSame('2026-12-08T08:00:00Z', $this->member()['lastFailureAt']);
        // the same event again sends no second mail
        $this->event('invoice.payment_failed', ['subscription' => ['subscription_code' => 'SUB_one'], 'customer' => ['customer_code' => 'CUS_abc']]);
        $this->assertCount(1, $this->mail->sent);
        // paying afterwards puts the member back to active and clears the failure
        $this->renew('rn_fix', 31);
        $m = $this->row('SELECT * FROM memberships');
        $this->assertSame(['active', null, 2], [$m['status'], $m['last_failure_at'], (int) $m['paid_months']]);
    }

    public function testFailedRenewalWithoutALinkStillMailsTheMember(): void
    {
        $this->becomeMember();
        $this->fake->failManage = true;
        $this->event('invoice.payment_failed', ['subscription_code' => 'SUB_one']);
        $this->assertSame('attention', $this->member()['status']);
        $this->assertCount(1, $this->mail->sent);
        $this->assertStringNotContainsString('https://', $this->mail->sent[0]['text']);
        $this->assertStringContainsString('Update card', $this->mail->sent[0]['text']);
    }

    public function testPaymentFailedFindsTheMemberByCustomerCodeAndIgnoresStrangers(): void
    {
        $this->becomeMember();
        $this->event('invoice.payment_failed', ['customer' => ['customer_code' => 'CUS_abc']]);
        $this->assertSame('attention', $this->member()['status']);
        $this->event('invoice.payment_failed', ['subscription' => ['subscription_code' => 'SUB_nobody'], 'customer' => ['customer_code' => 'CUS_nobody']]);
        $this->assertSame('No matching member', $this->row("SELECT note FROM payment_events WHERE outcome = 'ignored'")['note']);
        $this->assertCount(1, $this->mail->sent);
    }

    public function testPaymentFailedForACancelledMemberIsIgnored(): void
    {
        $this->becomeMember();
        $this->call('POST', '/api/me/membership/cancel');
        $this->event('invoice.payment_failed', ['subscription_code' => 'SUB_one']);
        $this->assertSame('cancelled', $this->member()['status']);
        $this->assertSame([], $this->mail->sent);
        $this->assertSame('Not an active member', $this->row("SELECT note FROM payment_events WHERE type = 'invoice.payment_failed'")['note']);
    }

    public function testNotRenewAndDisableEventsStopRenewalButKeepAccess(): void
    {
        foreach (['subscription.not_renew', 'subscription.disable'] as $i => $ev) {
            $this->boot($this->config());
            $this->becomeMember();
            $this->assertSame(200, $this->event($ev, ['id' => 70 + $i, 'subscription_code' => 'SUB_one'])->status);
            $m = $this->row('SELECT * FROM memberships');
            $this->assertSame(['cancelled', 0, '2026-12-08 07:00:00'], [$m['status'], (int) $m['renews'], $m['paid_until']]);
            $this->assertTrue($this->member()['memberPriceActive']);
            $this->assertSame('Renewal stopped, access stays until paid_until', $this->row("SELECT note FROM payment_events WHERE type = '$ev'")['note']);
        }
    }

    public function testDisableKeepsLapsedAndPendingStatus(): void
    {
        $this->becomeMember();
        $this->app->db()->run("UPDATE memberships SET status = 'lapsed'");
        $this->event('subscription.disable', ['id' => 1, 'subscription_code' => 'SUB_one']);
        $m = $this->row('SELECT * FROM memberships');
        $this->assertSame(['lapsed', 0], [$m['status'], (int) $m['renews']]);
    }

    public function testCancelCallsTheProviderAndKeepsAccessUntilPaidUntil(): void
    {
        $this->becomeMember();
        $r = $this->call('POST', '/api/me/membership/cancel');
        $this->assertSame(200, $r['status']);
        $this->assertSame('cancelled', $r['json']['status']);
        $this->assertFalse($r['json']['renews']);
        $this->assertSame('2026-12-08T07:00:00Z', $r['json']['paidUntil']);
        $this->assertTrue($r['json']['memberPriceActive']);
        $d = $this->fake->callsTo('/subscription/disable')[0];
        $this->assertSame('POST', $d['method']);
        $this->assertSame(['code' => 'SUB_one', 'token' => 'tok-secret'], json_decode($d['body'], true));
        $ev = $this->row("SELECT * FROM payment_events WHERE type = 'membership.cancel'");
        $this->assertSame(['applied', $this->client['id']], [$ev['outcome'], $ev['user_id']]);
        // cancelling again is a no-op and does not call the provider again
        $r = $this->call('POST', '/api/me/membership/cancel');
        $this->assertSame(200, $r['status']);
        $this->assertCount(1, $this->fake->callsTo('/subscription/disable'));
        // access ends at paid_until
        $this->advance('+1 month');
        $this->assertFalse($this->member()['memberPriceActive']);
    }

    public function testCancelFailureChangesNothing(): void
    {
        $this->becomeMember();
        $this->fake->failDisable = true;
        $r = $this->call('POST', '/api/me/membership/cancel');
        $this->assertSame(500, $r['status']);
        $this->assertSame('We could not cancel just now. Please try again in a moment.', $r['json']['error']['message']);
        $this->assertSame('active', $this->member()['status']);
        $this->assertTrue($this->member()['renews']);
        $this->fake->failDisable = false;
        $this->fake->down = true;
        $this->assertSame(500, $this->call('POST', '/api/me/membership/cancel')['status']);
        $this->assertTrue($this->member()['renews']);
    }

    public function testCancelWithoutASubscriptionIsAConflict(): void
    {
        $this->assertSame(409, $this->call('POST', '/api/me/membership/cancel')['status']);
        $this->startMembership();
        $this->assertSame(409, $this->call('POST', '/api/me/membership/cancel')['status']);
        $this->app->db()->run("UPDATE memberships SET subscription_code = 'SUB_x'");
        $this->assertSame(409, $this->call('POST', '/api/me/membership/cancel')['status'], 'no email token stored');
        $this->assertSame([], $this->fake->callsTo('disable'));
    }

    public function testCardUpdateLinkForTheMember(): void
    {
        $this->becomeMember();
        $r = $this->call('POST', '/api/me/membership/card-link');
        $this->assertSame(200, $r['status']);
        $this->assertSame(['url' => 'https://paystack.test/manage/sub1'], $r['json']);
        $this->assertSame('GET', $this->fake->callsTo('/subscription/SUB_one/manage/link')[0]['method']);
        $this->fake->failManage = true;
        $this->assertSame(500, $this->call('POST', '/api/me/membership/card-link')['status']);
        $this->fake->failManage = false;
        $this->fake->manageLink = 'http://insecure.example/x';
        $this->assertSame(500, $this->call('POST', '/api/me/membership/card-link')['status']);
    }

    public function testCardUpdateLinkWithoutASubscriptionIsAConflict(): void
    {
        $this->assertSame(409, $this->call('POST', '/api/me/membership/card-link')['status']);
        $this->startMembership();
        $this->assertSame(409, $this->call('POST', '/api/me/membership/card-link')['status']);
    }

    public function testAlreadyAMemberCannotStartASecondSubscription(): void
    {
        $this->becomeMember();
        $r = $this->call('POST', '/api/me/membership/checkout', ['acceptTerms' => true]);
        $this->assertSame(409, $r['status']);
        $this->assertSame('You are already a member.', $r['json']['error']['message']);
        $this->assertSame('active', $this->member()['status']);
        $this->assertSame(1, $this->n('payment_checkouts', "kind = 'membership'"));
        $this->app->db()->run("UPDATE memberships SET status = 'attention'");
        $this->assertSame(409, $this->call('POST', '/api/me/membership/checkout', ['acceptTerms' => true])['status']);
    }

    public function testACancelledMemberCanJoinAgainAndKeepsTheirPaidTime(): void
    {
        $this->becomeMember();
        $this->call('POST', '/api/me/membership/cancel');
        $ref = $this->startMembership(); // allowed: renews is false
        $this->assertSame('cancelled', $this->member()['status'], 'the row is not downgraded to pending');
        $this->provider($ref, 8000, ['paid_at' => '2026-11-08T07:30:00.000Z']);
        $this->event('charge.success', ['id' => 80, 'reference' => $ref]);
        $m = $this->row('SELECT * FROM memberships');
        $this->assertSame(['active', 1, 2, '2027-01-08 07:00:00', '2026-11-08 07:00:00'], [$m['status'], (int) $m['renews'], (int) $m['paid_months'], $m['paid_until'], $m['started_at']]);
    }

    public function testALapsedMemberWhoJoinsAgainStartsFromOneMonth(): void
    {
        $this->becomeMember(2); // paid_until 2027-01-08 (renewal paid at the frozen clock)
        $this->advance('+3 months');
        $this->app->payments()->reconcile();
        $this->assertSame('lapsed', $this->member()['status']);
        $this->call('POST', '/api/me/membership/cancel');
        $ref = $this->startMembership();
        $this->provider($ref, 8000, ['paid_at' => '2027-02-08T08:00:00Z']);
        $this->event('charge.success', ['id' => 81, 'reference' => $ref]);
        $m = $this->row('SELECT * FROM memberships');
        $this->assertSame(['active', 1, '2027-02-08 08:00:00', '2027-03-08 08:00:00'], [$m['status'], (int) $m['paid_months'], $m['started_at'], $m['paid_until']]);
    }

    // ---------- lapse (cron) ----------

    public function testLapsedThreeDaysAfterPaidUntilExactly(): void
    {
        $this->becomeMember(); // paid_until 2026-12-08 07:00:00
        $this->app->db()->freeze('2026-12-11T07:00:00Z'); // exactly +3 days: not yet
        $this->assertSame(0, $this->app->payments()->reconcile()['lapsed']);
        $this->assertSame('active', $this->member()['status']);
        $this->app->db()->freeze('2026-12-11T07:00:01Z');
        $out = $this->app->payments()->reconcile();
        $this->assertSame(1, $out['lapsed']);
        $this->assertSame('lapsed', $this->member()['status']);
        $this->assertFalse($this->member()['memberPriceActive']);
        $this->assertSame(0, $this->app->payments()->reconcile()['lapsed']);
    }

    public function testLapseAlsoCoversAttentionAndCancelledButNotPending(): void
    {
        $this->becomeMember();
        foreach (['attention', 'cancelled'] as $st) {
            $this->app->db()->run('UPDATE memberships SET status = ?', [$st]);
            $this->app->db()->freeze('2026-12-12T00:00:00Z');
            $this->assertSame(1, $this->app->payments()->reconcile()['lapsed'], $st);
            $this->app->db()->freeze('2026-11-08T08:00:00Z');
        }
        $this->app->db()->run("UPDATE memberships SET status = 'pending', paid_until = NULL");
        $this->app->db()->freeze('2030-01-01T00:00:00Z');
        $this->assertSame(0, $this->app->payments()->reconcile()['lapsed']);
        $this->assertSame('pending', $this->member()['status']);
    }

    public function testCronRunIncludesThePaymentStep(): void
    {
        $this->becomeMember();
        $this->app->db()->freeze('2027-06-01T00:00:00Z');
        $r = $this->app->maintenance()->run();
        $this->assertSame(1, $r['payments']['lapsed']);
        $this->assertArrayHasKey('cleaned', $r);
        $this->assertSame('lapsed', $this->member()['status']);
    }

    // ---------- member price ----------

    public function testMemberPriceAppliesForTheMemberOnly(): void
    {
        $this->becomeMember(); // 10 % off, from the first paid month
        $ref = $this->startPack('five');
        $this->assertSame(225000, $this->fake->initialized[$ref]['amount']);
        $this->assertSame(225000, (int) $this->row('SELECT amount_cents FROM payment_checkouts WHERE reference = ?', [$ref])['amount_cents']);
        $this->assertSame(2250, (int) $this->row('SELECT price_zar FROM pack_requests')['price_zar']);
        // another client pays the list price
        $other = CoreTestKit::client($this->app, 'plain@example.com');
        $app2 = $this->app->withSession(new \StretchEffect\Session\ArraySession());
        CoreTestKit::loginClient($app2, $other);
        $r = CoreTestKit::call($app2, 'POST', '/api/me/packs/checkout', ['packageId' => 'five']);
        $this->assertSame(250000, $this->fake->initialized[$r['json']['reference']]['amount']);
        // the amount the provider confirms must match the member price
        $this->provider($ref, 250000);
        $this->event('charge.success', ['id' => 901, 'reference' => $ref]);
        $this->assertSame(0, $this->balance());
        $this->assertSame('Amount does not match the checkout', $this->row("SELECT note FROM payment_events WHERE event_key = 'charge.success:901'")['note']);
    }

    public function testMemberPriceFollowsTheJoinRuleAndPaidUntil(): void
    {
        $this->owner();
        $this->assertSame(200, $this->call('PATCH', '/api/admin/payments/settings', ['memberPriceAfterPaidMonths' => 2])['status']);
        $this->app = $this->app->withSession(new \StretchEffect\Session\ArraySession());
        CoreTestKit::loginClient($this->app, $this->client);
        $this->becomeMember(); // one paid month
        $this->assertFalse($this->member()['memberPriceActive'], 'rule: from the 2nd paid month');
        $ref = $this->startPack('five');
        $this->assertSame(250000, $this->fake->initialized[$ref]['amount']);
        $this->advance('+1 month');
        $this->renew('rn_2', 5);
        $this->assertTrue($this->member()['memberPriceActive']);
        $ref = $this->startPack('ten');
        $this->assertSame(405000, $this->fake->initialized[$ref]['amount']);
        // exactly at paid_until the member price is over (now < paid_until)
        $until = $this->row('SELECT paid_until FROM memberships')['paid_until'];
        $this->app->db()->freeze($until . 'Z');
        $this->assertFalse($this->member()['memberPriceActive']);
        $this->app->db()->freeze((new \DateTimeImmutable($until . 'Z'))->modify('-1 second'));
        $this->assertTrue($this->member()['memberPriceActive']);
    }

    public function testDiscountSettingChangesThePriceAndZeroHidesIt(): void
    {
        $this->becomeMember();
        $this->owner();
        $this->call('PATCH', '/api/admin/payments/settings', ['discountPercent' => 50]);
        $pk = array_column($this->call('GET', '/api/packages')['json'], null, 'id');
        $this->assertSame([275, 1250, 2250], [$pk['single']['memberPriceZar'], $pk['five']['memberPriceZar'], $pk['ten']['memberPriceZar']]);
        $this->call('PATCH', '/api/admin/payments/settings', ['discountPercent' => 0]);
        $pk = array_column($this->call('GET', '/api/packages')['json'], null, 'id');
        $this->assertArrayNotHasKey('memberPriceZar', $pk['five']);
        $this->call('PATCH', '/api/admin/payments/settings', ['discountPercent' => 15]);
        $pk = array_column($this->call('GET', '/api/packages')['json'], null, 'id');
        $this->assertSame(468, $pk['single']['memberPriceZar'], '550 x 0.85 = 467.5 rounds to 468');
        $this->assertSame(550, $pk['single']['priceZar']);
    }

    public function testPackagesShowMemberPriceOnlyWhenMembershipIsOn(): void
    {
        $pk = array_column($this->call('GET', '/api/packages')['json'], null, 'id');
        $this->assertSame([225 * 10, 4050, 495], [$pk['five']['memberPriceZar'], $pk['ten']['memberPriceZar'], $pk['single']['memberPriceZar']]);
        $this->boot(['paystack' => ['enabled' => false]] + $this->config());
        $this->assertArrayNotHasKey('memberPriceZar', $this->call('GET', '/api/packages')['json'][0]);
        $this->boot(array_replace_recursive($this->config(), ['paystack' => ['membership_plan_code' => '']]));
        $this->assertArrayNotHasKey('memberPriceZar', $this->call('GET', '/api/packages')['json'][0]);
        $this->assertSame(['id', 'name', 'sessions', 'priceZar', 'note'], array_keys($this->call('GET', '/api/packages')['json'][0]));
    }

    public function testMemberPriceMathAndAddMonthClamp(): void
    {
        $s = $this->app->paymentSettings();
        $this->assertSame(10, $s->discountPercent());
        $this->assertSame(1, $s->afterPaidMonths());
        $this->assertSame(495, $s->memberPrice(550));
        $this->assertSame(2250, $s->memberPrice(2500));
        $d = fn (string $x): string => PaymentApplier::addMonth(new \DateTimeImmutable($x, new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        $this->assertSame('2027-02-28 10:00:00', $d('2027-01-31 10:00:00'));
        $this->assertSame('2028-02-29 10:00:00', $d('2028-01-31 10:00:00'));
        $this->assertSame('2026-12-01 00:00:00', $d('2026-11-01 00:00:00'));
        $this->assertSame('2027-01-08 07:00:00', $d('2026-12-08 07:00:00'));
        $this->assertSame('2026-05-30 23:59:59', $d('2026-04-30 23:59:59'));
        $this->assertSame('2026-04-30 12:00:00', $d('2026-03-31 12:00:00'));
        $this->assertSame('2027-01-31 12:00:00', $d('2026-12-31 12:00:00'));
        $this->assertSame('2027-01-01 12:00:00', $d('2026-12-01 12:00:00'));
    }

    public function testJanuary31ChargeGivesTheEndOfFebruary(): void
    {
        $ref = $this->startMembership();
        $this->app->db()->freeze('2027-01-31T10:30:00Z');
        $this->provider($ref, 8000, ['paid_at' => '2027-01-31T10:00:00Z']);
        $this->event('charge.success', ['id' => 1, 'reference' => $ref]);
        $this->assertSame('2027-02-28T10:00:00Z', $this->member()['paidUntil']);
    }

    public function testPaidAtInTheFutureIsClampedToNow(): void
    {
        $ref = $this->startMembership();
        $this->provider($ref, 8000, ['paid_at' => '2027-01-01T00:00:00Z']);
        $this->event('charge.success', ['id' => 1, 'reference' => $ref]);
        $this->assertSame('2026-12-08T08:00:00Z', $this->member()['paidUntil']);
        $this->app->db()->run("UPDATE memberships SET status = 'lapsed', renews = 0, paid_until = '2020-01-01 00:00:00'");
        $ref = $this->startMembership();
        $this->provider($ref, 8000, ['paid_at' => 'garbage']);
        $this->event('charge.success', ['id' => 2, 'reference' => $ref]);
        $this->assertSame('2026-12-08T08:00:00Z', $this->member()['paidUntil'], 'unreadable paid_at: use the server clock');
    }

    public function testCardLast4MustBeFourDigits(): void
    {
        $ref = $this->startMembership();
        $this->provider($ref, 8000, ['authorization' => ['last4' => '12ab']]);
        $this->event('charge.success', ['id' => 1, 'reference' => $ref]);
        $this->assertArrayNotHasKey('cardLast4', $this->member());
    }

    // ---------- offers consent ----------

    public function testOffersOptInStoresTimeSourceAndVersion(): void
    {
        $r = $this->call('POST', '/api/me/offers', ['optIn' => true]);
        $this->assertSame(200, $r['status']);
        $this->assertTrue($r['json']['offersOptIn']);
        $this->assertSame('2026-11-08T08:00:00Z', $r['json']['offersOptInAt']);
        $u = $this->row('SELECT * FROM users WHERE id = ?', [$this->client['id']]);
        $this->assertSame(['2026-11-08 08:00:00', 'account', 'v1', null], [$u['offers_opt_in_at'], $u['offers_opt_in_source'], $u['offers_consent_version'], $u['offers_opt_out_at']]);
        // ticking again later keeps the first proof
        $this->advance('+1 day');
        $this->call('POST', '/api/me/offers', ['optIn' => true]);
        $this->assertSame('2026-11-08 08:00:00', $this->row('SELECT offers_opt_in_at FROM users WHERE id = ?', [$this->client['id']])['offers_opt_in_at']);
    }

    public function testOffersOptOutStoresTheTimeAndHidesTheConsent(): void
    {
        $this->call('POST', '/api/me/offers', ['optIn' => true]);
        $this->advance('+2 days');
        $r = $this->call('POST', '/api/me/offers', ['optIn' => false]);
        $this->assertFalse($r['json']['offersOptIn']);
        $this->assertArrayNotHasKey('offersOptInAt', $r['json']);
        $u = $this->row('SELECT * FROM users WHERE id = ?', [$this->client['id']]);
        $this->assertSame('2026-11-10 08:00:00', $u['offers_opt_out_at']);
        $this->assertSame('2026-11-08 08:00:00', $u['offers_opt_in_at'], 'the old proof is kept');
        // opting in again clears the opt-out and stamps a new time
        $this->advance('+1 day');
        $r = $this->call('POST', '/api/me/offers', ['optIn' => true]);
        $this->assertTrue($r['json']['offersOptIn']);
        $u = $this->row('SELECT * FROM users WHERE id = ?', [$this->client['id']]);
        $this->assertSame([null, '2026-11-11 08:00:00'], [$u['offers_opt_out_at'], $u['offers_opt_in_at']]);
    }

    public function testOptOutWithoutEverOptingInStillStoresTheTime(): void
    {
        $this->call('POST', '/api/me/offers', ['optIn' => false]);
        $u = $this->row('SELECT * FROM users WHERE id = ?', [$this->client['id']]);
        $this->assertSame(['2026-11-08 08:00:00', null], [$u['offers_opt_out_at'], $u['offers_opt_in_at']]);
        $this->assertFalse($this->member()['offersOptIn']);
    }

    public function testOffersOptInNeedsABoolean(): void
    {
        foreach ([[], ['optIn' => 'yes'], ['optIn' => 1], ['optIn' => null]] as $b) {
            $this->assertSame(422, $this->call('POST', '/api/me/offers', $b)['status']);
        }
        $this->assertSame(401, CoreTestKit::call($this->anon(), 'POST', '/api/me/offers', ['optIn' => true])['status']);
        $this->assertNull($this->row('SELECT offers_opt_in_at FROM users WHERE id = ?', [$this->client['id']])['offers_opt_in_at']);
    }

    public function testMembershipCheckoutOffersBoxIsStoredWithItsSource(): void
    {
        $this->startMembership(false);
        $this->assertNull($this->row('SELECT offers_opt_in_at FROM users WHERE id = ?', [$this->client['id']])['offers_opt_in_at'], 'unticked means no consent');
        $this->advance('+1 hour');
        $this->startMembership(true);
        $u = $this->row('SELECT * FROM users WHERE id = ?', [$this->client['id']]);
        $this->assertSame(['2026-11-08 09:00:00', 'membership_checkout', 'v1'], [$u['offers_opt_in_at'], $u['offers_opt_in_source'], $u['offers_consent_version']]);
        $this->assertTrue($this->member()['offersOptIn']);
    }

    public function testOffersConsentIsNotRequiredForMembership(): void
    {
        $r = $this->call('POST', '/api/me/membership/checkout', ['acceptTerms' => true]);
        $this->assertSame(201, $r['status']);
    }
}
