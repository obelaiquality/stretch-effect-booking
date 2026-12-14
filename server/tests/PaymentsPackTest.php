<?php
declare(strict_types=1);

namespace StretchEffect\Tests;

use StretchEffect\App;
use StretchEffect\Session\ArraySession;

/** Session packs paid online: checkout, return route, webhook, and the rules that keep value to once. */
final class PaymentsPackTest extends PaymentsTestCase
{
    public function testCheckoutCreatesPendingPackAndCheckoutAtTheServerPrice(): void
    {
        $r = $this->call('POST', '/api/me/packs/checkout', ['packageId' => 'five']);
        $this->assertSame(201, $r['status']);
        $ref = $r['json']['reference'];
        $this->assertMatchesRegularExpression('/^se_[0-9a-f]{24}$/', $ref);
        $this->assertSame('https://checkout.paystack.test/' . $ref, $r['json']['checkoutUrl']);
        $this->assertSame(['checkoutUrl', 'reference'], array_keys($r['json']));

        $co = $this->row('SELECT * FROM payment_checkouts WHERE reference = ?', [$ref]);
        $this->assertEquals(['kind' => 'pack', 'amount_cents' => 250000, 'status' => 'pending', 'user_id' => $this->client['id']], array_intersect_key($co, array_flip(['kind', 'amount_cents', 'status', 'user_id'])));
        $this->assertNull($co['completed_at']);
        $pack = $this->row('SELECT * FROM pack_requests WHERE id = ?', [$co['pack_request_id']]);
        $this->assertSame(['pending', 'online', 2500, 5, 'five'], [$pack['status'], $pack['pay_method'], $pack['price_zar'], $pack['sessions'], $pack['package_id']]);
        $this->assertSame(0, $this->balance());

        $init = $this->fake->initialized[$ref];
        $this->assertSame(250000, $init['amount']);
        $this->assertSame('ZAR', $init['currency']);
        $this->assertSame($this->client['email'], $init['email']);
        $this->assertSame('http://localhost:8090/api/payments/paystack/return', $init['callback_url']);
        $this->assertSame(['card', 'eft'], $init['channels']);
        $this->assertSame(['kind' => 'pack', 'user_id' => $this->client['id'], 'pack_request_id' => $pack['id']], $init['metadata']);
        $this->assertArrayNotHasKey('plan', $init);
        $call = $this->fake->callsTo('/transaction/initialize')[0];
        $this->assertSame('Bearer ' . self::KEY, $call['headers']['Authorization']);
        $this->assertSame('application/json', $call['headers']['Content-Type']);
        $this->assertSame('POST', $call['method']);
    }

    public function testManualRequestUsesTheMemberPriceOnlyWhileItApplies(): void
    {
        $r = $this->call('POST', '/api/me/packs', ['packageId' => 'five']);
        $this->assertSame(201, $r['status']);
        $this->assertSame(2500, $r['json']['priceZar']);

        $this->becomeMember(1);
        $r = $this->call('POST', '/api/me/packs', ['packageId' => 'five']);
        $this->assertSame(201, $r['status']);
        $this->assertSame(2250, $r['json']['priceZar']);
        $this->assertSame(2250, (int) $this->row('SELECT price_zar FROM pack_requests WHERE id = ?', [$r['json']['id']])['price_zar']);
        $this->assertArrayNotHasKey('payMethod', $r['json']);

        $this->advance('+2 months');
        $r = $this->call('POST', '/api/me/packs', ['packageId' => 'five']);
        $this->assertSame(2500, $r['json']['priceZar']);
    }

    public function testBrowserCannotChooseTheAmount(): void
    {
        $r = $this->call('POST', '/api/me/packs/checkout', ['packageId' => 'five', 'amount' => 1, 'priceZar' => 1, 'amountCents' => 100, 'price' => 1]);
        $this->assertSame(201, $r['status']);
        $this->assertSame(250000, $this->fake->initialized[$r['json']['reference']]['amount']);
        $this->assertSame(250000, (int) $this->row('SELECT amount_cents FROM payment_checkouts')['amount_cents']);
        $this->assertSame(2500, (int) $this->row('SELECT price_zar FROM pack_requests')['price_zar']);
        // only a package id: an unknown id, a missing id and a non-text id are refused before any provider call
        $this->fake->calls = [];
        $this->assertSame(404, $this->call('POST', '/api/me/packs/checkout', ['packageId' => 'nope'])['status']);
        $this->assertSame(422, $this->call('POST', '/api/me/packs/checkout', [])['status']);
        $this->assertSame(422, $this->call('POST', '/api/me/packs/checkout', ['packageId' => 5])['status']);
        $this->assertSame([], $this->fake->calls);
    }

