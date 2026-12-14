<?php
declare(strict_types=1);

namespace StretchEffect\Tests;

use StretchEffect\Payments\PaystackClient;
use StretchEffect\Payments\PaystackException;

/** Config, switches, owner routes, cron reconcile and the provider client itself. */
final class PaymentsOwnerTest extends PaymentsTestCase
{
    // ---------- config and switches ----------

    public function testConfigShapeForTestMode(): void
    {
        $r = $this->call('GET', '/api/payments/config');
        $this->assertSame(200, $r['status']);
        $this->assertSame([
            'onlinePayments' => true,
            'mode' => 'test',
            'membership' => ['enabled' => true, 'priceZar' => 80, 'discountPercent' => 10, 'memberPriceAfterPaidMonths' => 1],
            'business' => ['name' => 'The Stretch Effect', 'email' => 'hello@example.com', 'phone' => '021 000 0000', 'address' => '1 Test Street, Cape Town'],
            'offersConsentText' => 'Send me member offers and news by email. I can unsubscribe at any time.',
            'offersConsentVersion' => 'v1',
        ], $r['json']);
        $this->assertSame(200, CoreTestKit::call($this->anon(), 'GET', '/api/payments/config')['status'], 'public: shown before sign-in');
    }

    public function testLiveKeyGivesLiveModeOutsideDev(): void
    {
        $this->boot(array_replace_recursive($this->config(), ['app' => ['env' => 'live'], 'paystack' => ['secret_key' => 'sk_live_unitTestKeyOnly0001']]));
        $j = $this->call('GET', '/api/payments/config')['json'];
        $this->assertSame(['live', true], [$j['mode'], $j['onlinePayments']]);
        $this->startPack();
        $this->assertSame('Bearer sk_live_unitTestKeyOnly0001', $this->fake->callsTo('/transaction/initialize')[0]['headers']['Authorization']);
    }

    public function testLiveKeyInDevIsRefusedEverywhere(): void
    {
        $this->boot(array_replace_recursive($this->config(), ['paystack' => ['secret_key' => 'sk_live_unitTestKeyOnly0001']]));
        $j = $this->call('GET', '/api/payments/config')['json'];
        $this->assertFalse($j['onlinePayments']);
        $this->assertFalse($j['membership']['enabled']);
        $this->assertSame('live', $j['mode']);
        $r = $this->call('POST', '/api/me/packs/checkout', ['packageId' => 'five']);
        $this->assertSame([409, 'Online payments are not switched on'], [$r['status'], $r['json']['error']['message']]);
        $this->assertSame([], $this->fake->calls);
        $this->assertSame(0, $this->n('payment_checkouts'));
        $raw = json_encode(['event' => 'charge.success', 'data' => ['id' => 1, 'reference' => 'x']]);
        $this->assertSame(401, $this->hook([], self::sign($raw, 'sk_live_unitTestKeyOnly0001'), [], $raw)->status);
        $this->assertSame('No Paystack secret key is configured', (new \StretchEffect\Payments\PaymentSettings($this->app->db(), new \StretchEffect\Config(['paystack' => ['secret_key' => '']])))->keyProblem());
        $this->assertSame('A live Paystack key is not allowed when app.env is dev', $this->app->paymentSettings()->keyProblem());
    }

    public function testLiveKeyWhenEnvIsMissingDefaultsToDevAndIsRefused(): void
    {
        $cfg = CoreTestKit::config(['paystack' => ['enabled' => true, 'secret_key' => 'sk_live_unitTestKeyOnly0001']]);
        unset($cfg['app']['env']);
        $app = \StretchEffect\App::fromConfig($cfg, ['db' => $this->app->db()]);
        $this->assertNotNull($app->paymentSettings()->keyProblem());
        $cfg['app']['env'] = 'live';
        $this->assertNull(\StretchEffect\App::fromConfig($cfg, ['db' => $this->app->db()])->paymentSettings()->keyProblem());
    }

