<?php

declare(strict_types=1);

namespace Netzhirsch\ContaoMcpBundle\Tests\Unit\License;

use Netzhirsch\ContaoMcpBundle\Backend\McpServerConfigStorage;
use Netzhirsch\ContaoMcpBundle\License\LicenseStore;
use Netzhirsch\ContaoMcpBundle\License\RenewalClient;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The server's last refusal, kept for the status page.
 *
 * sonoxo.com was told "your subscription keeps running, Netzhirsch moves it"
 * for a subscription that had run out a week before — the token for the old
 * domain looked the same either way. What the server said is what tells the
 * two apart, and an unpaid invoice apart from a canceled subscription.
 */
#[CoversClass(RenewalClient::class)]
#[CoversClass(LicenseStore::class)]
final class RenewalClientRefusalTest extends TestCase
{
    public function testAnInactiveSubscriptionIsKeptWithItsStatus(): void
    {
        [$client, $store] = $this->client([[402, ['error' => 'subscription_inactive', 'message' => 'x', 'subscription_status' => 'canceled']]]);

        $result = $client->renew(force: true);

        self::assertSame('canceled', $result['subscription_status'] ?? null);
        self::assertSame(['error' => 'subscription_inactive', 'status' => 'canceled'], $store->getLastRenewRefusal());
    }

    public function testAnOlderServerWithoutTheStatusStillRecordsTheError(): void
    {
        [$client, $store] = $this->client([[402, ['error' => 'subscription_inactive', 'message' => 'x']]]);

        $client->renew(force: true);

        self::assertSame(['error' => 'subscription_inactive', 'status' => ''], $store->getLastRenewRefusal());
    }

    public function testASuccessfulRenewalClearsIt(): void
    {
        [$client, $store] = $this->client([
            [404, ['error' => 'unknown_license']],
            [200, ['token' => 'x']],
        ]);

        $client->renew(force: true);
        self::assertSame('unknown_license', $store->getLastRenewRefusal()['error'], 'precondition');

        $client->renew(force: true);
        self::assertSame(['error' => '', 'status' => ''], $store->getLastRenewRefusal());
    }

    /**
     * A connection failure says nothing about the licence. Wiping the verdict
     * on a timeout would turn "canceled" back into the move advice.
     */
    public function testAConnectionFailureLeavesTheLastVerdict(): void
    {
        [$client, $store] = $this->client([
            [402, ['error' => 'subscription_inactive', 'subscription_status' => 'past_due']],
            new \RuntimeException('timeout'),
        ]);

        $client->renew(force: true);
        self::assertSame('unreachable', $client->renew(force: true)['error'] ?? null);

        self::assertSame(['error' => 'subscription_inactive', 'status' => 'past_due'], $store->getLastRenewRefusal());
    }

    public function testOnlyCodesAreStored(): void
    {
        [$client, $store] = $this->client([[402, ['error' => '<script>', 'subscription_status' => ['canceled']]]]);

        $client->renew(force: true);

        self::assertSame(['error' => '', 'status' => ''], $store->getLastRenewRefusal());
    }

    /**
     * @param list<array{int, array<string, mixed>}|\Throwable> $answers
     *
     * @return array{RenewalClient, LicenseStore}
     */
    private function client(array $answers): array
    {
        $queue = [];
        foreach ($answers as $answer) {
            $queue[] = $answer instanceof \Throwable
                ? static fn () => throw $answer
                : new MockResponse((string) json_encode($answer[1]), ['http_code' => $answer[0], 'response_headers' => ['content-type' => 'application/json']]);
        }

        $projectDir = sys_get_temp_dir().'/mcp-rr-'.bin2hex(random_bytes(5));
        mkdir($projectDir.'/var/mcp', 0o777, true);
        file_put_contents($projectDir.'/var/mcp/config.json', (string) json_encode(['license_server_url' => 'https://license.example', 'auth_mode' => 'none', 'backend_url' => 'https://www.kunde.de']));

        $store = new LicenseStore($projectDir);
        $store->setToken('x.y');

        return [
            new RenewalClient(new MockHttpClient($queue), $store, new McpServerConfigStorage($projectDir), new RequestStack(), new NullLogger()),
            $store,
        ];
    }
}