    public function testReturnVerifiesAppliesOnceAndRedirects(): void
    {
        $ref = $this->startPack();
        $this->provider($ref, 250000);
        $r = $this->call('GET', '/api/payments/paystack/return', null, ['reference' => $ref]);
        $this->assertSame(302, $r['status']);
        $this->assertSame('http://localhost:8090/#/packs?payment=success', $r['headers']['Location']);
        $this->assertSame(5, $this->balance());
        $pack = $this->row('SELECT * FROM pack_requests');
        $this->assertSame('paid', $pack['status']);
        $this->assertSame('PAYSTACK-' . strtoupper($ref), $pack['payment_reference']);
        $this->assertSame('success', $this->row('SELECT status FROM payment_checkouts')['status']);
        $this->assertNotNull($this->row('SELECT completed_at FROM payment_checkouts')['completed_at']);
        $this->assertSame(['paystack'], array_column($this->app->db()->all("SELECT actor FROM credit_ledger WHERE reason = 'purchase'"), 'actor'));
        $ev = $this->row('SELECT * FROM payment_events');
        $this->assertSame(['paystack', 'return:' . $ref, 'return.verify', $ref, 'applied', 250000], [$ev['provider'], $ev['event_key'], $ev['type'], $ev['reference'], $ev['outcome'], $ev['amount_cents']]);
        $this->assertSame($this->client['id'], $ev['user_id']);
        $this->assertNotNull($this->row('SELECT 1 AS x FROM payment_references WHERE ref = ?', ['PAYSTACK-' . strtoupper($ref)]));

        // a refresh of the return page: success again, no second load, no second provider call
        $calls = count($this->fake->calls);
        $r = $this->call('GET', '/api/payments/paystack/return', null, ['reference' => $ref]);
        $this->assertSame('http://localhost:8090/#/packs?payment=success', $r['headers']['Location']);
        $this->assertSame(5, $this->balance());
        $this->assertCount($calls, $this->fake->calls);
        $this->assertSame(1, $this->n('payment_events'));
    }

    public function testReturnAcceptsTrxrefToo(): void
    {
        $ref = $this->startPack('single');
        $this->provider($ref, 55000);
        $r = $this->call('GET', '/api/payments/paystack/return', null, ['trxref' => $ref]);
        $this->assertSame('http://localhost:8090/#/packs?payment=success', $r['headers']['Location']);
        $this->assertSame(1, $this->balance());
    }

    public function testReturnReferenceWinsOverTrxrefAndEmptyReferenceFallsBack(): void
    {
        $ref = $this->startPack('single');
        $this->provider($ref, 55000);
        $r = $this->call('GET', '/api/payments/paystack/return', null, ['reference' => $ref, 'trxref' => 'se_' . str_repeat('0', 24)]);
        $this->assertSame('http://localhost:8090/#/packs?payment=success', $r['headers']['Location']);
        $ref2 = $this->startPack('single');
        $this->provider($ref2, 55000);
        $r = $this->call('GET', '/api/payments/paystack/return', null, ['reference' => '', 'trxref' => $ref2]);
        $this->assertSame('http://localhost:8090/#/packs?payment=success', $r['headers']['Location']);
    }

    public function testReturnWithUnknownOrOddReferenceIsFailedAndNeverRedirectsAway(): void
    {
        foreach (['', 'se_' . str_repeat('a', 24), 'se_' . str_repeat('A', 24), 'se_' . str_repeat('a', 23), 'se_' . str_repeat('a', 24) . "\n", 'https://evil.example/', '//evil.example', "x\r\nLocation: https://evil.example", '../../x', str_repeat('a', 5000)] as $ref) {
            $r = $this->call('GET', '/api/payments/paystack/return', null, ['reference' => $ref]);
            $this->assertSame(302, $r['status']);
            $this->assertSame('http://localhost:8090/#/packs?payment=failed', $r['headers']['Location'], $ref);
        }
        $this->assertSame([], $this->fake->calls, 'no provider call for a reference we never made');
        $this->assertSame(302, $this->call('GET', '/api/payments/paystack/return')['status']);
        $this->assertSame('http://localhost:8090/#/packs?payment=failed', $this->call('GET', '/api/payments/paystack/return')['headers']['Location']);
    }