    public function testDisabledSwitchClosesEveryCheckoutRoute(): void
    {
        $this->boot(array_replace_recursive($this->config(), ['paystack' => ['enabled' => false]]));
        $j = $this->call('GET', '/api/payments/config')['json'];
        $this->assertFalse($j['onlinePayments']);
        $this->assertFalse($j['membership']['enabled']);
        $this->assertSame('test', $j['mode']);
        foreach ([['/api/me/packs/checkout', ['packageId' => 'five']], ['/api/me/membership/checkout', ['acceptTerms' => true]]] as [$path, $body]) {
            $r = $this->call('POST', $path, $body);
            $this->assertSame(409, $r['status'], $path);
            $this->assertSame('conflict', $r['json']['error']['code']);
            $this->assertSame('Online payments are not switched on', $r['json']['error']['message']);
        }
        $this->assertSame([], $this->fake->calls);
        $this->assertSame(0, $this->n('payment_checkouts'));
        $this->assertSame(0, $this->n('pack_requests'));
        // the manual route stays
        $this->assertSame(201, $this->call('POST', '/api/me/packs', ['packageId' => 'five'])['status']);
    }

    public function testMissingOrMalformedKeyCountsAsOff(): void
    {
        foreach (['', 'abc', 'sk_test_', 'sk_test_bad key', 'pk_test_abcdef', "sk_test_abc d", 'sk_prod_abc'] as $key) {
            $this->boot(array_replace_recursive($this->config(), ['paystack' => ['secret_key' => $key]]));
            $this->assertFalse($this->call('GET', '/api/payments/config')['json']['onlinePayments'], $key);
            $this->assertSame(409, $this->call('POST', '/api/me/packs/checkout', ['packageId' => 'five'])['status']);
        }
    }

    public function testNoPaystackBlockAtAllIsOffAndDemoSafe(): void
    {
        $cfg = CoreTestKit::config();
        $app = \StretchEffect\App::fromConfig($cfg, ['db' => $this->app->db(), 'session' => new \StretchEffect\Session\ArraySession()]);
        $j = CoreTestKit::call($app, 'GET', '/api/payments/config')['json'];
        $this->assertFalse($j['onlinePayments']);
        $this->assertSame(['name' => '', 'email' => '', 'phone' => '', 'address' => ''], $j['business']);
        $this->assertSame(80, $j['membership']['priceZar']);
    }

    // ---------- owner routes ----------

    public function testOwnerRoutesAreOwnerOnly(): void
    {
        $uid = $this->client['id'];
        $routes = [['GET', '/api/admin/members', null], ['POST', "/api/admin/members/$uid/card-link", null], ['GET', '/api/admin/payments', null], ['PATCH', '/api/admin/payments/settings', ['discountPercent' => 5]]];
        foreach ($routes as [$m, $p, $b]) {
            $this->assertSame(403, $this->call($m, $p, $b)['status'], "client on $p");
            $this->assertSame(401, CoreTestKit::call($this->anon(), $m, $p, $b)['status'], "anonymous on $p");
        }
        $this->assertSame(10, $this->app->paymentSettings()->discountPercent());
        $this->assertSame(0, $this->n('audit_log', "action LIKE 'payments.%'"));
    }

    public function testMembersList(): void
    {
        $this->becomeMember();
        $other = CoreTestKit::client($this->app, 'second@example.com', 0, 'Second Person');
        $this->app->db()->run("INSERT INTO memberships (user_id, status, renews, paid_months, updated_at) VALUES (?, 'pending', 0, 0, '2026-11-01 00:00:00')", [$other['id']]);
        $this->owner();
        $r = $this->call('GET', '/api/admin/members');
        $this->assertSame(200, $r['status']);
        $this->assertCount(2, $r['json']);
        $first = $r['json'][0];
        $this->assertSame($this->client['id'], $first['user']['id']);
        $this->assertSame('client', $first['user']['role']);
        $this->assertSame('active', $first['membership']['status']);
        $this->assertSame(1, $first['membership']['paidMonths']);
        $this->assertArrayNotHasKey('password_hash', $first['user']);
        $this->assertSame('pending', $r['json'][1]['membership']['status']);
        $this->assertSame('Second Person', $r['json'][1]['user']['name']);
        $this->assertStringNotContainsString('SUB_one', $r['body']);
        $this->assertStringNotContainsString('tok-secret', $r['body']);
    }

