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
 * How often the cron may ask the license server.
 *
 * Six hours is gentle and enough while the token fits the domain. After a site
 * went live under its final address it is not: the token names the old domain,
 * the gate refuses it, and the licence Netzhirsch moved to the new domain sat
 * on the server for up to six hours (sonoxo.com).
 */
#[CoversClass(RenewalClient::class)]
final class RenewalClientThrottleTest extends TestCase
{
    public function testWaitsSixHoursWhileTheTokenFitsTheDomain(): void
    {
        [$client, $http] = $this->client(tokenDomain: 'kunde.de', backendUrl: 'https://www.kunde.de', lastAttemptAgo: 2 * 3600);

        self::assertSame('throttled', $client->renew()['error'] ?? null);
        self::assertSame(0, $http->getRequestsCount());
    }

    public function testAMovedSiteAsksAgainWithinTheHour(): void
    {
        [$client, $http] = $this->client(tokenDomain: 'neue-website.kunde.de', backendUrl: 'https://www.kunde.de', lastAttemptAgo: 50 * 60);

        self::assertTrue($client->renew()['ok']);
        self::assertSame(1, $http->getRequestsCount());
    }

    public function testAMovedSiteStillWaitsBetweenAttempts(): void
    {
        [$client, $http] = $this->client(tokenDomain: 'neue-website.kunde.de', backendUrl: 'https://www.kunde.de', lastAttemptAgo: 10 * 60);

        self::assertSame('throttled', $client->renew()['error'] ?? null);
        self::assertSame(0, $http->getRequestsCount());
    }

    /**
     * In CLI/cron without a backend_url there is no domain to compare with —
     * the token's own domain is what gets renewed, so nothing has moved.
     */
    public function testWithoutAKnownDomainTheNormalWindowApplies(): void
    {
        [$client, $http] = $this->client(tokenDomain: 'neue-website.kunde.de', backendUrl: '', lastAttemptAgo: 50 * 60);

        self::assertSame('throttled', $client->renew()['error'] ?? null);
        self::assertSame(0, $http->getRequestsCount());
    }

    /**
     * @return array{RenewalClient, MockHttpClient}
     */
    private function client(string $tokenDomain, string $backendUrl, int $lastAttemptAgo): array
    {
        $projectDir = sys_get_temp_dir().'/mcp-rt-'.bin2hex(random_bytes(5));
        mkdir($projectDir.'/var/mcp', 0o777, true);
        file_put_contents(
            $projectDir.'/var/mcp/config.json',
            (string) json_encode(['license_server_url' => 'https://license.example', 'auth_mode' => 'none', 'backend_url' => $backendUrl]),
        );

        $store = new LicenseStore($projectDir);
        $payload = rtrim(strtr(base64_encode((string) json_encode(['product' => 'netzhirsch/contao-mcp-bundle', 'domain' => $tokenDomain])), '+/', '-_'), '=');
        $store->setToken($payload.'.signature');
        $store->setLastRenewAt(time() - $lastAttemptAgo);

        $http = new MockHttpClient([
            new MockResponse((string) json_encode(['token' => 'x']), ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']]),
        ]);

        return [
            new RenewalClient($http, $store, new McpServerConfigStorage($projectDir), new RequestStack(), new NullLogger()),
            $http,
        ];
    }
}