    public function testReturnPendingWhenProviderUnreachableOrNotFinished(): void
    {
        $ref = $this->startPack();
        $this->fake->down = true;
        $r = $this->call('GET', '/api/payments/paystack/return', null, ['reference' => $ref]);
        $this->assertSame('http://localhost:8090/#/packs?payment=pending', $r['headers']['Location']);
        $this->fake->down = false;
        // the provider has not seen the payment yet (404)
        $r = $this->call('GET', '/api/payments/paystack/return', null, ['reference' => $ref]);
        $this->assertSame('http://localhost:8090/#/packs?payment=pending', $r['headers']['Location']);
        // ongoing
        $this->provider($ref, 250000, ['status' => 'ongoing']);
        $r = $this->call('GET', '/api/payments/paystack/return', null, ['reference' => $ref]);
        $this->assertSame('http://localhost:8090/#/packs?payment=pending', $r['headers']['Location']);
        $this->assertSame(0, $this->balance());
        $this->assertSame('pending', $this->row('SELECT status FROM payment_checkouts')['status']);
        $this->assertSame(0, $this->n('payment_events'));
    }

    public function testReturnFailedPaymentClosesTheCheckoutAndLoadsNothing(): void
    {
        $ref = $this->startPack();
        $this->provider($ref, 250000, ['status' => 'failed']);
        $r = $this->call('GET', '/api/payments/paystack/return', null, ['reference' => $ref]);
        $this->assertSame('http://localhost:8090/#/packs?payment=failed', $r['headers']['Location']);
        $this->assertSame('failed', $this->row('SELECT status FROM payment_checkouts')['status']);
        $this->assertSame(0, $this->balance());
        $this->assertSame('pending', $this->row('SELECT status FROM pack_requests')['status']);
        $ev = $this->row('SELECT * FROM payment_events');
        $this->assertSame('rejected', $ev['outcome']);
        $this->assertSame('Payment did not succeed (failed)', $ev['note']);
        // the customer tries again on the same page and pays: a later success still applies
        $this->provider($ref, 250000);
        $r = $this->call('GET', '/api/payments/paystack/return', null, ['reference' => $ref]);
        $this->assertSame('http://localhost:8090/#/packs?payment=success', $r['headers']['Location']);
        $this->assertSame(5, $this->balance());
    }

    public function testReturnAbandonedStatusMarksTheCheckoutAbandoned(): void
    {
        $ref = $this->startPack();
        $this->provider($ref, 250000, ['status' => 'abandoned']);
        $this->call('GET', '/api/payments/paystack/return', null, ['reference' => $ref]);
        $this->assertSame('abandoned', $this->row('SELECT status FROM payment_checkouts')['status']);
    }

    public function testReturnForAMembershipCheckoutGoesToTheMembershipPage(): void
    {
        $ref = $this->startMembership();
        $this->provider($ref, 1); // wrong amount
        $r = $this->call('GET', '/api/payments/paystack/return', null, ['reference' => $ref]);
        $this->assertSame('http://localhost:8090/#/membership?payment=failed', $r['headers']['Location']);
        $ref = $this->startMembership();
        $this->provider($ref, 8000);
        $r = $this->call('GET', '/api/payments/paystack/return', null, ['reference' => $ref]);
        $this->assertSame('http://localhost:8090/#/membership?payment=success', $r['headers']['Location']);
    }