    public function testOwnerSendsTheCardLinkOncePer24Hours(): void
    {
        $this->becomeMember();
        $this->owner();
        $uid = $this->client['id'];
        $r = $this->call('POST', "/api/admin/members/$uid/card-link");
        $this->assertSame([200, ['ok' => true]], [$r['status'], $r['json']]);
        $this->assertSame('POST', $this->fake->callsTo('/subscription/SUB_one/manage/email')[0]['method']);
        $r = $this->call('POST', "/api/admin/members/$uid/card-link");
        $this->assertSame(429, $r['status']);
        $this->assertCount(1, $this->fake->callsTo('/manage/email'));
        $this->assertSame(1, $this->n('audit_log', "action = 'payments.card_link'"));
        $this->advance('+1 day');
        $this->assertSame(200, $this->call('POST', "/api/admin/members/$uid/card-link")['status']);
        $this->assertCount(2, $this->fake->callsTo('/manage/email'));
    }

    public function testCardLinkFailureDoesNotUseUpTheDay(): void
    {
        $this->becomeMember();
        $this->owner();
        $uid = $this->client['id'];
        $this->fake->failManage = true;
        $this->assertSame(500, $this->call('POST', "/api/admin/members/$uid/card-link")['status']);
        $this->fake->failManage = false;
        $this->assertSame(200, $this->call('POST', "/api/admin/members/$uid/card-link")['status']);
        $this->assertSame(0, $this->n('audit_log', "action = 'payments.card_link' AND summary = 'x'"));
    }

    public function testCardLinkNeedsASubscriptionAndAValidId(): void
    {
        $this->owner();
        $this->assertSame(404, $this->call('POST', '/api/admin/members/' . $this->client['id'] . '/card-link')['status']);
        $this->assertSame(404, $this->call('POST', '/api/admin/members/' . str_repeat('f', 16) . '/card-link')['status']);
        $this->assertSame(404, $this->call('POST', '/api/admin/members/short/card-link')['status']);
        $this->assertSame([], $this->fake->calls);
    }

    public function testPaymentEventsList(): void
    {
        $ref = $this->startPack();
        $this->provider($ref, 250000);
        $this->event('charge.success', ['id' => 1, 'reference' => $ref]);
        $this->event('transfer.success', ['id' => 2]);
        $this->event('charge.success', ['id' => 3, 'reference' => 'unknown_ref']);
        $this->owner();
        $r = $this->call('GET', '/api/admin/payments');
        $this->assertSame(200, $r['status']);
        $this->assertCount(3, $r['json']);
        $newest = $r['json'][0];
        $this->assertSame(['type' => 'charge.success', 'reference' => 'unknown_ref', 'outcome' => 'rejected', 'note' => 'Unknown reference'], array_intersect_key($newest, array_flip(['type', 'reference', 'outcome', 'note'])));
        $this->assertArrayNotHasKey('userId', $newest);
        $this->assertArrayNotHasKey('amountZar', $newest);
        $applied = $r['json'][2];
        $this->assertSame(2500, $applied['amountZar']);
        $this->assertSame($this->client['id'], $applied['userId']);
        $this->assertSame('applied', $applied['outcome']);
        $this->assertSame('2026-11-08T08:00:00Z', $applied['receivedAt']);
        $this->assertSame(['id', 'type', 'reference', 'userId', 'amountZar', 'outcome', 'note', 'receivedAt'], array_keys($applied));
        $this->assertIsString($applied['id']);
        $this->assertCount(1, $this->call('GET', '/api/admin/payments', null, ['limit' => '1'])['json']);
        $this->assertCount(1, $this->call('GET', '/api/admin/payments', null, ['limit' => '0'])['json'], 'limit is at least 1');
        $this->assertCount(3, $this->call('GET', '/api/admin/payments', null, ['limit' => '9999'])['json']);
    }

