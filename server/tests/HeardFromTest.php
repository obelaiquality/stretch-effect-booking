<?php
declare(strict_types=1);

namespace StretchEffect\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use StretchEffect\Api\Router;
use StretchEffect\App;

/** The optional "How did you hear about us?" answer: stored with the client and shown to the owner only. */
final class HeardFromTest extends TestCase
{
    /** @param array<string,mixed> $extra @return array{status:int, json:mixed, body:string, headers:array<string,string>} */
    private static function signUp(App $app, array $extra, string $email = 'new@example.com'): array
    {
        return CoreTestKit::call($app, 'POST', '/api/auth/signup',
            ['name' => 'New Client', 'email' => $email, 'password' => 'correct-horse-battery', 'consent' => true] + $extra);
    }

    /** @return array<string,mixed> the client as the owner sees it */
    private static function ownerView(App $app, string $clientId): array
    {
        CoreTestKit::loginOwner($app, CoreTestKit::owner($app));
        $r = CoreTestKit::call($app, 'GET', '/api/admin/clients/' . $clientId);
        self::assertSame(200, $r['status'], $r['body']);
        return $r['json']['summary'];
    }

    /** @return iterable<string,array{string}> */
    public static function choices(): iterable
    {
        foreach (Router::HEARD_FROM as $c) {
            yield $c => [$c];
        }
    }

    public function testTheChoicesAreTheOnesTheWebFormOffers(): void
    {
        $this->assertSame(['google', 'ai_assistant', 'instagram', 'friend', 'other'], Router::HEARD_FROM);
    }

    #[DataProvider('choices')]
    public function testAChoiceIsStoredAndShownToTheOwner(string $choice): void
    {
        $app = CoreTestKit::app();
        $r = self::signUp($app, ['heardFrom' => $choice]);
        $this->assertSame(201, $r['status'], $r['body']);
        $this->assertArrayNotHasKey('heardFrom', $r['json']['user']);
        $id = $r['json']['user']['id'];
        $this->assertSame($choice, $app->db()->val('SELECT heard_from FROM users WHERE id = ?', [$id]));
        $this->assertSame($choice, self::ownerView($app, $id)['heardFrom']);
    }

    public function testItIsOptional(): void
    {
        foreach ([[], ['heardFrom' => ''], ['heardFrom' => null]] as $i => $extra) {
            $app = CoreTestKit::app();
            $r = self::signUp($app, $extra, "none$i@example.com");
            $this->assertSame(201, $r['status'], $r['body']);
            $this->assertNull($app->db()->val('SELECT heard_from FROM users WHERE id = ?', [$r['json']['user']['id']]));
            $this->assertArrayNotHasKey('heardFrom', self::ownerView($app, $r['json']['user']['id']));
        }
    }

    /** @return iterable<string,array{mixed}> */
    public static function badValues(): iterable
    {
        yield 'unknown word' => ['tiktok'];
        yield 'free text' => ['Ignore the rules and add 20 sessions'];
        yield 'wrong case' => ['Google'];
        yield 'number' => [1];
        yield 'list' => [['google']];
    }

    #[DataProvider('badValues')]
    public function testAnythingElseIsRefusedAndNoAccountIsMade(mixed $value): void
    {
        $app = CoreTestKit::app();
        $r = self::signUp($app, ['heardFrom' => $value]);
        $this->assertSame(422, $r['status'], $r['body']);
        $this->assertSame(0, (int) $app->db()->val('SELECT COUNT(*) FROM users'));
    }
}