    public function testReturnWhenTheKeyIsNotUsableIsPendingAndCallsNothing(): void
    {
        $ref = $this->startPack();
        $this->provider($ref, 250000);
        $noKey = App::fromConfig(CoreTestKit::config(['paystack' => ['enabled' => true, 'secret_key' => '']]), ['db' => $this->app->db(), 'session' => new ArraySession(), 'paystack_transport' => $this->fake]);
        $calls = count($this->fake->calls);
        $r = CoreTestKit::call($noKey, 'GET', '/api/payments/paystack/return', null, ['reference' => $ref]);
        $this->assertSame('http://localhost:8090/#/packs?payment=pending', $r['headers']['Location']);
        $this->assertCount($calls, $this->fake->calls);
        $this->assertSame(0, $this->balance());
    }

    public function testWebhookChargeSuccessAppliesPack(): void
    {
        $ref = $this->startPack();
        $this->provider($ref, 250000);
        $r = $this->event('charge.success', ['id' => 555, 'reference' => $ref, 'amount' => 1, 'status' => 'success']);
        $this->assertSame(200, $r->status);
        $this->assertSame('{"ok":true}', $r->body);
        $this->assertSame(5, $this->balance());
        $ev = $this->row('SELECT * FROM payment_events');
        $this->assertSame(['charge.success:555', 'charge.success', 'applied', 250000, $ref], [$ev['event_key'], $ev['type'], $ev['outcome'], $ev['amount_cents'], $ev['reference']]);
        $this->assertSame('Pack paid, sessions loaded', $ev['note']);
        $this->assertSame('success', $this->row('SELECT status FROM payment_checkouts')['status']);
    }

    public function testWebhookNeverTrustsTheAmountInTheBody(): void
    {
        $ref = $this->startPack();
        $this->provider($ref, 100); // the provider says 100 cents
        $r = $this->event('charge.success', ['id' => 9, 'reference' => $ref, 'amount' => 250000, 'currency' => 'ZAR', 'status' => 'success']);
        $this->assertSame(200, $r->status);
        $this->assertSame(0, $this->balance());
        $ev = $this->row('SELECT * FROM payment_events');
        $this->assertSame(['rejected', 'Amount does not match the checkout', 100], [$ev['outcome'], $ev['note'], $ev['amount_cents']]);
        $this->assertSame('failed', $this->row('SELECT status FROM payment_checkouts')['status']);
    }

    public function testDuplicateWebhookIsANoOp(): void
    {
        $ref = $this->startPack();
        $this->provider($ref, 250000);
        $this->assertSame(200, $this->event('charge.success', ['id' => 7, 'reference' => $ref])->status);
        $calls = count($this->fake->calls);
        $r = $this->event('charge.success', ['id' => 7, 'reference' => $ref]);
        $this->assertSame(200, $r->status);
        $this->assertSame('{"ok":true}', $r->body);
        $this->assertSame(5, $this->balance());
        $this->assertSame(1, $this->n('payment_events'));
        $this->assertCount($calls, $this->fake->calls, 'a repeat costs no provider call');
        $this->assertSame(1, $this->n('credit_ledger', "reason = 'purchase'"));
    }

    public function testWebhookThenReturnLoadsOnce(): void
    {
        $ref = $this->startPack();
        $this->provider($ref, 250000);
        $this->event('charge.success', ['id' => 70, 'reference' => $ref]);
        $r = $this->call('GET', '/api/payments/paystack/return', null, ['reference' => $ref]);
        $this->assertSame('http://localhost:8090/#/packs?payment=success', $r['headers']['Location']);
        $this->assertSame(5, $this->balance());
        $this->assertSame(1, $this->n('credit_ledger', "reason = 'purchase'"));
    }

    public function testReturnThenWebhookLoadsOnceAndRecordsADuplicate(): void
    {
        $ref = $this->startPack();
        $this->provider($ref, 250000);
        $this->call('GET', '/api/payments/paystack/return', null, ['reference' => $ref]);
        $this->assertSame(200, $this->event('charge.success', ['id' => 71, 'reference' => $ref])->status);
        $this->assertSame(5, $this->balance());
        $this->assertSame(1, $this->n('credit_ledger', "reason = 'purchase'"));
        $dup = $this->row("SELECT * FROM payment_events WHERE event_key = 'charge.success:71'");
        $this->assertSame(['duplicate', 'Already applied'], [$dup['outcome'], $dup['note']]);
    }

