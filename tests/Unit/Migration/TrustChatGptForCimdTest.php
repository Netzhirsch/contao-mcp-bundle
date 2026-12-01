<?php

declare(strict_types=1);

namespace Netzhirsch\ContaoMcpBundle\Tests\Unit\Migration;

use Netzhirsch\ContaoMcpBundle\Backend\McpServerConfigStorage;
use Netzhirsch\ContaoMcpBundle\Migration\Version141\TrustChatGptForCimd;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * chatgpt.com joins the trusted CIMD hosts of an installation that still has
 * the old default — and of no other. A list somebody changed is a trust
 * decision, and so is removing chatgpt.com again after this ran.
 */
#[CoversClass(TrustChatGptForCimd::class)]
final class TrustChatGptForCimdTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir().\DIRECTORY_SEPARATOR.'nh_cimd_mig_'.bin2hex(random_bytes(6));
        mkdir($this->dir(), 0o775, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir().\DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir());
        @rmdir($this->projectDir.\DIRECTORY_SEPARATOR.'var');
        @rmdir($this->projectDir);
    }

    public function testAddsChatGptToTheOldDefaultAndRunsOnce(): void
    {
        $this->writeConfig(['auth_mode' => 'oauth', 'backend_url' => 'https://example.org', 'cimd_trusted_hosts' => ['claude.ai', 'claude.com']]);
        $migration = $this->migration();

        self::assertTrue($migration->shouldRun());
        self::assertTrue($migration->run()->isSuccessful());

        $config = $this->storage()->load();
        self::assertSame(['claude.ai', 'claude.com', 'chatgpt.com'], $config['cimd_trusted_hosts']);
        self::assertSame('https://example.org', $config['backend_url'], 'the rest of the configuration stays');
        self::assertFalse($migration->shouldRun());
    }

    public function testDoesNotPutChatGptBackAfterTheOperatorRemovedIt(): void
    {
        $this->writeConfig(['cimd_trusted_hosts' => ['claude.ai', 'claude.com']]);
        $this->migration()->run();

        $this->writeConfig(['cimd_trusted_hosts' => ['claude.com', 'claude.ai']]);

        self::assertFalse($this->migration()->shouldRun());
    }

    public function testLeavesAChangedListAlone(): void
    {
        $this->writeConfig(['cimd_trusted_hosts' => ['claude.ai']]);
        self::assertFalse($this->migration()->shouldRun());

        $this->writeConfig(['cimd_trusted_hosts' => ['claude.ai', 'claude.com', 'example.org']]);
        self::assertFalse($this->migration()->shouldRun());

        $this->writeConfig(['cimd_trusted_hosts' => []]);
        self::assertFalse($this->migration()->shouldRun(), '"trust nobody" is a decision too');
    }

    public function testHasNothingToDoWithoutAConfiguration(): void
    {
        self::assertFalse($this->migration()->shouldRun());
        self::assertContains('chatgpt.com', $this->storage()->load()['cimd_trusted_hosts']);
    }

    private function migration(): TrustChatGptForCimd
    {
        return new TrustChatGptForCimd($this->storage(), $this->projectDir);
    }

    private function storage(): McpServerConfigStorage
    {
        return new McpServerConfigStorage($this->projectDir);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function writeConfig(array $config): void
    {
        file_put_contents($this->dir().\DIRECTORY_SEPARATOR.'config.json', json_encode($config) ?: '{}');
    }

    private function dir(): string
    {
        return $this->projectDir.\DIRECTORY_SEPARATOR.'var'.\DIRECTORY_SEPARATOR.'mcp';
    }
}