    public function testPaymentEventAmountKeepsCents(): void
    {
        $this->app->db()->run("INSERT INTO payment_events (provider, event_key, type, outcome, amount_cents, received_at) VALUES ('paystack', 'k1', 't', 'applied', 1250, '2026-11-08 08:00:00')");
        $this->owner();
        $this->assertSame(12.5, $this->call('GET', '/api/admin/payments')['json'][0]['amountZar']);
    }

    public function testEventLimitIsCappedAt500(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->app->db()->run("INSERT INTO payment_events (provider, event_key, type, outcome, received_at) VALUES ('paystack', ?, 't', 'ignored', '2026-11-08 08:00:00')", ['k' . $i]);
        }
        $this->assertCount(3, $this->app->payments()->events(500));
        $this->assertCount(3, $this->app->payments()->events(100000));
        $this->assertCount(1, $this->app->payments()->events(-5));
        $this->assertSame('3', $this->app->payments()->events()[0]['id']);
    }

    // ---------- settings ----------

    public function testPatchSettingsUpdatesAndAudits(): void
    {
        $this->owner();
        $r = $this->call('PATCH', '/api/admin/payments/settings', ['discountPercent' => 15, 'memberPriceAfterPaidMonths' => 3]);
        $this->assertSame(200, $r['status']);
        $this->assertSame(15, $r['json']['membership']['discountPercent']);
        $this->assertSame(3, $r['json']['membership']['memberPriceAfterPaidMonths']);
        $this->assertTrue($r['json']['onlinePayments']);
        $this->assertSame('15', $this->row("SELECT v FROM settings WHERE k = 'member_discount_percent'")['v']);
        $this->assertSame('3', $this->row("SELECT v FROM settings WHERE k = 'member_price_after_paid_months'")['v']);
        $a = $this->row("SELECT * FROM audit_log WHERE action = 'payments.settings'");
        $this->assertSame(['ok', 'Payment settings updated'], [$a['status'], $a['summary']]);
        $this->assertSame(['keys' => ['discountPercent', 'memberPriceAfterPaidMonths']], json_decode($a['args_json'], true));
        $this->assertSame(15, $this->call('GET', '/api/payments/config')['json']['membership']['discountPercent']);
        // one key alone leaves the other as it was
        $this->call('PATCH', '/api/admin/payments/settings', ['discountPercent' => 0]);
        $this->assertSame(3, $this->call('GET', '/api/payments/config')['json']['membership']['memberPriceAfterPaidMonths']);
    }

    public function testSettingsBoundariesAndValidation(): void
    {
        $this->owner();
        $patch = fn (array $b): array => $this->call('PATCH', '/api/admin/payments/settings', $b);
        $this->assertSame(200, $patch(['discountPercent' => 0])['status']);
        $this->assertSame(200, $patch(['discountPercent' => 50])['status']);
        $this->assertSame(200, $patch(['memberPriceAfterPaidMonths' => 1])['status']);
        $this->assertSame(200, $patch(['memberPriceAfterPaidMonths' => 12])['status']);
        $before = $this->app->db()->all('SELECT * FROM settings ORDER BY k');
        foreach ([
            ['discountPercent' => -1], ['discountPercent' => 51], ['discountPercent' => 10.5], ['discountPercent' => '10'], ['discountPercent' => null], ['discountPercent' => true], ['discountPercent' => [10]],
            ['memberPriceAfterPaidMonths' => 0], ['memberPriceAfterPaidMonths' => 13], ['memberPriceAfterPaidMonths' => '2'],
            ['unknown' => 1], ['discountPercent' => 10, 'bogus' => 1], ['membershipPriceZar' => 1], ['discountPercent' => 5, 'memberPriceAfterPaidMonths' => 99],
        ] as $bad) {
            $r = $patch($bad);
            $this->assertSame(422, $r['status'], json_encode($bad));
        }
        $this->assertSame($before, $this->app->db()->all('SELECT * FROM settings ORDER BY k'), 'a refused patch changes nothing, not even a valid half of it');
        $this->assertSame(422, $patch([])['status']);
        $this->assertSame('Nothing to update', $patch([])['json']['error']['message']);
        $this->assertSame('discountPercent must be a whole number between 0 and 50', $patch(['discountPercent' => 51])['json']['error']['message']);
        $this->assertSame('memberPriceAfterPaidMonths must be a whole number between 1 and 12', $patch(['memberPriceAfterPaidMonths' => 0])['json']['error']['message']);
        $this->assertSame('Unknown setting: unknown', $patch(['unknown' => 1])['json']['error']['message']);
        $this->assertSame(0, $this->n('audit_log', "action = 'payments.settings' AND status <> 'ok'"));
    }

    public function testSettingsFallBackToDemoDefaultsWhenRowsAreMissingOrBroken(): void
    {
        $s = $this->app->paymentSettings();
        $this->assertSame([10, 1], [$s->discountPercent(), $s->afterPaidMonths()]);
        $this->app->db()->run("DELETE FROM settings WHERE k IN ('member_discount_percent', 'member_price_after_paid_months')");
        $this->assertSame([10, 1], [$s->discountPercent(), $s->afterPaidMonths()]);
        foreach (['abc', '-5', '51', '', '1e1', '10.5', '1000'] as $v) {
            $this->app->db()->run("INSERT OR REPLACE INTO settings (k, v, updated_at) VALUES ('member_discount_percent', ?, '2026-11-08 08:00:00')", [$v]);
            $this->assertSame(10, $s->discountPercent(), $v);
        }
        foreach (['0', '12', '1', '13'] as $v) {
            $this->app->db()->run("INSERT OR REPLACE INTO settings (k, v, updated_at) VALUES ('member_price_after_paid_months', ?, '2026-11-08 08:00:00')", [$v]);
        }
        $this->assertSame(1, $s->afterPaidMonths());
        $this->app->db()->run("INSERT OR REPLACE INTO settings (k, v, updated_at) VALUES ('member_price_after_paid_months', '12', '2026-11-08 08:00:00')");
        $this->assertSame(12, $s->afterPaidMonths());
        $this->app->db()->run("INSERT OR REPLACE INTO settings (k, v, updated_at) VALUES ('member_discount_percent', '50', '2026-11-08 08:00:00')");
        $this->assertSame(50, $s->discountPercent());
        $this->app->db()->run("INSERT OR REPLACE INTO settings (k, v, updated_at) VALUES ('member_discount_percent', '0', '2026-11-08 08:00:00')");
        $this->assertSame(0, $s->discountPercent());
    }

    public function testSettingsCreateTheRowsIfTheyWereDeleted(): void
    {
        $this->app->db()->run("DELETE FROM settings WHERE k = 'member_discount_percent'");
        $this->app->payments()->updateSettings(['discountPercent' => 20]);
        $this->assertSame('20', $this->row("SELECT v FROM settings WHERE k = 'member_discount_percent'")['v']);
        $this->assertSame(1, $this->n('settings', "k = 'member_discount_percent'"));
    }

    public function testMigrationSeedsTheDemoDefaults(): void
    {
        $this->assertSame('10', $this->row("SELECT v FROM settings WHERE k = 'member_discount_percent'")['v']);
        $this->assertSame('1', $this->row("SELECT v FROM settings WHERE k = 'member_price_after_paid_months'")['v']);
    }

    // ---------- reconcile (cron) ----------

    public function testReconcileVerifiesCheckoutsOlderThanTenMinutes(): void
    {
        $ref = $this->startPack();
        $this->provider($ref, 250000);
        $this->advance('+10 minutes'); // exactly 10: not yet
        $out = $this->app->payments()->reconcile();
        $this->assertSame(0, $out['verified']);
        $this->assertSame(0, $this->balance());
        $this->advance('+1 second');
        $out = $this->app->payments()->reconcile();
        $this->assertSame(['verified' => 1, 'applied' => 1], array_intersect_key($out, ['verified' => 1, 'applied' => 1]));
        $this->assertSame(5, $this->balance());
        $this->assertSame('cron:' . $ref, $this->row('SELECT event_key FROM payment_events')['event_key']);
        $this->assertSame('cron.verify', $this->row('SELECT type FROM payment_events')['type']);
        $this->assertSame(0, $this->app->payments()->reconcile()['verified'], 'a closed checkout is not looked at again');
    }

    public function testReconcileAbandonsAfter24HoursAndCountsErrors(): void
    {
        $ref = $this->startPack();
        // never reached the payment page: the provider says 404
        $this->advance('+23 hours');
        $out = $this->app->payments()->reconcile();
        $this->assertSame([0, 0, 0], [$out['verified'], $out['abandoned'], $out['errors']]);
        $this->assertSame('pending', $this->row('SELECT status FROM payment_checkouts')['status']);
        $this->advance('+1 hour');
        $this->advance('+1 minute');
        $out = $this->app->payments()->reconcile();
        $this->assertSame(1, $out['abandoned']);
        $this->assertSame('abandoned', $this->row('SELECT status FROM payment_checkouts')['status']);
        // an abandoned checkout that is paid later is still honoured by the webhook
        $this->provider($ref, 250000);
        $this->event('charge.success', ['id' => 1, 'reference' => $ref]);
        $this->assertSame(5, $this->balance());
    }

    public function testReconcileKeepsPendingOnProviderErrorsAndOngoingStatus(): void
    {
        $ref = $this->startPack();
        $this->advance('+11 minutes');
        $this->fake->down = true;
        $out = $this->app->payments()->reconcile();
        $this->assertSame([0, 1, 0], [$out['verified'], $out['errors'], $out['abandoned']]);
        $this->advance('+2 days');
        $out = $this->app->payments()->reconcile();
        $this->assertSame(['errors' => 1, 'abandoned' => 0], ['errors' => $out['errors'], 'abandoned' => $out['abandoned']], 'an outage is not a reason to give up on a payment');
        $this->fake->down = false;
        $this->provider($ref, 250000, ['status' => 'ongoing']);
        $out = $this->app->payments()->reconcile();
        $this->assertSame(1, $out['abandoned'], 'still not paid after a day: closed');
        $this->assertSame(0, $this->balance());
    }

    public function testReconcileRecordsRejectedAndFailedPayments(): void
    {
        $a = $this->startPack('single');
        $b = $this->startPack('ten');
        $this->provider($a, 1);
        $this->provider($b, 450000, ['status' => 'failed']);
        $this->advance('+15 minutes');
        $out = $this->app->payments()->reconcile();
        $this->assertSame([2, 0], [$out['verified'], $out['applied']]);
        $this->assertSame(['failed', 'failed'], array_column($this->app->db()->all('SELECT status FROM payment_checkouts ORDER BY reference'), 'status'));
        $this->assertSame(2, $this->n('payment_events', "outcome = 'rejected'"));
    }

    public function testReconcileSkipsTheProviderWhenThereIsNoUsableKey(): void
    {
        $this->startPack();
        $app = \StretchEffect\App::fromConfig(CoreTestKit::config(['paystack' => ['enabled' => true, 'secret_key' => '']]), ['db' => $this->app->db(), 'paystack_transport' => $this->fake, 'now' => '2026-11-09T08:00:00Z']);
        $calls = count($this->fake->calls);
        $out = $app->payments()->reconcile();
        $this->assertSame(0, $out['verified']);
        $this->assertCount($calls, $this->fake->calls);
        $this->assertSame(['lapsed', 'verified', 'applied', 'abandoned', 'errors', 'differences', 'truncated'], array_keys($out));
    }

    public function testReconcileLogsAMemberWhoRenewsHereButNotAtTheProvider(): void
    {
        $this->becomeMember();
        $log = tempnam(sys_get_temp_dir(), 'pay-log-');
        \StretchEffect\Support\Log::$path = $log;
        $this->fake->subscriptions['SUB_one'] = ['status' => 'active'];
        $this->assertSame(0, $this->app->payments()->reconcile()['differences']);
        $this->fake->subscriptions['SUB_one'] = ['status' => 'non-renewing'];
        $out = $this->app->payments()->reconcile();
        $this->assertSame(1, $out['differences']);
        $this->assertStringContainsString('Paystack reconcile: member ' . $this->client['id'] . ' renews here but the subscription is non-renewing', (string) file_get_contents($log));
        $this->assertSame('active', $this->call('GET', '/api/me/membership')['json']['status'], 'logged, not changed');
        unset($this->fake->subscriptions['SUB_one']);
        $this->assertSame(1, $this->app->payments()->reconcile()['errors']);
        // a cancelled member is not compared
        $this->app->db()->run("UPDATE memberships SET renews = 0, status = 'cancelled'");
        $this->fake->subscriptions['SUB_one'] = ['status' => 'non-renewing'];
        $this->assertSame(0, $this->app->payments()->reconcile()['differences']);
        \StretchEffect\Support\Log::$path = sys_get_temp_dir() . '/stretch-effect-test-error.log';
        @unlink($log);
    }

    public function testCronEndpointStaysFineWhenReconcileFails(): void
    {
        $this->becomeMember();
        $this->fake->down = true;
        $this->advance('+1 day');
        $r = $this->call('POST', '/api/cron/sync', null, [], );
        $this->assertSame(403, $r['status'], 'no cron token: unchanged behaviour');
        $r = CoreTestKit::call($this->app, 'POST', '/api/cron/sync', null, [], false, ['X-Cron-Token' => 'cron-secret-token-0123456789-abcdefghij']);
        $this->assertSame(200, $r['status']);
        $this->assertTrue($r['json']['ok']);
        $this->assertArrayHasKey('payments', $r['json']);
        $this->assertArrayHasKey('cleaned', $r['json']);
    }

    // ---------- the provider client ----------

    private function client_(?FakePaystackTransport $t = null): PaystackClient
    {
        return new PaystackClient($t ?? $this->fake, 'sk_test_clientKey');
    }

    public function testClientCallsTheDocumentedEndpoints(): void
    {
        $this->fake->transactions['a/b c'] = ['status' => 'success'];
        $this->fake->subscriptions['SUB x'] = ['status' => 'active'];
        $c = $this->client_();
        $this->assertSame(['status' => 'success'], $c->verify('a/b c'));
        $this->assertSame(['status' => 'active'], $c->fetchSubscription('SUB x'));
        $this->assertSame('https://paystack.test/manage/sub1', $c->manageLink('SUB x'));
        $c->disableSubscription('SUB x', 'tok');
        $c->sendManageEmail('SUB x');
        $d = $c->initialize(['reference' => 'r1', 'amount' => 100, 'quote' => '"é/"']);
        $this->assertSame('https://checkout.paystack.test/r1', $d['authorization_url']);
        $urls = array_map(fn (array $x): string => $x['method'] . ' ' . $x['url'], $this->fake->calls);
        $this->assertSame([
            'GET https://api.paystack.co/transaction/verify/a%2Fb%20c',
            'GET https://api.paystack.co/subscription/SUB%20x',
            'GET https://api.paystack.co/subscription/SUB%20x/manage/link',
            'POST https://api.paystack.co/subscription/disable',
            'POST https://api.paystack.co/subscription/SUB%20x/manage/email',
            'POST https://api.paystack.co/transaction/initialize',
        ], $urls);
        foreach ($this->fake->calls as $call) {
            $this->assertSame('Bearer sk_test_clientKey', $call['headers']['Authorization']);
            $this->assertSame('application/json', $call['headers']['Accept']);
        }
        $this->assertArrayNotHasKey('Content-Type', $this->fake->calls[0]['headers']);
        $this->assertNull($this->fake->calls[0]['body']);
        $this->assertSame('application/json', $this->fake->calls[3]['headers']['Content-Type']);
        $this->assertSame('{"code":"SUB x","token":"tok"}', $this->fake->calls[3]['body']);
        $this->assertSame('{}', $this->fake->calls[4]['body'], 'an empty JSON object, not []');
        $this->assertSame('{"reference":"r1","amount":100,"quote":"\"é/\""}', $this->fake->calls[5]['body'], 'unicode and slashes are not escaped');
    }

    public function testClientErrorsNeverCarryTheProviderBody(): void
    {
        $c = $this->client_();
        foreach ([fn () => $c->verify('missing'), fn () => $c->fetchSubscription('missing')] as $call) {
            try {
                $call();
                $this->fail('expected an exception');
            } catch (PaystackException $e) {
                $this->assertSame(404, $e->httpStatus);
                $this->assertSame('Paystack answered with HTTP 404', $e->getMessage());
                $this->assertStringNotContainsString('secret provider detail', $e->getMessage());
            }
        }
        $this->fake->down = true;
        try {
            $c->verify('x');
            $this->fail('expected an exception');
        } catch (PaystackException $e) {
            $this->assertSame(0, $e->httpStatus);
            $this->assertSame('Paystack could not be reached', $e->getMessage());
            $this->assertStringNotContainsString('refused', $e->getMessage());
        }
    }

    public function testClientRefusesAnAnswerThatIsNotAnApiSuccess(): void
    {
        $mk = function (int $status, string $body): PaystackClient {
            return new PaystackClient(new class ($status, $body) implements \StretchEffect\Google\HttpTransport {
                public function __construct(private int $s, private string $b)
                {
                }

                public function request(string $method, string $url, array $headers = [], ?string $body = null): array
                {
                    return ['status' => $this->s, 'body' => $this->b];
                }
            }, 'sk_test_k');
        };
        foreach ([[200, '{"status":false,"data":{}}'], [200, '{"data":{}}'], [200, 'not json'], [200, '[]'], [200, '{"status":"true"}'], [500, '{"status":true,"data":{}}'], [199, '{"status":true}'], [300, '{"status":true}'], [404, '{"status":true}']] as [$s, $b]) {
            try {
                $mk($s, $b)->verify('r');
                $this->fail("accepted $s $b");
            } catch (PaystackException $e) {
                $this->assertSame($s, $e->httpStatus);
            }
        }
        $this->assertSame([], $mk(200, '{"status":true}')->verify('r'));
        $this->assertSame([], $mk(200, '{"status":true,"data":"x"}')->verify('r'));
        $this->assertSame(['a' => 1], $mk(299, '{"status":true,"data":{"a":1}}')->verify('r'));
        $this->assertSame(['a' => 1], $mk(200, '{"status":true,"data":{"a":1}}')->verify('r'));
        foreach (['{"status":true,"data":{}}', '{"status":true,"data":{"link":5}}', '{"status":true,"data":{"link":"http://x"}}'] as $body) {
            try {
                $mk(200, $body)->manageLink('S');
                $this->fail('accepted link body ' . $body);
            } catch (PaystackException $e) {
                $this->assertSame('Paystack gave no card-update link', $e->getMessage());
            }
        }
    }

    public function testInitializeAnswerMustBeAnHttpsPageForOurReference(): void
    {
        $bad = new class implements \StretchEffect\Google\HttpTransport {
            public string $url = 'http://insecure';
            public string $ref = '';

            public function request(string $method, string $url, array $headers = [], ?string $body = null): array
            {
                $in = json_decode((string) $body, true);
                return ['status' => 200, 'body' => json_encode(['status' => true, 'data' => ['authorization_url' => $this->url, 'reference' => $this->ref ?: $in['reference']]])];
            }
        };
        $this->app = CoreTestKit::app($this->config(), ['paystack_transport' => $bad]);
        $this->client = CoreTestKit::client($this->app);
        CoreTestKit::loginClient($this->app, $this->client);
        $this->assertSame(500, $this->call('POST', '/api/me/packs/checkout', ['packageId' => 'five'])['status']);
        $bad->url = 'https://ok.example/pay';
        $bad->ref = 'someone_elses';
        $this->assertSame(500, $this->call('POST', '/api/me/packs/checkout', ['packageId' => 'five'])['status']);
        $bad->ref = '';
        $r = $this->call('POST', '/api/me/packs/checkout', ['packageId' => 'five']);
        $this->assertSame('https://ok.example/pay', $r['json']['checkoutUrl']);
    }
}