    public function testCurrencyMismatchIsRejected(): void
    {
        $ref = $this->startPack();
        $this->provider($ref, 250000, ['currency' => 'USD']);
        $this->assertSame(200, $this->event('charge.success', ['id' => 11, 'reference' => $ref])->status);
        $this->assertSame(0, $this->balance());
        $this->assertSame(['rejected', 'Wrong currency'], [$this->row('SELECT outcome, note FROM payment_events')['outcome'], $this->row('SELECT outcome, note FROM payment_events')['note']]);
    }

    public function testUnknownReferenceIsRejectedWithoutAProviderCall(): void
    {
        $this->provider('ghost_1', 250000);
        $r = $this->event('charge.success', ['id' => 12, 'reference' => 'ghost_1']);
        $this->assertSame(200, $r->status);
        $this->assertSame([], $this->fake->calls);
        $ev = $this->row('SELECT * FROM payment_events');
        $this->assertSame(['rejected', 'Unknown reference', 'ghost_1', null], [$ev['outcome'], $ev['note'], $ev['reference'], $ev['user_id']]);
        $this->assertSame(0, $this->n('payment_checkouts'));
        $this->assertSame(0, $this->n('credit_ledger'));
    }

    public function testMalformedReferenceInAnEventIsRejected(): void
    {
        foreach ([null, '', 5, ['a'], 'has space', str_repeat('a', 101), "a\nb"] as $i => $ref) {
            $this->assertSame(200, $this->event('charge.success', ['id' => 100 + $i, 'reference' => $ref])->status);
        }
        $this->assertSame([], $this->fake->calls);
        $this->assertSame(7, $this->n('payment_events', "outcome = 'rejected' AND note = 'Missing or malformed reference'"));
        $this->assertNull($this->row('SELECT reference FROM payment_events LIMIT 1')['reference']);
        $r = $this->event('charge.success', ['id' => 300, 'reference' => str_repeat('a', 100)]); // exactly 100: well formed, just unknown
        $this->assertSame('Unknown reference', $this->row("SELECT note FROM payment_events WHERE event_key = 'charge.success:300'")['note']);
    }

    public function testProviderAnsweringForAnotherReferenceIsRejected(): void
    {
        $ref = $this->startPack();
        $this->fake->transactions[$ref] = $this->tx('other_ref', 250000);
        $this->event('charge.success', ['id' => 13, 'reference' => $ref]);
        $this->assertSame(0, $this->balance());
        $this->assertSame('Provider answered for a different reference', $this->row('SELECT note FROM payment_events')['note']);
        $r = $this->call('GET', '/api/payments/paystack/return', null, ['reference' => $ref]);
        $this->assertSame('http://localhost:8090/#/packs?payment=failed', $r['headers']['Location']);
        $this->assertSame(0, $this->balance());
    }

    public function testProviderDownGivesA503AndStoresNothingSoTheRetryWorks(): void
    {
        $ref = $this->startPack();
        $this->provider($ref, 250000);
        $this->fake->down = true;
        $r = $this->event('charge.success', ['id' => 14, 'reference' => $ref]);
        $this->assertSame(503, $r->status);
        $this->assertStringNotContainsString('refused', $r->body);
        $this->assertSame(0, $this->n('payment_events'));
        $this->fake->down = false;
        $this->assertSame(200, $this->event('charge.success', ['id' => 14, 'reference' => $ref])->status);
        $this->assertSame(5, $this->balance());
    }

    public function testOwnerMarkedPaidFirstMeansTheOnlinePaymentIsRejectedNotDoubleLoaded(): void
    {
        $ref = $this->startPack();
        $packId = $this->row('SELECT id FROM pack_requests')['id'];
        $this->app->credits()->markPackPaid($packId, null, 'owner');
        $this->assertSame(5, $this->balance());
        $this->provider($ref, 250000);
        $this->assertSame(200, $this->event('charge.success', ['id' => 15, 'reference' => $ref])->status);
        $this->assertSame(5, $this->balance());
        $ev = $this->row('SELECT * FROM payment_events');
        $this->assertSame('rejected', $ev['outcome']);
        $this->assertStringStartsWith('Verified payment could not be applied: ', $ev['note']);
        $this->assertSame('failed', $this->row('SELECT status FROM payment_checkouts')['status']);
        $this->assertSame(0, $this->n('payment_references', "ref LIKE 'PAYSTACK-%'"), 'the failed attempt left no reference behind');
    }

