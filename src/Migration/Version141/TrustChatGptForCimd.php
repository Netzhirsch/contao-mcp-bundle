<?php

declare(strict_types=1);

namespace Netzhirsch\ContaoMcpBundle\Migration\Version141;

use Contao\CoreBundle\Migration\AbstractMigration;
use Contao\CoreBundle\Migration\MigrationResult;
use Netzhirsch\ContaoMcpBundle\Backend\McpServerConfigStorage;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Adds chatgpt.com to the CIMD trusted hosts of an installation that still
 * carries the old default list, claude.ai and claude.com, and nothing else.
 *
 * ChatGPT identifies through its own Client ID Metadata Document as soon as a
 * server offers CIMD, even with DCR chosen in the connector. On the old
 * default every new ChatGPT connection ended in `invalid_client`
 * (sailorama-segelreisen.at, 2026-12-01). New installations get chatgpt.com
 * from {@see McpServerConfigStorage::defaults()}; a saved configuration keeps
 * its own list, which is why this exists.
 *
 * A list the operator changed — a host added, one removed — is left alone:
 * that is a trust decision someone made. So is the old default once this ran:
 * the marker file keeps an operator who removes chatgpt.com again from having
 * it put back by the next database update.
 */
final class TrustChatGptForCimd extends AbstractMigration
{
    private const OLD_DEFAULT = ['claude.ai', 'claude.com'];

    private const HOST = 'chatgpt.com';

    public function __construct(
        private readonly McpServerConfigStorage $configStorage,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    public function getName(): string
    {
        return 'Contao MCP: trust chatgpt.com for Client ID Metadata Documents (1.41.3)';
    }

    public function shouldRun(): bool
    {
        if (is_file($this->markerFile())) {
            return false;
        }

        $config = $this->configStorage->load();

        // Not configured yet, or a file the storage refuses to read: the
        // defaults apply, and they already carry chatgpt.com.
        if (isset($config['config_state'])) {
            return false;
        }

        $hosts = $config['cimd_trusted_hosts'];
        sort($hosts);

        return $hosts === self::OLD_DEFAULT;
    }

    public function run(): MigrationResult
    {
        $config = $this->configStorage->load();
        unset($config['config_state'], $config['config_error']);

        $config['cimd_trusted_hosts'][] = self::HOST;

        $result = $this->configStorage->save($config);

        if (!$result['saved']) {
            return $this->createResult(false, sprintf(
                'Could not add %s to the trusted CIMD hosts: var/mcp/config.json was not saved (%s).',
                self::HOST,
                implode(', ', $result['errors']),
            ));
        }

        @file_put_contents($this->markerFile(), date(\DATE_ATOM)."\n");

        return $this->createResult(true, sprintf(
            'Added %s to the trusted CIMD hosts (cimd_trusted_hosts in var/mcp/config.json), so ChatGPT can connect without registering. Remove it there to undo; it will not be added again.',
            self::HOST,
        ));
    }

    private function markerFile(): string
    {
        return $this->projectDir.\DIRECTORY_SEPARATOR.'var'.\DIRECTORY_SEPARATOR.'mcp'.\DIRECTORY_SEPARATOR.'cimd-chatgpt.migrated';
    }
}