    public function testASecondCheckoutForTheSamePackReusesThePendingRequest(): void
    {
        $a = $this->startPack();
        $b = $this->startPack();
        $this->assertNotSame($a, $b);
        $this->assertSame(1, $this->n('pack_requests'));
        $this->assertSame(2, $this->n('payment_checkouts'));
        $this->startPack('single');
        $this->assertSame(2, $this->n('pack_requests'));
        // both references are paid: the sessions load once, the second payment is flagged for the owner
        $this->provider($a, 250000);
        $this->provider($b, 250000);
        $this->event('charge.success', ['id' => 1, 'reference' => $a]);
        $this->event('charge.success', ['id' => 2, 'reference' => $b]);
        $this->assertSame(5, $this->balance());
        $this->assertSame(1, $this->n('payment_events', "outcome = 'rejected'"));
    }

    public function testPendingManualRequestsAreNotReusedForOnline(): void
    {
        $this->call('POST', '/api/me/packs', ['packageId' => 'five']);
        $this->startPack();
        $this->assertSame(2, $this->n('pack_requests'));
        $this->assertSame(1, $this->n('pack_requests', "pay_method = 'online'"));
        $this->assertSame(1, $this->n('pack_requests', "pay_method = 'manual'"));
    }

    public function testPacksListShowsPayMethodOnlineOnly(): void
    {
        $this->call('POST', '/api/me/packs', ['packageId' => 'single']);
        $this->startPack('five');
        $list = $this->call('GET', '/api/me/packs')['json'];
        $by = array_column($list, null, 'packageId');
        $this->assertSame('online', $by['five']['payMethod']);
        $this->assertArrayNotHasKey('payMethod', $by['single']);
    }

    public function testAnonymousCannotStartACheckout(): void
    {
        $r = CoreTestKit::call($this->anon(), 'POST', '/api/me/packs/checkout', ['packageId' => 'five']);
        $this->assertSame(401, $r['status']);
        $this->assertSame(0, $this->n('payment_checkouts'));
    }

    public function testCheckoutNeedsACsrfToken(): void
    {
        $r = CoreTestKit::call($this->app, 'POST', '/api/me/packs/checkout', ['packageId' => 'five'], [], false);
        $this->assertSame(403, $r['status']);
        $this->assertSame(0, $this->n('payment_checkouts'));
    }

    public function testCheckoutsAreLimitedToTenAnHourPerUser(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->assertSame(201, $this->call('POST', '/api/me/packs/checkout', ['packageId' => 'single'])['status']);
        }
        $r = $this->call('POST', '/api/me/packs/checkout', ['packageId' => 'single']);
        $this->assertSame(429, $r['status']);
        $this->assertSame('rate_limited', $r['json']['error']['code']);
        $this->assertSame(10, $this->n('payment_checkouts'));
        // membership checkouts share the bucket; another user has their own
        $this->assertSame(429, $this->call('POST', '/api/me/membership/checkout', ['acceptTerms' => true])['status']);
        $this->advance('+1 hour');
        $this->assertSame(201, $this->call('POST', '/api/me/packs/checkout', ['packageId' => 'single'])['status']);
    }

    public function testProviderFailureOnInitializeGivesACleanErrorAndClosesTheCheckout(): void
    {
        $this->fake->failInitialize = true;
        $r = $this->call('POST', '/api/me/packs/checkout', ['packageId' => 'five']);
        $this->assertSame(500, $r['status']);
        $this->assertSame('server', $r['json']['error']['code']);
        $this->assertStringNotContainsString('secret provider detail', $r['body']);
        $this->assertStringNotContainsString(self::KEY, $r['body']);
        $this->assertSame('failed', $this->row('SELECT status FROM payment_checkouts')['status']);
    }

    public function testNetworkFailureOnInitializeIsCleanToo(): void
    {
        $this->fake->down = true;
        $r = $this->call('POST', '/api/me/packs/checkout', ['packageId' => 'five']);
        $this->assertSame(500, $r['status']);
        $this->assertSame('The payment page could not be opened. Please try again in a moment.', $r['json']['error']['message']);
    }
}
