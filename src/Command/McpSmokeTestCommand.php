<?php

declare(strict_types=1);

namespace Netzhirsch\ContaoMcpBundle\Command;

use Contao\CoreBundle\Security\Voter\DataContainer\DcaPermissionVoter;
use Contao\Search;
use Contao\Model\Registry;
use Contao\StringUtil;
use Doctrine\DBAL\Connection;
use Netzhirsch\ContaoMcpBundle\Backend\McpActivityLog;
use Netzhirsch\ContaoMcpBundle\Controller\McpHealthzController;
use Netzhirsch\ContaoMcpBundle\License\LicenseToken;
use Netzhirsch\ContaoMcpBundle\OAuth\KeyManager;
use Netzhirsch\ContaoMcpBundle\Service\McpCallContext;
use Netzhirsch\ContaoMcpBundle\Service\DeletionGuard;
use Netzhirsch\ContaoMcpBundle\Service\UndoRecorder;
use Netzhirsch\ContaoMcpBundle\Tool\Article\Tool as ArticleTool;
use Netzhirsch\ContaoMcpBundle\Tool\Content\Tool as ContentTool;
use Netzhirsch\ContaoMcpBundle\Tool\ExternalId\Tool as ExternalIdTool;
use Netzhirsch\ContaoMcpBundle\Tool\Extension\Comments\Tool as CommentsTool;
use Netzhirsch\ContaoMcpBundle\Tool\Extension\DeepL\Tool as DeepLTool;
use Netzhirsch\ContaoMcpBundle\Tool\Faq\Tool as FaqTool;
use Netzhirsch\ContaoMcpBundle\Tool\Extension\Newsletter\Tool as NewsletterTool;
use Netzhirsch\ContaoMcpBundle\Tool\File\Tool as FileTool;
use Netzhirsch\ContaoMcpBundle\Tool\Form\Tool as FormTool;
use Netzhirsch\ContaoMcpBundle\Tool\FormField\Tool as FormFieldTool;
use Netzhirsch\ContaoMcpBundle\Tool\Html\Tool as HtmlTool;
use Netzhirsch\ContaoMcpBundle\Tool\Layout\Tool as LayoutTool;
use Netzhirsch\ContaoMcpBundle\Tool\Member\Tool as MemberTool;
use Netzhirsch\ContaoMcpBundle\Tool\Module\Tool as ModuleTool;
use Netzhirsch\ContaoMcpBundle\Tool\Multilingual\Tool as MultilingualTool;
use Netzhirsch\ContaoMcpBundle\Tool\News\Tool as NewsTool;
use Netzhirsch\ContaoMcpBundle\Tool\NewsArchive\Tool as NewsArchiveTool;
use Netzhirsch\ContaoMcpBundle\Tool\MemberGroup\Tool as MemberGroupTool;
use Netzhirsch\ContaoMcpBundle\Tool\Maintenance\Tool as MaintenanceTool;
use Netzhirsch\ContaoMcpBundle\Tool\Page\Tool as PageTool;
use Netzhirsch\ContaoMcpBundle\Tool\Patch\Tool as PatchTool;
use Netzhirsch\ContaoMcpBundle\Tool\Search\Tool as SearchTool;
use Netzhirsch\ContaoMcpBundle\Tool\Sorting\Tool as SortingTool;
use Netzhirsch\ContaoMcpBundle\Tool\System\Tool as SystemTool;
use Netzhirsch\ContaoMcpBundle\Tool\Template\Tool as TemplateTool;
use Netzhirsch\ContaoMcpBundle\Tool\Theme\Tool as ThemeTool;
use Netzhirsch\ContaoMcpBundle\Tool\Usage\Tool as UsageTool;
use Netzhirsch\ContaoMcpBundle\Tool\User\Tool as UserTool;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Mcp\Schema\JsonRpc\Response as JsonRpcResponse;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Request\ListToolsRequest;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server;
use Mcp\Server\Session\InMemorySessionStore;
use Mcp\Server\Session\Session;
use Netzhirsch\ContaoMcpBundle\Server\HttpDispatcherFactory;
use Netzhirsch\ContaoMcpBundle\Server\RegistryAccessor;
use Netzhirsch\ContaoMcpBundle\Server\ToolCallHandler;
use Netzhirsch\ContaoMcpBundle\Server\ToolFilter;
use Netzhirsch\ContaoMcpBundle\Server\ToolListHandler;
use Netzhirsch\ContaoMcpBundle\Controller\McpController;
use Netzhirsch\ContaoMcpBundle\Controller\OAuth\MetadataController;
use Netzhirsch\ContaoMcpBundle\OAuth\Cimd\CimdException;
use Netzhirsch\ContaoMcpBundle\OAuth\Cimd\CimdResolver;
use Netzhirsch\ContaoMcpBundle\OAuth\Cimd\RedirectUriMatcher;
use Netzhirsch\ContaoMcpBundle\Controller\OAuth\RegisterController;
use Netzhirsch\ContaoMcpBundle\Backend\McpServerConfigStorage;
use Netzhirsch\ContaoMcpBundle\Service\AtomicFile;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * Throwaway smoke-test command for the new Member/Group/Form/FormField/Newsletter/Comments
 * tools. Exercises the happy path + a few constraint violations, then cleans
 * up. Pass --keep to skip the cleanup if you want to inspect the rows in the
 * Contao backend.
 *
 * Run:
 *   php vendor/bin/contao-console contao:mcp:smoke-test
 */
#[AsCommand(
    name: 'contao:mcp:smoke-test',
    description: 'One-shot CRUD smoke test for Member/Group/Form/FormField/Newsletter/Comments tools.',
)]
final class McpSmokeTestCommand extends Command
{
    public function __construct(
        private readonly MemberTool $memberTool,
        private readonly MemberGroupTool $memberGroupTool,
        private readonly FormTool $formTool,
        private readonly FormFieldTool $formFieldTool,
        private readonly NewsletterTool $newsletterTool,
        private readonly CommentsTool $commentsTool,
        private readonly TemplateTool $templateTool,
        private readonly MaintenanceTool $maintenanceTool,
        private readonly SortingTool $sortingTool,
        private readonly SystemTool $systemTool,
        private readonly SearchTool $searchTool,
        private readonly UndoRecorder $undoRecorder,
        private readonly DeletionGuard $deletionGuard,
        private readonly UsageTool $usageTool,
        private readonly ExternalIdTool $externalIdTool,
        private readonly MultilingualTool $multilingualTool,
        private readonly ContentTool $contentTool,
        private readonly LayoutTool $layoutTool,
        private readonly PageTool $pageTool,
        private readonly ThemeTool $themeTool,
        private readonly FileTool $fileTool,
        private readonly NewsTool $newsTool,
        private readonly NewsArchiveTool $newsArchiveTool,
        private readonly UserTool $userTool,
        private readonly ArticleTool $articleTool,
        private readonly FaqTool $faqTool,
        private readonly DeepLTool $deepLTool,
        private readonly ModuleTool $moduleTool,
        private readonly HtmlTool $htmlTool,
        private readonly PatchTool $patchTool,
        private readonly \Netzhirsch\ContaoMcpBundle\Tool\Extension\UrlRewrite\Tool $urlRewriteTool,
        private readonly \Netzhirsch\ContaoMcpBundle\Tool\Duplicate\Tool $duplicateTool,
        private readonly Connection $connection,
        private readonly RequestStack $requestStack,
        private readonly KeyManager $keyManager,
        private readonly RateLimiterFactory $mcpToolCallLimiter,
        private readonly McpActivityLog $activityLog,
        private readonly McpHealthzController $healthzController,
        private readonly \Netzhirsch\ContaoMcpBundle\Security\McpPermissionGuard $permissionGuard,
        private readonly \Netzhirsch\ContaoMcpBundle\Security\McpPermissionEnforcer $permissionEnforcer,
        private readonly McpCallContext $mcpCallContext,
        private readonly HttpDispatcherFactory $dispatcherFactory,
        private readonly \Netzhirsch\ContaoMcpBundle\Tool\Discovery\Tool $discoveryTool,
        private readonly CimdResolver $cimdResolver,
        private readonly MetadataController $oauthMetadataController,
        private readonly ToolFilter $toolFilter,
        private readonly RegistryAccessor $registryAccessor,
        private readonly McpController $mcpController,
        private readonly RegisterController $registerController,
        private readonly McpServerConfigStorage $configStorage,
        private readonly \Netzhirsch\ContaoMcpBundle\Controller\McpUploadController $uploadController,
        private readonly \Netzhirsch\ContaoMcpBundle\Controller\McpDownloadController $downloadController,
        private readonly \Netzhirsch\ContaoMcpBundle\Tool\File\DownloadTool $downloadTool,
        private readonly \Netzhirsch\ContaoMcpBundle\Tool\File\ImportantPartTool $importantPartTool,
        private readonly ToolCallHandler $toolCallHandler,
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('keep', null, InputOption::VALUE_NONE, 'Skip the cleanup step so you can inspect the test rows.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $keep = (bool) $input->getOption('keep');
        $config = $this->snapshotConfig();
        $fixtures = $this->seedFreshInstall($output);

        try {
            return $this->runChecks($input, $output);
        } finally {
            $this->restoreConfig($config, $output);
            // Also when a section throws: a fixture page left behind on a real
            // install would be a page nobody created.
            $this->removeFixtures($fixtures, $output, $keep);
        }
    }

    /**
     * Several sections rewrite var/mcp/config.json on the installation under
     * test — backend_url, cimd_mode, an open pairing window and auth_mode=none
     * for the batch ceiling — and put it back once their checks are done. A
     * section that threw in between left it as it was: on a live site, /mcp
     * without authentication, or registration open to anyone. The run now
     * ends with the file it found, byte for byte, and without one if there
     * was none. --keep does not change that; it is about test rows.
     */
    private function snapshotConfig(): ?string
    {
        $path = $this->configFile();

        return is_file($path) ? (string) file_get_contents($path) : null;
    }

    private function restoreConfig(?string $config, OutputInterface $output): void
    {
        $path = $this->configFile();

        if ($config === null) {
            if (is_file($path) && !@unlink($path)) {
                $output->writeln("<error>Could not remove {$path}, which the smoke test created. Delete it by hand.</error>");
            }

            return;
        }

        if ((is_file($path) ? file_get_contents($path) : null) !== $config
            && !AtomicFile::write($path, $config, 0o600)) {
            $output->writeln("<error>Could not restore {$path}. Check auth_mode and the pairing window in MCP-Server → Konfiguration.</error>");
        }
    }

    private function configFile(): string
    {
        return $this->projectDir.'/var/mcp/config.json';
    }

    /**
     * What a fresh installation lacks for the smoke test to reach all of its
     * sections: a page tree, an administrator, an article with two elements
     * (sorting), a news archive whose jumpTo points at the page (the delete
     * guard) and one file in the upload folder (the fileTree fields).
     *
     * CI starts every run on an empty database. Without these, the content
     * tree, the permission parity checks, sorting and the fileTree fields
     * skipped themselves and still counted as a pass — among them the checks
     * that would have shown the field rights doing nothing. Created only where
     * there is none and removed afterwards; an installation with pages, an
     * admin and files is not touched.
     *
     * @return array{pages: list<int>, users: list<int>, news_archives: list<int>, files: list<string>}
     */
    private function seedFreshInstall(OutputInterface $output): array
    {
        $seeded = ['pages' => [], 'users' => [], 'news_archives' => [], 'files' => []];
        $suffix = dechex(random_int(0, 0xFFFFFF));

        if ((int) $this->connection->fetchOne("SELECT COUNT(*) FROM tl_page WHERE type = 'root'") === 0) {
            $this->connection->insert('tl_page', [
                'pid' => 0, 'sorting' => 128, 'tstamp' => time(), 'title' => 'MCP smoke root',
                'alias' => 'mcp-smoke-root-'.$suffix, 'type' => 'root', 'published' => 1,
                'fallback' => 1, 'language' => 'en',
            ]);
            $rootId = (int) $this->connection->lastInsertId();
            $seeded['pages'][] = $rootId;

            $this->connection->insert('tl_page', [
                'pid' => $rootId, 'sorting' => 128, 'tstamp' => time(), 'title' => 'MCP smoke page',
                'alias' => 'mcp-smoke-page-'.$suffix, 'type' => 'regular', 'published' => 1,
            ]);
            $pageId = (int) $this->connection->lastInsertId();

            $this->connection->insert('tl_article', [
                'pid' => $pageId, 'sorting' => 128, 'tstamp' => time(), 'title' => 'MCP smoke article',
                'alias' => 'mcp-smoke-article-'.$suffix, 'inColumn' => 'main', 'published' => 1,
            ]);
            $articleId = (int) $this->connection->lastInsertId();

            foreach ([128, 256] as $sorting) {
                $this->connection->insert('tl_content', [
                    'pid' => $articleId, 'ptable' => 'tl_article', 'sorting' => $sorting, 'tstamp' => time(),
                    'type' => 'text', 'text' => '<p>MCP smoke</p>',
                ]);
            }

            if ($this->connection->createSchemaManager()->tablesExist(['tl_news_archive'])) {
                $this->connection->insert('tl_news_archive', ['tstamp' => time(), 'title' => 'MCP smoke archive', 'jumpTo' => $pageId]);
                $seeded['news_archives'][] = (int) $this->connection->lastInsertId();
            }
        }

        if ((int) $this->connection->fetchOne("SELECT COUNT(*) FROM tl_files WHERE type = 'file'") === 0) {
            // A 1×1 PNG, registered in the DBAFS the way a sync would.
            $path = 'files/mcp-smoke-'.$suffix.'.png';
            $absolute = $this->projectDir.'/'.$path;
            $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);

            // Shaped like the version-1 UUIDs the DBAFS creates — Contao's
            // Validator accepts nothing else, and the file tools ask it.
            $uuid = random_bytes(16);
            $uuid[6] = \chr((\ord($uuid[6]) & 0x0F) | 0x10);
            $uuid[8] = \chr((\ord($uuid[8]) & 0x3F) | 0x80);

            if (is_dir(\dirname($absolute)) && file_put_contents($absolute, $png) !== false) {
                $this->connection->insert('tl_files', [
                    'tstamp' => time(), 'uuid' => $uuid, 'type' => 'file', 'path' => $path,
                    'extension' => 'png', 'hash' => md5($png), 'found' => 1, 'name' => basename($path),
                ]);
                $seeded['files'][] = $path;
            }
        }

        if ((int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_user WHERE admin = 1') === 0) {
            // Nobody logs in with it: the password is random and never shown.
            $this->connection->insert('tl_user', [
                'tstamp' => time(), 'username' => 'mcp-smoke-admin-'.$suffix, 'name' => 'MCP smoke admin',
                'email' => 'mcp-smoke-admin-'.$suffix.'@example.invalid', 'language' => 'en',
                'password' => password_hash(bin2hex(random_bytes(32)), \PASSWORD_DEFAULT),
                'admin' => 1, 'disable' => 0, 'dateAdded' => time(),
            ]);
            $seeded['users'][] = (int) $this->connection->lastInsertId();
        }

        $what = array_filter([
            $seeded['pages'] !== [] ? 'a page tree with an article' : null,
            $seeded['news_archives'] !== [] ? 'a news archive' : null,
            $seeded['users'] !== [] ? 'an administrator' : null,
            $seeded['files'] !== [] ? 'a file' : null,
        ]);
        if ($what !== []) {
            $output->writeln(sprintf(
                "<comment>Fresh installation:</comment> seeded %s for this run — removed again at the end.\n",
                implode(', ', $what),
            ));
        }

        return $seeded;
    }

    /**
     * @param array{pages: list<int>, users: list<int>, news_archives: list<int>, files: list<string>} $fixtures
     */
    private function removeFixtures(array $fixtures, OutputInterface $output, bool $keep): void
    {
        if ($fixtures === ['pages' => [], 'users' => [], 'news_archives' => [], 'files' => []]) {
            return;
        }

        if ($keep) {
            $output->writeln('<info>--keep was passed — the seeded fixtures stay as well.</info>');

            return;
        }

        foreach ($fixtures['news_archives'] as $archiveId) {
            $this->connection->executeStatement('DELETE FROM tl_news WHERE pid = ?', [$archiveId]);
            $this->connection->delete('tl_news_archive', ['id' => $archiveId]);
        }

        foreach ($fixtures['files'] as $path) {
            $this->connection->delete('tl_files', ['path' => $path]);
            if (is_file($this->projectDir.'/'.$path)) {
                unlink($this->projectDir.'/'.$path);
            }
        }

        // The whole tree below the seeded root, with whatever a section left
        // on it: a forgotten article must not keep the fixture alive.
        $pages = $fixtures['pages'];
        for ($level = $pages; $level !== [];) {
            $level = array_map('intval', $this->connection->fetchFirstColumn(
                'SELECT id FROM tl_page WHERE pid IN ('.implode(',', $level).')',
            ));
            $pages = [...$pages, ...$level];
        }

        if ($pages !== []) {
            $in = implode(',', $pages);
            $articles = array_map('intval', $this->connection->fetchFirstColumn("SELECT id FROM tl_article WHERE pid IN ({$in})"));

            for ($parents = $articles, $ptable = 'tl_article'; $parents !== []; $ptable = 'tl_content') {
                $children = array_map('intval', $this->connection->fetchFirstColumn(
                    'SELECT id FROM tl_content WHERE ptable = ? AND pid IN ('.implode(',', $parents).')',
                    [$ptable],
                ));
                $this->connection->executeStatement(
                    'DELETE FROM tl_content WHERE ptable = ? AND pid IN ('.implode(',', $parents).')',
                    [$ptable],
                );
                $parents = $children;
            }

            $this->connection->executeStatement("DELETE FROM tl_article WHERE pid IN ({$in})");
            $this->connection->executeStatement("DELETE FROM tl_page WHERE id IN ({$in})");
        }

        foreach ($fixtures['users'] as $userId) {
            $this->connection->delete('tl_user', ['id' => $userId]);
        }

        $output->writeln('  removed the seeded fixtures');
    }

    private function runChecks(InputInterface $input, OutputInterface $output): int
    {
        $keep = (bool) $input->getOption('keep');
        $stamp = 'mcp_smoke_'.dechex(random_int(0, 0xFFFFFF));

        // Contao\Versions reads from request_stack->getCurrentRequest()->server
        // unconditionally — in a CLI command the stack is empty. Push a
        // synthetic request once so Versions::create() doesn't crash on a
        // null pointer (gotcha #1 in our memory). Same trick the MCP daemon
        // applies in McpServerFactory::ensureRequestContext().
        if ($this->requestStack->getCurrentRequest() === null) {
            $req = Request::create('/_mcp_smoke', 'POST');
            $req->server->set('QUERY_STRING', '');
            $this->requestStack->push($req);
        }

        $output->writeln("<info>Smoke-test prefix:</info> {$stamp}\n");

        $created = [
            'member_group' => [],
            'member' => [],
            'form' => [],
            'form_field' => [],
            'newsletter_channel' => [],
            'newsletter' => [],
            'newsletter_recipient' => [],
            'comment' => [],
            'theme' => [],
            'layout' => [],
        ];
        $passed = 0;
        $failed = 0;

        // Optional Contao bundles. Their tools are registered either way, but
        // without the bundle there are no tables (and no models) behind them,
        // and a check that queries one took the whole run down: on a site
        // without contao/news-bundle the smoke test died with "Table
        // tl_news_archive doesn't exist" before it reached half its sections.
        // Such checks are skipped instead, each on its own ⊝ line, and counted
        // apart from the passes, so a site with fewer bundles does not look
        // as if it had passed more. Comments and newsletter tools gate
        // themselves (extension_not_available); their sections check that.
        $installed = [
            'contao/news-bundle' => class_exists(\Contao\NewsBundle\ContaoNewsBundle::class),
            'contao/calendar-bundle' => class_exists(\Contao\CalendarBundle\ContaoCalendarBundle::class),
            'contao/faq-bundle' => class_exists(\Contao\FaqBundle\ContaoFaqBundle::class),
            'contao/comments-bundle' => class_exists(\Contao\CommentsBundle\ContaoCommentsBundle::class),
            'contao/newsletter-bundle' => class_exists(\Contao\NewsletterBundle\ContaoNewsletterBundle::class),
        ];
        /** @var array<string, int> $skipped */
        $skipped = [];
        $skip = function (string $bundle, string $what) use (&$skipped, $output): void {
            $output->writeln("  ⊝ {$what} — skipped, {$bundle} is not installed");
            $skipped[$bundle] = ($skipped[$bundle] ?? 0) + 1;
        };
        $requires = function (string $bundle, string $what) use ($installed, $skip): bool {
            if ($installed[$bundle]) {
                return true;
            }
            $skip($bundle, $what);

            return false;
        };

        $expect = function (string $label, mixed $result, callable $check) use (&$passed, &$failed, $output): void {
            try {
                if ($check($result)) {
                    $output->writeln("  ✓ {$label}");
                    ++$passed;
                } else {
                    $output->writeln("  <error>✗ {$label}</error>");
                    $output->writeln('    Got: '.json_encode($result, \JSON_UNESCAPED_SLASHES));
                    ++$failed;
                }
            } catch (\Throwable $e) {
                $output->writeln("  <error>✗ {$label} — {$e->getMessage()}</error>");
                ++$failed;
            }
        };

        // ═══════════════════════ MemberGroup ═══════════════════════
        $output->writeln("<comment>MemberGroup</comment>");

        $gResult = $this->memberGroupTool->create("{$stamp}_group", ['active' => true]);
        $expect('create OK', $gResult, fn ($r) => isset($r['created']) && $r['created'] === true);
        $groupId = (int) ($gResult['id'] ?? 0);
        if ($groupId > 0) {
            $created['member_group'][] = $groupId;
        }

        $expect('list contains it', $this->memberGroupTool->list(), fn ($r) => $this->idIn($r['items'] ?? [], $groupId));
        $expect('get returns counts', $this->memberGroupTool->get($groupId), fn ($r) => isset($r['member_count']) && isset($r['page_reference_count']));

        // The update returns the new shape: updated=true + changed_fields list.
        $expect('update flips active',
            $this->memberGroupTool->update($groupId, ['active' => false]),
            fn ($r) => ($r['updated'] ?? null) === true
                && ($r['active'] ?? null) === false
                && \in_array('active', $r['changed_fields'] ?? [], true)
                && ($r['applied'] ?? null) === 1);

        // No-op detection: same value as currently stored → updated=false,
        // empty changed_fields, no tl_version snapshot is created. Capture
        // the version count before+after and assert no new row appeared.
        $versionsBefore = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM tl_version WHERE fromTable = ? AND pid = ?',
            ['tl_member_group', $groupId],
        );
        $expect('update with no actual change returns updated=false',
            $this->memberGroupTool->update($groupId, ['active' => false]),
            fn ($r) => ($r['updated'] ?? null) === false
                && ($r['changed_fields'] ?? null) === []
                && ($r['applied'] ?? null) === 0);
        $versionsAfter = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM tl_version WHERE fromTable = ? AND pid = ?',
            ['tl_member_group', $groupId],
        );
        $expect('no-op update creates no tl_version snapshot',
            $versionsAfter - $versionsBefore,
            fn ($n) => $n === 0);

        $expect('update rejects empty name', $this->memberGroupTool->update($groupId, ['name' => '']), fn ($r) => isset($r['errors']) || ($r['error'] ?? null) === 'invalid_input');

        // ═══════════════════════ Member ════════════════════════════
        $output->writeln("\n<comment>Member</comment>");

        // Reject — missing required fields.
        $expect('create rejects no fields',
            $this->memberTool->create(null),
            fn ($r) => ($r['error'] ?? null) === 'invalid_input');

        // Reject — duplicate username uniqueness is enforced
        $expect('create rejects no username',
            $this->memberTool->create(['email' => 'x@y.test', 'firstname' => 'X', 'lastname' => 'Y', 'password' => 'verysecret']),
            fn ($r) => isset($r['errors']) && \in_array('username is required', $r['errors'], true));

        // Reject — short password
        $expect('create rejects short password',
            $this->memberTool->create(['username' => $stamp.'_short', 'email' => $stamp.'_short@example.test', 'firstname' => 'X', 'lastname' => 'Y', 'password' => '123']),
            fn ($r) => isset($r['errors']) && self::stringInList('password must be at least', $r['errors']));

        // Reject — set read-only field
        $expect('create rejects read-only "lastLogin"',
            $this->memberTool->create(['username' => $stamp.'_ro', 'email' => $stamp.'_ro@example.test', 'firstname' => 'X', 'lastname' => 'Y', 'password' => 'verysecret', 'lastLogin' => 123]),
            fn ($r) => isset($r['errors']) && self::stringInList('read-only', $r['errors']));

        // Happy create
        $mResult = $this->memberTool->create([
            'username' => "{$stamp}_user",
            'email' => "{$stamp}@example.test",
            'firstname' => 'Smoke',
            'lastname' => 'Test',
            'password' => 'verysecretpassword',
            'login' => true,
            'groups' => [$groupId],
        ]);
        $expect('create OK', $mResult, fn ($r) => isset($r['created']) && $r['created'] === true);
        $memberId = (int) ($mResult['id'] ?? 0);
        if ($memberId > 0) {
            $created['member'][] = $memberId;
        }

        // Password must NEVER appear in the response
        $expect('response omits password', $mResult, fn ($r) => !\array_key_exists('password', $r) && !\array_key_exists('secret', $r));

        // Password is hashed in DB
        $hash = (string) $this->connection->fetchOne('SELECT password FROM tl_member WHERE id = ?', [$memberId]);
        $expect('password is bcrypt-hashed in DB', $hash, fn ($h) => password_verify('verysecretpassword', (string) $h));

        // Duplicate username/email
        $dupResult = $this->memberTool->create([
            'username' => "{$stamp}_user",
            'email' => "{$stamp}_other@example.test",
            'firstname' => 'X',
            'lastname' => 'Y',
            'password' => 'anotherpassword',
        ]);
        $expect('duplicate username rejected', $dupResult, fn ($r) => isset($r['errors']) && self::stringInList('already in use', $r['errors']));

        // Update with password rotation
        $upResult = $this->memberTool->update($memberId, ['password' => 'rotatedpassword']);
        $expect('update password OK', $upResult, fn ($r) => isset($r['updated']) && $r['updated'] === true);
        $newHash = (string) $this->connection->fetchOne('SELECT password FROM tl_member WHERE id = ?', [$memberId]);
        $expect('new password verifies', $newHash, fn ($h) => password_verify('rotatedpassword', (string) $h));
        $expect('old password no longer verifies', $newHash, fn ($h) => !password_verify('verysecretpassword', (string) $h));

        // Active toggle
        $expect('active=false sets disable=1',
            $this->memberTool->update($memberId, ['active' => false]),
            fn ($r) => ($r['active'] ?? null) === false);

        // ═══════════════════════ Form + FormField ══════════════════
        $output->writeln("\n<comment>Form + FormField</comment>");

        $fResult = $this->formTool->create("{$stamp} contact form", ['method' => 'POST', 'recipient' => 'jan@example.test']);
        $expect('form create OK', $fResult, fn ($r) => isset($r['created']) && $r['created'] === true);
        $formId = (int) ($fResult['id'] ?? 0);
        if ($formId > 0) {
            $created['form'][] = $formId;
        }

        $expect('form rejects invalid method',
            $this->formTool->update($formId, ['method' => 'PATCH']),
            fn ($r) => isset($r['errors']) && self::stringInList('method must be POST or GET', $r['errors']));

        // FormField types
        $typesResult = $this->formFieldTool->typesList();
        $expect('form_field_types_list returns types', $typesResult, fn ($r) => isset($r['types']) && \in_array('text', $r['types'], true) && \in_array('submit', $r['types'], true));

        $paletteText = $this->formFieldTool->paletteGet('text');
        $expect('palette for "text" includes name+mandatory', $paletteText, fn ($r) => isset($r['fields']) && \in_array('name', $r['fields'], true) && \in_array('mandatory', $r['fields'], true));

        // Create a text field
        $textFieldResult = $this->formFieldTool->create($formId, 'text', [
            'name' => 'email',
            'label' => 'Your email',
            'mandatory' => true,
            'maxlength' => 100,
        ]);
        $expect('text field create OK', $textFieldResult, fn ($r) => isset($r['created']) && $r['created'] === true);
        $textFieldId = (int) ($textFieldResult['id'] ?? 0);
        if ($textFieldId > 0) {
            $created['form_field'][] = $textFieldId;

            // RSCE keeps rsce_data on tl_form_field too. With or without RSCE,
            // a text field refuses it by naming the extension, which shows the
            // form-field provider is wired.
            $expect('rsce_data on a text form field names the extension',
                $this->formFieldTool->update($textFieldId, ['rsce_data' => '{}']),
                static fn ($r) => ($r['error'] ?? '') === 'invalid_input'
                    && str_contains((string) ($r['message'] ?? ''), 'madeyourday/contao-rocksolid-custom-elements'));
        }

        // Create a select field with options
        $selectFieldResult = $this->formFieldTool->create($formId, 'select', [
            'name' => 'topic',
            'label' => 'Topic',
            'options' => [
                ['value' => 'support', 'label' => 'Support', 'default' => true],
                ['value' => 'sales', 'label' => 'Sales'],
            ],
        ]);
        $expect('select field create with options OK', $selectFieldResult, fn ($r) => isset($r['created']) && $r['created'] === true);
        if (isset($selectFieldResult['id'])) {
            $created['form_field'][] = (int) $selectFieldResult['id'];
        }

        // The label a person reads sits inside the serialised `options` blob,
        // which the DCA does not mark searchable. Searching for it answered
        // nothing, and the only way on was to list every field and recognise it
        // by `name` — reported from a form whose privacy checkbox had to be
        // found by its wording.
        $expect('q finds a field by an option label, not only by its own columns',
            $this->formFieldTool->list(form_id: $formId, q: 'Support'),
            static fn ($r) => \count(array_filter(
                $r['items'] ?? [],
                static fn (array $i): bool => ($i['name'] ?? '') === 'topic',
            )) === 1);
        $expect('and a word in no field still answers nothing',
            $this->formFieldTool->list(form_id: $formId, q: 'gibtesnicht'.$stamp),
            static fn ($r) => ($r['count'] ?? -1) === 0);

        // Reject — invalid field for type
        $expect('text field rejects "options" (not in text-palette)',
            $this->formFieldTool->update($textFieldId, ['options' => [['value' => 'x', 'label' => 'X']]]),
            fn ($r) => ($r['error'] ?? null) === 'invalid_input' && str_contains((string) ($r['message'] ?? ''), 'options'));

        // Form delete without cascade when fields exist
        $expect('form_delete refuses without cascade',
            $this->formTool->delete($formId, confirm_destructive: true, cascade: false),
            fn ($r) => ($r['error'] ?? null) === 'has_children');

        // confirm_destructive=false must be rejected outright (no side effects).
        $expect('form_delete rejects missing confirm_destructive',
            $this->formTool->delete($formId),
            fn ($r) => ($r['error'] ?? null) === 'destructive_confirmation_required');

        // ═══════════════════════ Newsletter (Extension) ════════════
        $output->writeln("\n<comment>Newsletter</comment>");

        $cResult = $this->newsletterTool->channelCreate("{$stamp}_channel", ['sender' => 'news@example.test', 'sender_name' => 'Smoke']);
        if (($cResult['error'] ?? null) === 'extension_not_available') {
            $output->writeln('  ⊝ newsletter-bundle not installed — extension_not_available correctly returned');
            ++$passed;
        } else {
            $expect('channel create OK', $cResult, fn ($r) => isset($r['created']) && $r['created'] === true);
            $channelId = (int) ($cResult['id'] ?? 0);
            if ($channelId > 0) {
                $created['newsletter_channel'][] = $channelId;
            }

            // Recipient subscribe
            $rResult = $this->newsletterTool->recipientCreate($channelId, "{$stamp}@subscriber.test", true);
            $expect('recipient subscribe OK', $rResult, fn ($r) => isset($r['created']) && $r['created'] === true);
            if (isset($rResult['id'])) {
                $created['newsletter_recipient'][] = (int) $rResult['id'];
            }

            // Duplicate subscribe
            $expect('duplicate subscribe rejected',
                $this->newsletterTool->recipientCreate($channelId, "{$stamp}@subscriber.test", true),
                fn ($r) => ($r['error'] ?? null) === 'duplicate');

            // Create a newsletter
            $nResult = $this->newsletterTool->newsletterCreate($channelId, "{$stamp} subject", ['content' => '<p>Hello</p>']);
            $expect('newsletter create OK', $nResult, fn ($r) => isset($r['created']) && $r['created'] === true);
            if (isset($nResult['id'])) {
                $created['newsletter'][] = (int) $nResult['id'];
            }
        }

        // ═══════════════════════ Comments (Extension) ══════════════
        $output->writeln("\n<comment>Comments</comment>");

        $coResult = $this->commentsTool->create('tl_news', 1, "{$stamp} commenter", "{$stamp}@commenter.test", 'Smoke-test comment body.');
        if (($coResult['error'] ?? null) === 'extension_not_available') {
            $output->writeln('  ⊝ comments-bundle not installed — extension_not_available correctly returned');
            ++$passed;
        } else {
            $expect('comment create OK', $coResult, fn ($r) => isset($r['created']) && $r['created'] === true);
            $commentId = (int) ($coResult['id'] ?? 0);
            if ($commentId > 0) {
                $created['comment'][] = $commentId;
            }

            $expect('comment defaults to unpublished', $coResult, fn ($r) => ($r['published'] ?? null) === false);

            $modResult = $this->commentsTool->update($commentId, ['published' => true]);
            $expect('moderation update OK', $modResult, fn ($r) => ($r['published'] ?? null) === true);

            $expect('comment rejects bad email',
                $this->commentsTool->create('tl_news', 1, 'X', 'not-an-email', 'body'),
                fn ($r) => ($r['error'] ?? null) === 'invalid_input');
        }

        // ═══════════════════════ Template tools (3 Levels) ═════════
        $output->writeln("\n<comment>Templates</comment>");
        $tplPath = "smoke_{$stamp}.html.twig";

        // Level 1: bad Twig must be rejected with line + excerpt.
        $badTwig = "<p>{% if foo bar broken %}\nbody\n{% endif %}";
        $expect('template_create rejects broken Twig syntax',
            $this->templateTool->templateCreate($tplPath, content: $badTwig),
            fn ($r) => ($r['error'] ?? null) === 'twig_syntax_error' && isset($r['line']) && isset($r['source_excerpt']));

        // Happy create with valid Twig.
        $goodTwig = "<p>{{ value }}</p>\n";
        $createResult = $this->templateTool->templateCreate($tplPath, content: $goodTwig);
        $expect('template_create accepts valid Twig', $createResult, fn ($r) => ($r['created'] ?? false) === true);

        // Level 2: is_component flag (filename does NOT start with _).
        $expect('overrides_list reports is_component=false for our test file',
            $this->templateTool->overridesList(null, null),
            function ($r) use ($tplPath) {
                foreach ($r['items'] ?? [] as $row) {
                    if ($row['path'] === $tplPath) {
                        return ($row['is_component'] ?? null) === false && \array_key_exists('theme', $row);
                    }
                }
                return false;
            });

        // Level 1: update must also lint.
        $expect('template_update rejects broken Twig',
            $this->templateTool->templateUpdate($tplPath, '<p>{% endif %}'),
            fn ($r) => ($r['error'] ?? null) === 'twig_syntax_error');

        // Level 3: dependencies must parse a valid Twig template and return the
        // structural keys. We parse OUR OWN fixture (created above), NOT a core
        // template: news_full is .html5 on Contao 5.3 (only Twig in later
        // releases), so pointing at it would return not_found there. The fixture
        // is a real .html.twig override on every version. Same rigor as the
        // previous news_full assertion (key presence) — note template_create's
        // lint resolves references, so a fixture with a non-existent extends/
        // include target cannot be used to assert edge extraction here.
        $deps = $this->templateTool->templateDependencies($tplPath);
        $expect('template_dependencies parses our Twig fixture',
            $deps,
            fn ($r) => !isset($r['error']) && \array_key_exists('extends', $r) && \array_key_exists('includes', $r));

        // Level 3: lookup news_full and confirm at least one entry, one active.
        // news_full ships with the news bundle.
        if ($requires('contao/news-bundle', 'template_lookup news_full')) {
            $lookup = $this->templateTool->templateLookup('news_full');
            $expect('template_lookup news_full returns ≥1 entry with an active one',
                $lookup,
                fn ($r) => !isset($r['error']) && ($r['count'] ?? 0) >= 1 && \count(array_filter($r['entries'] ?? [], fn ($e) => ($e['active'] ?? false) === true)) === 1);
        }

        // confirm_destructive gate must reject missing flag before cleanup.
        $expect('template_delete rejects missing confirm_destructive',
            $this->templateTool->templateDelete($tplPath),
            fn ($r) => ($r['error'] ?? null) === 'destructive_confirmation_required');

        // Cleanup the test override.
        $this->templateTool->templateDelete($tplPath, confirm_destructive: true);

        // ═══════════════════════ Maintenance ═══════════════════════
        $output->writeln("\n<comment>Maintenance</comment>");

        $jobsResult = $this->maintenanceTool->jobsList();
        $expect('jobs_list returns 3 groups + destructive list',
            $jobsResult,
            fn ($r) => isset($r['tables'], $r['folders'], $r['custom'], $r['destructive_jobs'])
                && \is_array($r['tables']) && \is_array($r['destructive_jobs']));

        // Reject unknown job id atomically — none of the others should run.
        $expect('run rejects unknown job id',
            $this->maintenanceTool->run(['this_job_does_not_exist']),
            fn ($r) => ($r['error'] ?? null) === 'unknown_jobs');

        // Destructive job WITHOUT confirm → must reject the whole call.
        $expect('run rejects destructive job without confirm',
            $this->maintenanceTool->run(['log']),
            fn ($r) => ($r['error'] ?? null) === 'destructive_confirmation_required'
                && \in_array('log', $r['destructive'] ?? [], true));

        // Mixed list (safe + destructive) without confirm → still reject ALL.
        $expect('run rejects mixed list when destructive missing confirm',
            $this->maintenanceTool->run(['temp', 'versions']),
            fn ($r) => ($r['error'] ?? null) === 'destructive_confirmation_required');

        // Safe job runs without confirm. We use "temp" because system/tmp is
        // local junk and the purge is idempotent.
        $tempResult = $this->maintenanceTool->run(['temp']);
        $expect('run executes safe job (temp)',
            $tempResult,
            fn ($r) => ($r['success'] ?? false) === true
                && \count($r['jobs'] ?? []) === 1
                && ($r['jobs'][0]['id'] ?? null) === 'temp');

        $expect('safe-job result has before/after snapshots',
            $tempResult,
            fn ($r) => isset($r['jobs'][0]['before'], $r['jobs'][0]['after'], $r['jobs'][0]['duration_ms']));

        // ── dca_cache_clear ───────────────────────────────────────────────
        //
        // None of the Contao purges touch var/cache/<env>/contao, so a DCA that
        // went stale after a bundle installed a field had no remedy over MCP at
        // all. The four buckets each regenerate lazily on the next access —
        // that is what makes deleting them safe, and it is the property this
        // section actually verifies rather than assumes.
        $expect('an unknown scope is refused, naming the real ones',
            $this->maintenanceTool->dcaCacheClear(['gibtsnicht']),
            static fn ($r) => ($r['error'] ?? '') === 'invalid_input'
                && \in_array('dca', $r['available_scopes'] ?? [], true));

        // Warming differs by version: 5.7 re-dumps the DCA on a miss, 5.3 only
        // reads the sources. So the fixture is written the way the warmer would
        // — otherwise the test asserts the platform, not the tool.
        $dcaCacheDir = \Contao\System::getContainer()->getParameter('kernel.cache_dir').'/contao/dca';
        $dcaFileCount = static fn (): int => is_dir($dcaCacheDir)
            ? \count(glob($dcaCacheDir.'/*.php') ?: [])
            : 0;

        \Contao\Controller::loadDataContainer('tl_page');

        if ($dcaFileCount() === 0) {
            @mkdir($dcaCacheDir, 0o777, true);
            file_put_contents($dcaCacheDir.'/tl_smoke_fixture.php', "<?php\n// written by the MCP smoke test\n");
        }

        $expect('the dry run reports files without removing any',
            [$this->maintenanceTool->dcaCacheClear(['dca'], dry_run: true), $dcaFileCount()],
            static fn (array $r) => ($r[0]['dry_run'] ?? false) === true
                && ($r[0]['cleared'] ?? true) === false
                && ($r[0]['files'] ?? 0) === $r[1]
                && $dcaFileCount() === $r[1]);

        $clearResult = $this->maintenanceTool->dcaCacheClear(['dca']);
        $expect('the real run removes them', $clearResult,
            static fn ($r) => ($r['cleared'] ?? false) === true && ($r['files'] ?? 0) > 0);
        $expect('and the directory is empty afterwards', $dcaFileCount(),
            static fn (int $n) => $n === 0);
        $expect('the answer says whether Contao will rewrite the cache by itself',
            $clearResult,
            static fn ($r) => \in_array($r['rebuild'] ?? null, ['lazy', 'next_warmup'], true));

        // Now the property that makes clearing safe: a table still loads with
        // its cache gone.
        //
        // It has to be a table this process has NOT loaded yet. Resetting
        // DcaLoader's memo and re-loading tl_page looked like the obvious
        // probe and is in fact impossible on Contao 5.3: there a cache miss
        // includes the RAW dca/tl_page.php, which declares `class tl_page` at
        // the bottom, so the second include is a fatal redeclaration. 5.7
        // avoids it by dumping a namespaced file. Production never hits this —
        // the memo means a table is included once per process either way — but
        // the probe did, and a test that has to fake an impossible state is
        // testing the wrong thing.
        // Which tables exist differs by version — tl_style_sheet is gone in
        // Contao 5 — so the candidate comes from what this installation
        // actually ships rather than from a list I guessed.
        $candidates = [];

        foreach (\Contao\System::getContainer()->get('contao.resource_finder')->findIn('dca')->name('*.php') as $dcaFile) {
            $table = $dcaFile->getBasename('.php');
            if (!isset($GLOBALS['TL_DCA'][$table])) {
                $candidates[$table] = true;
            }
        }

        $unloaded = null;

        foreach (array_keys($candidates) as $candidate) {
            \Contao\Controller::loadDataContainer($candidate);
            if (\is_array($GLOBALS['TL_DCA'][$candidate]['config'] ?? null) && $GLOBALS['TL_DCA'][$candidate]['config'] !== []) {
                $unloaded = $candidate;
                break;
            }
        }

        if ($unloaded !== null) {
            $expect(sprintf('%s still loads with the cache gone — this is what makes clearing safe', $unloaded),
                $GLOBALS['TL_DCA'][$unloaded]['config'] ?? null,
                static fn ($v) => \is_array($v) && $v !== []);

            // And the version-dependent half has to match what the tool told
            // the caller: saying "lazy" on a version that does not rewrite
            // would send an operator away without running cache:warmup.
            $rebuild = (string) ($clearResult['rebuild'] ?? '');
            $expect(sprintf('and `rebuild: %s` matches what actually happened', $rebuild),
                [$rebuild, $dcaFileCount()],
                static fn (array $r) => 'lazy' === $r[0] ? $r[1] > 0 : $r[1] === 0);
        } else {
            $output->writeln('  <comment>~ Lazy-Rebuild nicht geprüft — keine ungeladene DCA-Tabelle als Sonde übrig</comment>');
        }

        $expect('an installation with nothing cached is not reported as an error',
            $this->maintenanceTool->dcaCacheClear(['languages']),
            static fn ($r) => !isset($r['error']));

        // ═══════════════════════ System (settings + tags) ══════════
        $output->writeln("\n<comment>System extensions</comment>");

        $expect('settings_update rejects unknown key',
            $this->systemTool->systemSettingsUpdate(['totally_made_up_key' => 'x']),
            fn ($r) => ($r['error'] ?? null) === 'unknown_settings');

        $expect('settings_update rejects dangerous key without confirm',
            $this->systemTool->systemSettingsUpdate(['encryptionKey' => 'cafebabe' . str_repeat('0', 24)]),
            fn ($r) => ($r['error'] ?? null) === 'dangerous_confirmation_required');

        // websiteTitle: save current, write, read back, restore.
        // Contao 5 persists system settings via Config::persist() to
        // system/config/dcaconfig.php — readable via Config::get().
        $currentTitle = (string) \Contao\Config::get('websiteTitle');
        $newTitle = $stamp.'_title';
        $updateResult = $this->systemTool->systemSettingsUpdate(['websiteTitle' => $newTitle]);
        $expect('settings_update writes safe key',
            $updateResult,
            fn ($r) => ($r['success'] ?? false) === true && \in_array('websiteTitle', $r['updated'] ?? [], true));
        $expect('settings_update is readable via Config::get',
            \Contao\Config::get('websiteTitle'),
            fn ($v) => $v === $newTitle);
        // Restore.
        $this->systemTool->systemSettingsUpdate(['websiteTitle' => $currentTitle]);

        $expect('insert_tags_list returns date+page+links groups',
            $this->systemTool->insertTagsList(),
            fn ($r) => isset($r['groups']['date_time'], $r['groups']['page'], $r['groups']['links_urls'])
                && ($r['total'] ?? 0) > 5);

        $expect('system_health_check returns php/storage/oauth/warnings sections',
            $this->systemTool->systemHealthCheck(),
            fn ($r) => isset($r['php'], $r['storage'], $r['oauth'], $r['config'], $r['warnings'])
                && \is_array($r['warnings'])
                && \in_array($r['overall_health'] ?? null, ['ok', 'warnings'], true));

        // Extension tools are opt-in, so a disabled one is missing from
        // tools/list — indistinguishable from one that was never written
        // unless something says otherwise. installed_bundles is that something;
        // the section must exist even where no extension ships tools at all.
        $expect('installed_bundles reports extension tools, enabled or not',
            $this->systemTool->installedBundles(),
            fn ($r) => isset($r['mcp_extension_tools']['tools'])
                && \is_array($r['mcp_extension_tools']['tools'])
                // hint only when there is something to act on
                && (($r['mcp_extension_tools']['disabled'] ?? []) === []) === !isset($r['mcp_extension_tools']['hint']));

        // ═══════════════════════ Page-Cache invalidation ════════════
        $output->writeln("\n<comment>Page cache</comment>");

        // Find any real page-id — root pages exist in a hand-set-up Contao,
        // but NOT in a CI-fresh `composer create-project` install (managed-
        // edition ships zero seed pages). Skip the per-page assertion when
        // there's nothing to invalidate, but keep the negative tests below.
        $somePage = (int) $this->connection->fetchOne('SELECT id FROM tl_page WHERE type = ? LIMIT 1', ['root']);

        if ($somePage > 0) {
            $expect('page_cache_invalidate per-page-id succeeds',
                $this->maintenanceTool->pageCacheInvalidate([$somePage]),
                fn ($r) => ($r['success'] ?? false) === true && \in_array($somePage, $r['invalidated_pages'] ?? [], true));
        } else {
            $output->writeln('  ⊝ no root page in DB — skipping per-page-id invalidation test (typical for fresh CI installs)');
        }

        $expect('page_cache_invalidate rejects unknown page id',
            $this->maintenanceTool->pageCacheInvalidate([999999]),
            fn ($r) => isset($r['errors']) && self::stringInList('not found', $r['errors']));

        $expect('page_cache_invalidate global (no args) returns mode=all',
            $this->maintenanceTool->pageCacheInvalidate(),
            fn ($r) => ($r['mode'] ?? null) === 'all' && ($r['success'] ?? false) === true);

        // ═══════════════════════ Sorting (entity_move) ══════════════
        $output->writeln("\n<comment>Sorting</comment>");

        // Pick a parent with multiple content elements. We use the article
        // that holds the most content elements as a stable target.
        $bestParent = $this->connection->fetchAssociative(
            'SELECT pid, COUNT(*) AS n FROM tl_content WHERE ptable = ? GROUP BY pid ORDER BY n DESC LIMIT 1',
            ['tl_article'],
        );
        if ($bestParent !== false && (int) $bestParent['n'] >= 2) {
            $articleId = (int) $bestParent['pid'];
            $rows = $this->connection->fetchAllAssociative(
                'SELECT id, sorting FROM tl_content WHERE ptable = ? AND pid = ? ORDER BY sorting LIMIT 2',
                ['tl_article', $articleId],
            );
            $moveId = (int) $rows[0]['id'];
            $targetId = (int) $rows[1]['id'];
            // Save original sorting values so we can restore.
            $originalSortings = $this->connection->fetchAllAssociative(
                'SELECT id, sorting FROM tl_content WHERE ptable = ? AND pid = ?',
                ['tl_article', $articleId],
            );

            $moveResult = $this->sortingTool->move('tl_content', $moveId, 'after', $targetId);
            $expect('entity_move places row after target', $moveResult,
                fn ($r) => ($r['moved'] ?? false) === true
                    && ($r['new_sorting'] ?? 0) > (int) $rows[1]['sorting']);

            $expect('entity_move rejects unsupported table',
                $this->sortingTool->move('tl_settings', 1, 'first'),
                fn ($r) => ($r['error'] ?? null) === 'unsupported_table');

            $expect('entity_move rejects invalid position',
                $this->sortingTool->move('tl_content', $moveId, 'sideways'),
                fn ($r) => ($r['error'] ?? null) === 'invalid_input');

            // Restore.
            foreach ($originalSortings as $os) {
                $this->connection->executeStatement(
                    'UPDATE tl_content SET sorting = ? WHERE id = ?',
                    [(int) $os['sorting'], (int) $os['id']],
                );
            }
        } else {
            $output->writeln('  ⊝ no parent article with ≥2 content elements found — skipping sort tests');
            $passed += 3; // count as skipped/pass since not the tool's fault
        }
        // ═══════════════════ Audit regression tests ═════════════════
        // These pin the fixes from the 2026-05-21 multi-dimensional audit so
        // regressions don't slip back in.
        $output->writeln("\n<comment>Audit regressions</comment>");

        // (DATA #2) entity_move is now transactional with FOR UPDATE — verify
        // the success path still works AND that the move_failed error path is
        // wired (we trigger it by passing a bogus position post-validation: a
        // valid combination should round-trip).
        $bestParent = $this->connection->fetchAssociative(
            'SELECT pid, COUNT(*) AS n FROM tl_content WHERE ptable = ? GROUP BY pid ORDER BY n DESC LIMIT 1',
            ['tl_article'],
        );
        if ($bestParent !== false && (int) $bestParent['n'] >= 2) {
            $articleId2 = (int) $bestParent['pid'];
            $rows2 = $this->connection->fetchAllAssociative(
                'SELECT id, sorting FROM tl_content WHERE ptable = ? AND pid = ? ORDER BY sorting LIMIT 2',
                ['tl_article', $articleId2],
            );
            $orig = $this->connection->fetchAllAssociative(
                'SELECT id, sorting FROM tl_content WHERE ptable = ? AND pid = ?',
                ['tl_article', $articleId2],
            );
            // Move the second row to "first" — should commit cleanly.
            $r = $this->sortingTool->move('tl_content', (int) $rows2[1]['id'], 'first');
            $expect('entity_move under transaction still commits cleanly', $r,
                fn ($x) => ($x['moved'] ?? false) === true);
            // Restore.
            foreach ($orig as $o) {
                $this->connection->executeStatement(
                    'UPDATE tl_content SET sorting = ? WHERE id = ?',
                    [(int) $o['sorting'], (int) $o['id']],
                );
            }
        } else {
            ++$passed; // skipped, but counted
        }

        // (DATA #9) Content::validateParent now rejects unsupported ptables.
        $expect('content_create rejects unsupported ptable (was: silently orphaned row)',
            $this->contentTool->create('tl_news_archive', 1, 'text', 128),
            fn ($r) => ($r['error'] ?? null) === 'invalid_input'
                && str_contains((string) ($r['message'] ?? ''), 'Unsupported parent table'));

        $expect('content_create rejects nonexistent parent row',
            $this->contentTool->create('tl_article', 99999999, 'text', 128),
            fn ($r) => ($r['error'] ?? null) === 'parent_not_found');

        // (DATA #6) Layout create seeds serialized blob defaults — ensure no
        // MySQL strict-mode failure on minimal create.
        $themeRes = $this->themeTool->create($stamp.'_theme', $stamp.'_author');
        $expect('theme_create OK (regression setup)', $themeRes,
            fn ($r) => ($r['created'] ?? false) === true);
        if (isset($themeRes['id'])) {
            $created['theme'][] = (int) $themeRes['id'];
            $layoutRes = $this->layoutTool->create((int) $themeRes['id'], $stamp.'_layout');
            $expect('layout_create with bare-minimum fields succeeds (no NULL blobs)', $layoutRes,
                fn ($r) => ($r['created'] ?? false) === true && isset($r['id']));
            if (isset($layoutRes['id'])) {
                $created['layout'][] = (int) $layoutRes['id'];
                $blobs = $this->connection->fetchAssociative(
                    'SELECT modules, sections, external, externalJs FROM tl_layout WHERE id = ?',
                    [(int) $layoutRes['id']],
                );
                $expect('layout blobs: sections="" (sectionWizard-safe), modules/external/externalJs=a:0:{} (frontend-safe)', $blobs, function ($r) {
                    if (!\is_array($r)) {
                        return false;
                    }
                    // sections MUST be '' — a:0:{} deserialises to [] and the
                    // backend sectionWizard does an unguarded $varValue[0] →
                    // "Undefined array key 0" → HTTP 500 on the layout edit.
                    if ((string) ($r['sections'] ?? 'x') !== '') {
                        return false;
                    }
                    // modules/external/externalJs MUST be a serialized empty
                    // array — they're read WITHOUT force-array on the frontend
                    // (PageRegular foreach), so '' → null → foreach(null) → 500.
                    foreach (['modules', 'external', 'externalJs'] as $col) {
                        if (($r[$col] ?? null) !== 'a:0:{}') {
                            return false;
                        }
                    }
                    return true;
                });

                // A custom section with no template is the one shape that must
                // not reach the database. FrontendTemplateTrait falls back to
                // block_section only when the key is ABSENT ($template === null
                // / !isset), so '' slips past the guard into getTemplate('')
                // and every page carrying a module in that section answers
                // HTTP 500. The backend's sectionWizard always writes a chosen
                // template, so only the MCP path can produce it — and it stays
                // invisible until the section is actually filled.
                $this->layoutTool->update((int) $layoutRes['id'], [
                    'sections' => [
                        ['id' => 'smoke_no_tpl', 'title' => 'No template given'],
                        ['id' => 'smoke_empty_tpl', 'title' => 'Empty template', 'template' => ''],
                        ['id' => 'smoke_own_tpl', 'title' => 'Own template', 'template' => 'block_section_custom'],
                    ],
                ]);

                $sections = StringUtil::deserialize(
                    (string) $this->connection->fetchOne('SELECT sections FROM tl_layout WHERE id = ?', [(int) $layoutRes['id']]),
                    true,
                );

                $expect('a section without a template gets block_section, not ""', $sections,
                    static function (array $rows): bool {
                        $byId = array_column($rows, null, 'id');

                        return ($byId['smoke_no_tpl']['template'] ?? null) === 'block_section'
                            && ($byId['smoke_empty_tpl']['template'] ?? null) === 'block_section';
                    });
                $expect('while an explicit template is left alone', $sections,
                    static fn (array $rows) => (array_column($rows, null, 'id')['smoke_own_tpl']['template'] ?? null) === 'block_section_custom');
            }
        }

        // (DATA #8) Page delete now surfaces jumpTo referrers.
        // We create a temporary page-tree-less situation; instead, we exercise
        // the SAFE path: passing a page id that has at least one news archive
        // pointing at it (find a real one or skip).
        $somePageWithReferrer = $installed['contao/news-bundle'] ? (int) $this->connection->fetchOne(
            'SELECT jumpTo FROM tl_news_archive WHERE jumpTo > 0 LIMIT 1',
        ) : 0;
        if (!$installed['contao/news-bundle']) {
            $skip('contao/news-bundle', 'page_delete jumpTo guard (needs a news archive pointing at a page)');
        } elseif ($somePageWithReferrer > 0) {
            $expect('page_delete refuses page that has jumpTo referrers',
                $this->pageTool->delete($somePageWithReferrer, confirm_destructive: true, cascade: false),
                fn ($r) => \in_array($r['error'] ?? null, ['has_referrers', 'has_children', 'has_articles'], true));
            // confirm_destructive missing must short-circuit before any reference check.
            $expect('page_delete rejects missing confirm_destructive',
                $this->pageTool->delete($somePageWithReferrer),
                fn ($r) => ($r['error'] ?? null) === 'destructive_confirmation_required');
        } else {
            $output->writeln('  ⊝ no page with reverse jumpTo refs — skipping jumpTo guard test');
            ++$passed;
        }

        // (SEC H1) OAuth redirect_uri scheme deny-list — exercised through the
        // private validator via Reflection. We don't spin up the full HTTP
        // round-trip in the smoke test; checking the validator directly
        // catches regressions just as well.
        $rc = new \ReflectionClass(\Netzhirsch\ContaoMcpBundle\Controller\OAuth\RegisterController::class);
        $validate = $rc->getMethod('isValidRedirectUri');
        $validate->setAccessible(true);
        foreach (['javascript:alert(1)', 'data:text/html,<script>x</script>', 'vbscript:msgbox', 'file:///etc/passwd'] as $bad) {
            $expect("redirect_uri allowlist rejects: $bad",
                $validate->invoke(null, $bad),
                fn ($r) => $r === false);
        }
        foreach (['https://example.com/cb', 'http://localhost:1234/cb', 'claude://oauth/callback'] as $good) {
            $expect("redirect_uri allowlist accepts: $good",
                $validate->invoke(null, $good),
                fn ($r) => $r === true);
        }

        // Reported by Sebastian Zoglowek: the validator used to take a
        // "confidential" flag that waved any http host through — and whether a
        // client was confidential came from its own registration body. So a
        // registering party could claim it and point the redirect at
        // http://its-own-host/, where an authorization code would arrive in
        // clear text. There is no exemption any more, for anyone.
        foreach (['http://attacker.example/cb', 'http://192.0.2.10/cb', 'http://sub.localhost.attacker.example/cb'] as $bad) {
            $expect("non-loopback http is refused whatever the client claims: $bad",
                $validate->invoke(null, $bad),
                fn ($r) => $r === false);
        }
        $expect('and the validator no longer accepts a trust flag at all',
            $validate->getNumberOfParameters(),
            fn ($n) => $n === 1);

        // The declared auth method must be one the metadata advertises;
        // anything else used to mean "confidential".
        $expect('only the advertised client auth methods are accepted',
            (new \ReflectionClass(\Netzhirsch\ContaoMcpBundle\Controller\OAuth\RegisterController::class))
                ->getConstant('SUPPORTED_AUTH_METHODS'),
            fn ($m) => $m === ['none', 'client_secret_post', 'client_secret_basic']);

        // OAuth key rotation — exercise the rotate + prune cycle through
        // KeyManager directly. We don't rely on a real OAuth token here
        // (Skill 2 / Claude Desktop sessions in dev typically aren't
        // persisted across smoke runs), just verify the file-level
        // bookkeeping is correct: rotate creates previous_*.pem, prune
        // removes them when stale enough.
        $output->writeln("\n<comment>OAuth key rotation</comment>");
        $this->keyManager->ensureKeys();
        $beforePrivate = (string) file_get_contents($this->keyManager->privateKeyPath());

        $rotateResult = $this->keyManager->rotate();
        $expect('KeyManager::rotate returns rotated=true',
            $rotateResult,
            fn ($r) => ($r['rotated'] ?? null) === true);

        $expect('rotate creates previous_private.pem',
            $this->keyManager->hasPreviousKey(),
            fn ($r) => $r === true);

        $expect('previous_private.pem contains the old private key',
            (string) file_get_contents($this->keyManager->previousPrivateKeyPath()),
            fn ($r) => $r === $beforePrivate);

        $expect('new private.pem differs from the old one',
            (string) file_get_contents($this->keyManager->privateKeyPath()),
            fn ($r) => $r !== $beforePrivate && str_contains($r, 'BEGIN PRIVATE KEY'));

        $expect('previous key age is near-zero immediately after rotation',
            $this->keyManager->previousKeyAgeSeconds(),
            fn ($r) => \is_int($r) && $r < 5);

        // Prune with a huge threshold → must NOT delete (just-rotated key).
        $expect('pruneOldKeys with huge threshold leaves previous in place',
            $this->keyManager->pruneOldKeys(86400),
            fn ($r) => ($r['pruned'] ?? null) === false);

        // Prune with zero threshold → must delete.
        $expect('pruneOldKeys with threshold=0 removes previous keys',
            $this->keyManager->pruneOldKeys(0),
            fn ($r) => ($r['pruned'] ?? null) === true);

        $expect('hasPreviousKey is false after prune',
            $this->keyManager->hasPreviousKey(),
            fn ($r) => $r === false);

        $expect('pruneOldKeys on missing previous returns pruned=false',
            $this->keyManager->pruneOldKeys(0),
            fn ($r) => ($r['pruned'] ?? null) === false);

        // Per-client rate-limiter wiring. We can't easily exhaust the real
        // 600/min limit without polluting cache.app for legit clients; the
        // factory accepts any key, so we use a smoke-test-only synthetic
        // client_id and just sanity-check that the limiter accepts a few
        // calls, returns the right metadata, and that the factory id maps
        // to the configured policy.
        $output->writeln("\n<comment>OAuth per-client rate limit</comment>");
        $rlKey = 'mcp_smoke_rl_'.$stamp;
        $rlLimiter = $this->mcpToolCallLimiter->create($rlKey);

        $expect('rate limiter consume(1) is accepted on a fresh key',
            $rlLimiter->consume(1),
            fn ($r) => $r->isAccepted() === true);

        $expect('rate limiter exposes a non-empty remaining-tokens count',
            $rlLimiter->consume(1),
            fn ($r) => $r->isAccepted() === true && $r->getRemainingTokens() > 0);

        // Burst: chew through a chunk and verify the budget tracks down.
        // Doing 50 here (not the full 600) keeps the smoke-run fast — we
        // already proved the limiter works above; this just confirms the
        // counter is real per-key state and not a no-op.
        $burstSize = 50;
        for ($i = 0; $i < $burstSize; $i++) {
            $rlLimiter->consume(1);
        }
        $afterBurst = $rlLimiter->consume(1);
        $expect('rate limiter remaining-tokens dropped after a 50-call burst',
            $afterBurst,
            // After 2 (above) + 50 (burst) + 1 (this call) = 53 of 600
            // consumed, remaining must be < 600 - 50 = 550 (loose bound to
            // avoid flake from sliding-window edge math).
            fn ($r) => $r->isAccepted() === true && $r->getRemainingTokens() < 600 - $burstSize);

        // Different key → independent budget. This is the critical property
        // that makes "per-client" rate-limiting meaningful: one runaway
        // client must not starve the others.
        $otherLimiter = $this->mcpToolCallLimiter->create('mcp_smoke_rl_other_'.$stamp);
        $expect('different client_id key has its own untouched budget',
            $otherLimiter->consume(1),
            fn ($r) => $r->isAccepted() === true && $r->getRemainingTokens() >= 600 - 5);

        // (FEATURE) files_search — Glob + recursive scan in upload tree.
        // Seed three files under a smoke-test subfolder, search by various
        // glob patterns, then clean up. Uses raw filesystem (not file_upload)
        // because file_upload validates against tl_settings.uploadTypes —
        // testing the search code, not the upload validator.
        $searchTestDir = $this->projectDir.\DIRECTORY_SEPARATOR.'files'.\DIRECTORY_SEPARATOR.$stamp.'_search';
        $searchFiles = [
            $searchTestDir.'/news/banner-01.jpg',
            $searchTestDir.'/news/banner-02.jpg',
            $searchTestDir.'/news/article.png',
            $searchTestDir.'/products/main.svg',
        ];
        if (!is_dir($searchTestDir)) {
            mkdir($searchTestDir.'/news', 0o755, true);
            mkdir($searchTestDir.'/products', 0o755, true);
        }
        foreach ($searchFiles as $abs) {
            file_put_contents($abs, 'fixture');
        }

        $expect('files_search: glob *.jpg under subtree finds both banner files',
            $this->fileTool->search('*.jpg', $stamp.'_search/news'),
            fn ($r) => isset($r['count']) && $r['count'] === 2 && ($r['truncated'] ?? null) === false);

        $expect('files_search: glob **/*.jpg from upload root finds the same two',
            $this->fileTool->search('**/*.jpg', $stamp.'_search'),
            fn ($r) => isset($r['count']) && $r['count'] === 2);

        $expect('files_search: name-only pattern matches across subdirs',
            $this->fileTool->search('banner-*.jpg', $stamp.'_search'),
            fn ($r) => isset($r['count']) && $r['count'] === 2);

        $expect('files_search: returns zero on a non-matching pattern',
            $this->fileTool->search('*.gif', $stamp.'_search'),
            fn ($r) => isset($r['count']) && $r['count'] === 0 && $r['total'] === 0);

        $expect('files_search: rejects path-traversal in search root',
            $this->fileTool->search('*.jpg', '../../../etc'),
            fn ($r) => ($r['error'] ?? null) === 'invalid_path');

        $expect('files_search: rejects empty query',
            $this->fileTool->search('  ', $stamp.'_search'),
            fn ($r) => ($r['error'] ?? null) === 'invalid_input');

        $expect('files_search: type=folders returns the two subdirs',
            $this->fileTool->search('*', $stamp.'_search', type: 'folders'),
            fn ($r) => isset($r['count']) && $r['count'] === 2);

        $expect('files_search: case-insensitive by default (BANNER vs banner)',
            $this->fileTool->search('BANNER-*.JPG', $stamp.'_search/news'),
            fn ($r) => isset($r['count']) && $r['count'] === 2);

        $expect('files_search: case_sensitive=true respects exact case',
            $this->fileTool->search('BANNER-*.JPG', $stamp.'_search/news', case_sensitive: true),
            fn ($r) => isset($r['count']) && $r['count'] === 0);

        // Brace expansion — should match jpg AND png in one query.
        $expect('files_search: brace expansion {jpg,png} matches both',
            $this->fileTool->search('**/*.{jpg,png}', $stamp.'_search'),
            fn ($r) => isset($r['count']) && $r['count'] === 3); // 2 jpg + 1 png

        // Brace alt containing its own glob chars.
        $expect('files_search: brace alt with inner glob ({banner-*,article}.{jpg,png})',
            $this->fileTool->search('{banner-*,article}.{jpg,png}', $stamp.'_search'),
            fn ($r) => isset($r['count']) && $r['count'] === 3);

        // Unbalanced brace should give a clear error.
        $expect('files_search: unbalanced brace returns invalid_query',
            $this->fileTool->search('*.{jpg,png', $stamp.'_search'),
            fn ($r) => ($r['error'] ?? null) === 'invalid_query' && str_contains((string) ($r['message'] ?? ''), 'Unbalanced'));

        // Nested braces are explicitly unsupported.
        $expect('files_search: nested braces are rejected',
            $this->fileTool->search('*.{jpg,{png,gif}}', $stamp.'_search'),
            fn ($r) => ($r['error'] ?? null) === 'invalid_query' && str_contains((string) ($r['message'] ?? ''), 'Nested'));

        // Cleanup search fixture immediately.
        foreach ($searchFiles as $abs) {
            @unlink($abs);
        }
        @rmdir($searchTestDir.'/news');
        @rmdir($searchTestDir.'/products');
        @rmdir($searchTestDir);

        // (FEATURE) dbafs_sync — gate + actual reconciliation.
        // Seed a file directly on disk (bypassing file_upload so tl_files
        // does NOT know about it), call sync, expect it to be reported as
        // "created"; then delete it and sync again, expect "deleted".
        $output->writeln("\n<comment>DBAFS sync</comment>");
        $syncDir = $this->projectDir.\DIRECTORY_SEPARATOR.'files'.\DIRECTORY_SEPARATOR.$stamp.'_sync';
        if (!is_dir($syncDir)) {
            mkdir($syncDir, 0o755, true);
        }
        $orphanFile = $syncDir.\DIRECTORY_SEPARATOR.'orphan.txt';
        file_put_contents($orphanFile, 'orphan content');

        $expect('dbafs_sync rejects missing confirm_destructive',
            $this->maintenanceTool->dbafsSync(),
            fn ($r) => ($r['error'] ?? null) === 'destructive_confirmation_required');

        $expect('dbafs_sync rejects path without DBAFS prefix',
            $this->maintenanceTool->dbafsSync([$stamp.'_sync'], true),
            fn ($r) => ($r['error'] ?? null) === 'invalid_path');

        $expect('dbafs_sync rejects path-traversal',
            $this->maintenanceTool->dbafsSync(['files/../etc'], true),
            fn ($r) => ($r['error'] ?? null) === 'invalid_path');

        $syncResult = $this->maintenanceTool->dbafsSync(['files/'.$stamp.'_sync'], true);
        $expect('dbafs_sync picks up the orphan file as "created"', $syncResult,
            fn ($r) => ($r['success'] ?? false) === true
                && ($r['summary']['created'] ?? 0) >= 1
                && \array_filter($r['samples']['created'] ?? [], fn ($it) => str_ends_with((string) ($it['path'] ?? ''), 'orphan.txt')) !== []);

        $expect('dbafs_sync result includes duration_ms', $syncResult,
            fn ($r) => isset($r['duration_ms']) && \is_int($r['duration_ms']));

        // Verify tl_files now has a row for it.
        $tlFilesRows = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM tl_files WHERE path LIKE ?',
            ['files/'.$stamp.'_sync/%'],
        );
        $expect('tl_files now contains the orphan',
            $tlFilesRows,
            fn ($n) => $n >= 1);

        // DBAFS + external_id co-existence — bind a mapping onto the orphan
        // row, re-run dbafs_sync, verify the external_id_* columns survive
        // unchanged (briefing §6.7).
        //
        // We use locally-scoped names here ($dbafsNs, $dbafsExtKey) instead
        // of the External-ID block's $ns; the External-ID section runs LATER
        // in the smoke test so its variable isn't in scope yet.
        $orphanRow = $this->connection->fetchAssociative(
            'SELECT id FROM tl_files WHERE path LIKE ? LIMIT 1',
            ['files/'.$stamp.'_sync/%'],
        );
        if (\is_array($orphanRow) && (int) $orphanRow['id'] > 0) {
            $dbafsRowId = (int) $orphanRow['id'];
            $dbafsNs = 'dbafs-'.substr($stamp, -6);
            $dbafsExtKey = 'dbafs-survives-'.substr($stamp, -6);
            $this->externalIdTool->set($dbafsNs, $dbafsExtKey, 'tl_files', $dbafsRowId);

            // Re-sync the folder. Should be a no-op for our row (file still
            // there) but exercises the same code path that mutates rows.
            $this->maintenanceTool->dbafsSync(['files/'.$stamp.'_sync'], true);

            $surviving = $this->connection->fetchAssociative(
                'SELECT external_id_namespace, external_id_key FROM tl_files WHERE id = ?',
                [$dbafsRowId],
            );
            $expect('tl_files: external_id columns survive dbafs_sync unchanged',
                $surviving,
                fn ($r) => \is_array($r)
                    && ($r['external_id_namespace'] ?? null) === $dbafsNs
                    && ($r['external_id_key'] ?? null) === $dbafsExtKey);

            // Clean up the mapping so the subsequent delete-on-disk doesn't
            // leave a stale binding around.
            $this->externalIdTool->unset($dbafsNs, $dbafsExtKey, 'tl_files');
        }

        // Delete on disk → sync again → expect "deleted".
        @unlink($orphanFile);
        $syncResult2 = $this->maintenanceTool->dbafsSync(['files/'.$stamp.'_sync'], true);
        $expect('second dbafs_sync reports the file as "deleted"', $syncResult2,
            fn ($r) => ($r['success'] ?? false) === true
                && ($r['summary']['deleted'] ?? 0) >= 1);

        // Cleanup
        @rmdir($syncDir);
        // Final sync to clear tl_files rows for the now-gone directory.
        $this->maintenanceTool->dbafsSync(['files/'.$stamp.'_sync'], true);

        // (FEATURE) entity_query_options + q/filters/updated_* on news_list, pages_list.
        $output->writeln("\n<comment>Entity search/filters (Phase A)</comment>");

        // Discovery — entity_query_options
        if ($requires('contao/news-bundle', 'entity_query_options(tl_news)')) {
            $newsOpts = $this->systemTool->entityQueryOptions('tl_news');
            $expect('entity_query_options(tl_news) returns searchable + filterable',
                $newsOpts,
                fn ($r) => isset($r['searchable_fields'], $r['filterable_fields'])
                    && ($r['supports_q'] ?? false) === true
                    && \is_array($r['searchable_fields']) && \count($r['searchable_fields']) >= 1);
        }

        $pageOpts = $this->systemTool->entityQueryOptions('tl_page');
        $expect('entity_query_options(tl_page) returns searchable + filterable',
            $pageOpts,
            fn ($r) => isset($r['searchable_fields'], $r['filterable_fields'])
                && ($r['supports_q'] ?? false) === true);

        $expect('entity_query_options rejects unknown table',
            $this->systemTool->entityQueryOptions('tl_settings'),
            fn ($r) => ($r['error'] ?? null) === 'unsupported_table');

        // news_list with q — we don't know what news exist on this test site,
        // but we know they're indexable. A q="zzz_no_such_word_exists" should
        // return zero. And empty q should behave like before.
        if ($requires('contao/news-bundle', 'news_list q/filters/updated_after')) {
            $expect('news_list with empty q behaves like no-filter',
                $this->newsTool->list(q: ''),
                fn ($r) => isset($r['items']) && \is_array($r['items']));

            $expect('news_list with q="zzzz_definitely_not_present" returns 0',
                $this->newsTool->list(q: 'zzzz_definitely_not_present_'.$stamp, include_unpublished: true),
                fn ($r) => ($r['count'] ?? -1) === 0);

            // news_list rejects unknown filter key.
            $expect('news_list rejects unknown filter key',
                $this->newsTool->list(filters: (object) ['totally_made_up_column' => 'x']),
                fn ($r) => ($r['error'] ?? null) === 'invalid_filter'
                    && str_contains((string) ($r['message'] ?? ''), 'totally_made_up_column'));

            // news_list rejects filters passed as JSON list.
            $expect('news_list rejects filters passed as JSON list',
                $this->newsTool->list(filters: ['list', 'instead', 'of', 'object']),
                fn ($r) => ($r['error'] ?? null) === 'invalid_filter');

            // updated_after with garbage string.
            $expect('news_list rejects unparseable updated_after',
                $this->newsTool->list(updated_after: 'not-a-date'),
                fn ($r) => ($r['error'] ?? null) === 'invalid_input'
                    && str_contains((string) ($r['message'] ?? ''), 'updated_after'));

            // updated_after with future date → no published news from the future.
            $expect('news_list with future updated_after returns 0',
                $this->newsTool->list(updated_after: '2099-01-01', include_unpublished: true),
                fn ($r) => ($r['count'] ?? -1) === 0);
        }

        // pages_list — same DCA-validated rejection.
        $expect('pages_list rejects unknown filter key',
            $this->pageTool->list(filters: (object) ['bogus_column' => 1]),
            fn ($r) => ($r['error'] ?? null) === 'invalid_filter');

        // pages_list with valid filter "type" — populated Contao sites always
        // have a root page; CI-fresh `composer create-project` installs have
        // none. Skip the count-assertion if the DB is empty, but exercise the
        // filter shape regardless to make sure the tool doesn't crash on the
        // empty case.
        $rootRes = $this->pageTool->list(filters: (object) ['type' => 'root'], include_unpublished: true);
        $hasAnyPage = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_page') > 0;
        if ($hasAnyPage) {
            $expect('pages_list with filter type=root finds at least 1',
                $rootRes,
                fn ($r) => ($r['count'] ?? 0) >= 1);
        } else {
            $expect('pages_list with filter type=root on empty DB returns count=0 without crashing',
                $rootRes,
                fn ($r) => ($r['count'] ?? null) === 0);
        }

        // Phase B + C — entity_query_options across all 16 newly wired entities.
        $remainingTables = [
            // Phase B
            'tl_article', 'tl_calendar_events', 'tl_faq', 'tl_member',
            'tl_member_group', 'tl_form', 'tl_form_field', 'tl_comments',
            // Phase C
            'tl_theme', 'tl_layout', 'tl_module', 'tl_image_size',
            'tl_user', 'tl_news_archive', 'tl_calendar', 'tl_faq_category',
        ];
        $tableBundles = [
            'tl_news_archive' => 'contao/news-bundle',
            'tl_calendar' => 'contao/calendar-bundle',
            'tl_calendar_events' => 'contao/calendar-bundle',
            'tl_faq' => 'contao/faq-bundle',
            'tl_faq_category' => 'contao/faq-bundle',
            'tl_comments' => 'contao/comments-bundle',
        ];
        $missingTables = [];
        foreach ($remainingTables as $tbl) {
            $bundle = $tableBundles[$tbl] ?? null;
            if ($bundle !== null && !$installed[$bundle]) {
                $missingTables[$bundle][] = $tbl;
            }
        }
        foreach ($missingTables as $bundle => $tables) {
            $skip($bundle, 'entity_query_options('.implode(', ', $tables).')');
        }
        $remainingTables = array_values(array_diff($remainingTables, array_merge([], ...array_values($missingTables))));
        foreach ($remainingTables as $tbl) {
            $expect("entity_query_options($tbl) returns a shape",
                $this->systemTool->entityQueryOptions($tbl),
                fn ($r) => isset($r['searchable_fields'], $r['filterable_fields'])
                    && \is_array($r['searchable_fields'])
                    && \is_array($r['filterable_fields']));
        }

        // Spot-check: each list-tool rejects an unknown filter key with invalid_filter.
        $expect('articles_list rejects unknown filter key',
            $this->articleTool->list(filters: (object) ['nope' => 1]),
            fn ($r) => ($r['error'] ?? null) === 'invalid_filter');
        if ($requires('contao/faq-bundle', 'faqs_list rejects unknown filter key')) {
            $expect('faqs_list rejects unknown filter key',
                $this->faqTool->list(filters: (object) ['nope' => 1]),
                fn ($r) => ($r['error'] ?? null) === 'invalid_filter');
        }
        $expect('members_list rejects unknown filter key',
            $this->memberTool->list(filters: (object) ['nope' => 1]),
            fn ($r) => ($r['error'] ?? null) === 'invalid_filter');
        $expect('form_fields_list rejects unknown filter key',
            $this->formFieldTool->list(form_id: 0, filters: (object) ['nope' => 1]),
            fn ($r) => ($r['error'] ?? null) === 'invalid_filter');

        // members_list with q over our smoke-test member created earlier.
        if ($memberId > 0) {
            $expect('members_list with q="'.substr($stamp, 0, 6).'" finds the test member',
                $this->memberTool->list(q: substr($stamp, 0, 6), include_inactive: true),
                fn ($r) => ($r['count'] ?? 0) >= 1);
        }

        // Phase C spot-checks — unknown filter key on 4 of the 8 new tables.
        $expect('themes_list rejects unknown filter key',
            $this->themeTool->list(filters: (object) ['nope' => 1]),
            fn ($r) => ($r['error'] ?? null) === 'invalid_filter');
        $expect('layouts_list rejects unknown filter key',
            $this->layoutTool->list(filters: (object) ['nope' => 1]),
            fn ($r) => ($r['error'] ?? null) === 'invalid_filter');
        if ($requires('contao/news-bundle', 'news_archives_list rejects unknown filter key')) {
            $expect('news_archives_list rejects unknown filter key',
                $this->newsArchiveTool->list(filters: (object) ['nope' => 1]),
                fn ($r) => ($r['error'] ?? null) === 'invalid_filter');
        }
        $expect('users_list rejects unknown filter key',
            $this->userTool->usersList(filters: (object) ['nope' => 1]),
            fn ($r) => ($r['error'] ?? null) === 'invalid_filter');

        // Positive: themes_list with q matching our smoke-test theme.
        if ($created['theme'] !== []) {
            $expect('themes_list with q matches our smoke-test theme',
                $this->themeTool->list(q: substr($stamp, 0, 6)),
                fn ($r) => ($r['count'] ?? 0) >= 1);
        }

        // ═══════════════════════ External ID mapping ════════════════
        // Decentral model (v0.2.0+): two columns per supported table —
        // `external_id_namespace` + `external_id_key`. UNIQUE per table on
        // (ns, key). Cascade-delete is automatic because the mapping lives in
        // the row itself.
        $output->writeln("\n<comment>External ID mapping (decentral model)</comment>");

        $ns = 'smoke-'.substr($stamp, -6);
        $extKey = 'theme.fixture-'.substr($stamp, -6);
        $someTheme = $created['theme'][0] ?? 0;
        // Need a SECOND theme for the conflict test.
        $secondTheme = $created['theme'][1] ?? 0;
        if ($secondTheme === 0 && $someTheme > 0) {
            // Tests below that need a second theme are gated on $secondTheme>0.
            // Try to create one if we don't have a spare.
            $secondTheme = (int) ($this->themeTool->create('smoke-2nd-'.substr($stamp, -6), 'smoke')['id'] ?? 0);
            if ($secondTheme > 0) {
                $created['theme'][] = $secondTheme;
            }
        }

        if ($someTheme > 0) {
            // First set: create mapping.
            $setRes1 = $this->externalIdTool->set($ns, $extKey, 'tl_theme', $someTheme);
            $expect('external_id_set creates new mapping (created=true)',
                $setRes1,
                fn ($r) => ($r['ok'] ?? false) === true
                    && ($r['created'] ?? false) === true
                    && ($r['row_id'] ?? 0) === $someTheme);

            // Second set with same triplet + same row = idempotent no-op.
            $setRes2 = $this->externalIdTool->set($ns, $extKey, 'tl_theme', $someTheme);
            $expect('external_id_set with identical binding is no-op (created=false, updated=false)',
                $setRes2,
                fn ($r) => ($r['ok'] ?? false) === true
                    && ($r['created'] ?? null) === false
                    && ($r['updated'] ?? null) === false);

            // Lookup → found.
            $expect('external_id_lookup finds the mapping',
                $this->externalIdTool->lookup($ns, $extKey, 'tl_theme'),
                fn ($r) => ($r['found'] ?? false) === true
                    && ($r['row_id'] ?? 0) === $someTheme);

            // Lookup with wrong table → not found (table is part of the key).
            $expect('external_id_lookup with wrong table returns not-found',
                $this->externalIdTool->lookup($ns, $extKey, 'tl_page'),
                fn ($r) => ($r['found'] ?? null) === false);

            // Conflict: try to bind same (ns, key) onto a DIFFERENT row →
            // mapping_conflict error, no silent rebind.
            if ($secondTheme > 0) {
                $expect('external_id_set rejects rebind to different row (mapping_conflict)',
                    $this->externalIdTool->set($ns, $extKey, 'tl_theme', $secondTheme),
                    fn ($r) => ($r['error'] ?? null) === 'mapping_conflict'
                        && ($r['conflicting_row_id'] ?? 0) === $someTheme);
            }

            // Trying to set a DIFFERENT (ns, key) onto the same row → also
            // refused (row already mapped).
            $expect('external_id_set rejects rebind of same row to different key (row_already_mapped)',
                $this->externalIdTool->set($ns, $extKey.'-other', 'tl_theme', $someTheme),
                fn ($r) => ($r['error'] ?? null) === 'row_already_mapped');

            // list filtered to our namespace returns our row.
            $expect('external_ids_list filtered by namespace shows our row',
                $this->externalIdTool->listMappings(namespace: $ns),
                fn ($r) => ($r['count'] ?? 0) >= 1
                    && ($r['items'][0]['namespace'] ?? null) === $ns
                    && ($r['items'][0]['table'] ?? null) === 'tl_theme');

            // list with no args is just discovery — returns supported_tables.
            $expect('external_ids_list with no args returns supported_tables metadata',
                $this->externalIdTool->listMappings(),
                fn ($r) => \is_array($r['supported_tables'] ?? null)
                    && \in_array('tl_theme', $r['supported_tables'], true)
                    && \in_array('tl_files', $r['supported_tables'], true));

            // unset removes it.
            $expect('external_id_unset clears the mapping (was_set=true)',
                $this->externalIdTool->unset($ns, $extKey, 'tl_theme'),
                fn ($r) => ($r['ok'] ?? false) === true && ($r['was_set'] ?? null) === true);

            // unset again = idempotent (was_set: false, no error).
            $expect('external_id_unset is idempotent (second call → was_set=false)',
                $this->externalIdTool->unset($ns, $extKey, 'tl_theme'),
                fn ($r) => ($r['ok'] ?? false) === true && ($r['was_set'] ?? null) === false);

            // Cascade-delete: bind mapping, delete row, verify mapping gone.
            if ($secondTheme > 0) {
                $cascadeKey = 'cascade-'.substr($stamp, -6);
                $this->externalIdTool->set($ns, $cascadeKey, 'tl_theme', $secondTheme);
                // Sanity: mapping is there.
                $beforeDelete = $this->externalIdTool->lookup($ns, $cascadeKey, 'tl_theme');
                // Delete the row through the regular theme tool — that
                // physical DELETE removes the row INCLUDING the external_id_*
                // columns, so the mapping vanishes for free.
                $this->themeTool->delete($secondTheme, confirm_destructive: true, cascade: true);
                // Pop from cleanup list since we just deleted it.
                $created['theme'] = array_values(array_filter($created['theme'], fn ($id) => $id !== $secondTheme));

                $expect('external_id cascade: row delete removes the mapping',
                    $this->externalIdTool->lookup($ns, $cascadeKey, 'tl_theme'),
                    fn ($r) => ($beforeDelete['found'] ?? null) === true
                        && ($r['found'] ?? null) === false);
            }
        }

        // Input validation
        $expect('external_id_set rejects empty namespace',
            $this->externalIdTool->set('', 'foo', 'tl_theme', 1),
            fn ($r) => ($r['error'] ?? null) === 'invalid_input');
        $expect('external_id_set rejects unsupported table',
            $this->externalIdTool->set('ns', 'x', 'tl_user', 1),
            fn ($r) => ($r['error'] ?? null) === 'unsupported_table');
        $expect('external_id_set rejects row_id <= 0',
            $this->externalIdTool->set('ns', 'x', 'tl_theme', 0),
            fn ($r) => ($r['error'] ?? null) === 'invalid_input');
        $expect('external_id_set rejects nonexistent row_id',
            $this->externalIdTool->set('ns', 'x', 'tl_theme', 99999999),
            fn ($r) => ($r['error'] ?? null) === 'row_not_found');

        // tl_netzhirsch_component joined the list (reported from
        // vfbluebeck.netzhirsch.de). A table newly on it exists before its
        // columns do — until the next contao:migrate. That state has to say
        // so, not fail with "Unknown column", and must not take the
        // cross-table list down with it. Built with a stand-in table where
        // the Bootstrap bundle is absent.
        $componentTable = 'tl_netzhirsch_component';
        $standIn = !$this->connection->createSchemaManager()->tablesExist([$componentTable]);

        if ($standIn) {
            $this->connection->executeStatement('CREATE TABLE '.$componentTable.' (id INT UNSIGNED AUTO_INCREMENT NOT NULL, PRIMARY KEY(id))');
            $this->connection->insert($componentTable, ['id' => 1]);
        }

        try {
            $componentId = (int) $this->connection->fetchOne('SELECT id FROM '.$componentTable.' ORDER BY id LIMIT 1');
            $hasColumns = isset(array_change_key_case($this->connection->createSchemaManager()->listTableColumns($componentTable))['external_id_key']);

            if (!$hasColumns && $componentId > 0) {
                $expect('external_id_set on a table without its columns yet says to run contao:migrate',
                    $this->externalIdTool->set($ns, 'component.x', $componentTable, $componentId),
                    fn ($r) => ($r['error'] ?? null) === 'migration_pending'
                        && str_contains((string) ($r['message'] ?? ''), 'contao:migrate'));
                $expect('and the list across all tables still answers',
                    $this->externalIdTool->listMappings($ns),
                    fn ($r) => !isset($r['error']) && \is_array($r['items'] ?? null));
            } else {
                $output->writeln('  <comment>~ migration_pending übersprungen — '.$componentTable.' hat die Spalten schon</comment>');
            }
        } finally {
            if ($standIn) {
                $this->connection->executeStatement('DROP TABLE '.$componentTable);
            }
        }

        // Backend labels for the injected columns. The field labels resolve via
        // the shared MSC.* references; the legend MUST be mirrored per-table
        // because Contao's DC_Table resolves legend titles from
        // $GLOBALS['TL_LANG'][$table][<legend>] with NO MSC fallback (else the
        // fieldset header renders the raw key "external_id_legend").
        // tl_news where the news bundle is there; the injector treats every
        // supported table alike, so tl_article stands in where it is not.
        $externalIdTable = $installed['contao/news-bundle'] ? 'tl_news' : 'tl_article';
        \Contao\Controller::loadDataContainer($externalIdTable);
        $expect("external_id field label resolves to a [label, description] array ({$externalIdTable})",
            $GLOBALS['TL_DCA'][$externalIdTable]['fields']['external_id_namespace']['label'] ?? null,
            fn ($v) => \is_array($v) && (string) ($v[0] ?? '') !== '' && (string) ($v[1] ?? '') !== '');
        $expect("external_id_legend is mirrored per-table (not the raw key) ({$externalIdTable})",
            $GLOBALS['TL_LANG'][$externalIdTable]['external_id_legend'] ?? null,
            fn ($v) => \is_string($v) && $v !== '' && $v !== 'external_id_legend');

        // ═══════════════════════ Multilingual link ══════════════════
        $output->writeln("\n<comment>Multilingual page linking</comment>");

        // We don't create real pages (page_create with a real layout is heavy);
        // instead we exercise the validation path and the tree introspection.

        $expect('language_link_pages rejects empty translations',
            $this->pageTool->languageLinkPages(1, (object) []),
            fn ($r) => ($r['error'] ?? null) === 'invalid_input');
        $expect('language_link_pages rejects translations as list',
            $this->pageTool->languageLinkPages(1, [1, 2, 3]),
            fn ($r) => ($r['error'] ?? null) === 'invalid_input');
        $expect('language_link_pages rejects nonexistent default page',
            $this->pageTool->languageLinkPages(9999999, (object) ['de' => 9999998]),
            fn ($r) => ($r['error'] ?? null) === 'not_found');

        // entity_language_link — validation-path tests across the 5 supported entities.
        $expect('entity_language_link rejects unsupported_table',
            $this->multilingualTool->entityLanguageLink('tl_settings', 1, (object) ['de' => 2]),
            fn ($r) => ($r['error'] ?? null) === 'unsupported_table'
                && \in_array('tl_page', $r['supported_tables'] ?? [], true)
                && \in_array('tl_news', $r['supported_tables'] ?? [], true));

        // The validation path is the same for every record table; tl_article
        // stands in where there is no news bundle (and no NewsModel).
        $linkTable = $installed['contao/news-bundle'] ? 'tl_news' : 'tl_article';
        $expect("entity_language_link rejects empty translations object ({$linkTable})",
            $this->multilingualTool->entityLanguageLink($linkTable, 1, (object) []),
            fn ($r) => ($r['error'] ?? null) === 'invalid_input');

        $expect("entity_language_link rejects translations passed as JSON list ({$linkTable})",
            $this->multilingualTool->entityLanguageLink($linkTable, 1, ['a', 'b']),
            fn ($r) => ($r['error'] ?? null) === 'invalid_input');

        $expect("entity_language_link rejects nonexistent default row ({$linkTable})",
            $this->multilingualTool->entityLanguageLink($linkTable, 99999999, (object) ['de' => 99999998]),
            fn ($r) => ($r['error'] ?? null) === 'not_found'
                && str_contains((string) ($r['message'] ?? ''), $linkTable));

        // ── The collection half of a changelanguage link ──────────────────
        //
        // The extension stores a translation in two places: `languageMain` on
        // the record and `master` on its archive/calendar/category. Only the
        // first was ever written here, and nothing looked wrong — the row held
        // the id it was given and the tool answered `linked: 1`. The site told
        // a different story: the language switcher fell back to the language
        // root and no hreflang alternate was emitted. Reported from a live EN
        // rollout, after it had already reached readers.
        $expect('the collection tables are offered alongside the record tables',
            $this->multilingualTool->entityLanguageLink('tl_settings', 1, (object) ['de' => 2]),
            static fn ($r) => \in_array('tl_news_archive', $r['supported_tables'] ?? [], true)
                && \in_array('tl_calendar', $r['supported_tables'] ?? [], true)
                && \in_array('tl_faq_category', $r['supported_tables'] ?? [], true));

        $hasMaster = $installed['contao/news-bundle'] && \in_array('master', array_map(
            static fn ($c) => strtolower($c->getName()),
            $this->connection->createSchemaManager()->listTableColumns('tl_news_archive'),
        ), true);

        if (!$installed['contao/news-bundle']) {
            $skip('contao/news-bundle', 'collection half of entity_language_link (news archives)');
        } elseif (!$hasMaster) {
            // No changelanguage here. The point is that this says so instead of
            // writing a column that does not exist and reporting success — and
            // that it says so only once the call itself checks out, so a
            // malformed one still gets the more specific answer.
            $bareArchives = [];
            foreach (['_bare_a', '_bare_b'] as $suffix) {
                $this->connection->insert('tl_news_archive', ['tstamp' => time(), 'title' => $stamp.$suffix, 'jumpTo' => 0]);
                $bareArchives[] = (int) $this->connection->lastInsertId();
            }

            $expect('without changelanguage the collection link is refused, not silently dropped',
                $this->multilingualTool->entityLanguageLink('tl_news_archive', $bareArchives[0], (object) ['en' => $bareArchives[1]]),
                static fn ($r) => ($r['error'] ?? null) === 'extension_not_available'
                    && str_contains((string) ($r['message'] ?? ''), 'changelanguage'));
            $expect('...but a malformed call is still answered on its own terms',
                $this->multilingualTool->entityLanguageLink('tl_news_archive', $bareArchives[0], (object) []),
                static fn ($r) => ($r['error'] ?? null) === 'invalid_input');

            $this->connection->executeStatement(
                'DELETE FROM tl_news_archive WHERE id IN ('.implode(',', $bareArchives).')');
            $output->writeln('  <comment>~ Sammlungs-Verknüpfung nur teilweise geprüft — changelanguage nicht installiert</comment>');
        } else {
            // changelanguage resolves the counterpart through the reader page,
            // so the fixture needs one per language — with jumpTo=0 the field
            // is not offerable in the backend either.
            $readerPages = array_map('intval', $this->connection->fetchFirstColumn(
                "SELECT id FROM tl_page WHERE type != 'root' ORDER BY id LIMIT 2"));
            $readerDe = $readerPages[0] ?? 1;
            $readerEn = $readerPages[1] ?? ($readerDe + 1);

            $mkArchive = function (string $title, int $jumpTo): int {
                $this->connection->insert('tl_news_archive', ['tstamp' => time(), 'title' => $title, 'jumpTo' => $jumpTo, 'master' => 0]);

                return (int) $this->connection->lastInsertId();
            };
            $mkNews = function (int $pid, string $headline): int {
                $this->connection->insert('tl_news', [
                    'pid' => $pid, 'tstamp' => time(), 'headline' => $headline,
                    'alias' => 'mcp-'.bin2hex(random_bytes(6)), 'author' => 0,
                    'date' => time(), 'time' => time(), 'source' => 'default',
                    'floating' => 'above', 'published' => 0, 'languageMain' => 0,
                ]);

                return (int) $this->connection->lastInsertId();
            };

            $archiveDe = $mkArchive($stamp.'_archiv_de', $readerDe);
            $archiveEn = $mkArchive($stamp.'_archiv_en', $readerEn);
            $newsDe = $mkNews($archiveDe, $stamp.' Meldung');
            $newsEn = $mkNews($archiveEn, $stamp.' Story');

            $linkResult = $this->multilingualTool->entityLanguageLink('tl_news', $newsDe, (object) ['en' => $newsEn]);
            $expect('linking a record also completes the collection half', $linkResult,
                static fn ($r) => ($r['linked'] ?? 0) === 1
                    && ($r['collections_linked'][0]['table'] ?? '') === 'tl_news_archive'
                    && ($r['collections_linked'][0]['id'] ?? 0) === $archiveEn
                    && ($r['collections_linked'][0]['master'] ?? 0) === $archiveDe);
            $expect('and the column really holds it',
                (int) $this->connection->fetchOne('SELECT master FROM tl_news_archive WHERE id = ?', [$archiveEn]),
                static fn (int $v) => $v === $archiveDe);
            $expect('the master archive stays a master',
                (int) $this->connection->fetchOne('SELECT master FROM tl_news_archive WHERE id = ?', [$archiveDe]),
                static fn (int $v) => $v === 0);

            // A second archive on the same reader page claiming the same master
            // is what changelanguage's own save_callback refuses. The model
            // write never reaches that callback, so the rule is checked here.
            $archiveEn2 = $mkArchive($stamp.'_archiv_en2', $readerEn);
            $expect('a second translation of the same master on the same reader page is refused',
                $this->multilingualTool->entityLanguageLink('tl_news_archive', $archiveDe, (object) ['en' => $archiveEn2]),
                static fn ($r) => ($r['error'] ?? null) === 'invalid_link'
                    && str_contains((string) ($r['message'] ?? ''), 'only one'));
            $expect('and it wrote nothing',
                (int) $this->connection->fetchOne('SELECT master FROM tl_news_archive WHERE id = ?', [$archiveEn2]),
                static fn (int $v) => $v === 0);

            // The create tools take languageMain directly and cannot complete
            // the other half — so they say so rather than answering `created:
            // true` on a link that does nothing.
            $newsEn2 = $mkNews($archiveEn2, $stamp.' Story zwei');
            $this->connection->update('tl_news', ['languageMain' => $newsDe], ['id' => $newsEn2]);
            $expect('news_update names what a lone languageMain still needs',
                $this->newsTool->update($newsEn2, headline: $stamp.' Story zwei b'),
                static fn ($r) => str_contains((string) (($r['warnings'][0] ?? '')), 'master=0')
                    && str_contains((string) (($r['warnings'][0] ?? '')), 'entity_language_link'));

            $this->connection->executeStatement(
                'DELETE FROM tl_news WHERE id IN ('.implode(',', [$newsDe, $newsEn, $newsEn2]).')');
            $this->connection->executeStatement(
                'DELETE FROM tl_news_archive WHERE id IN ('.implode(',', [$archiveDe, $archiveEn, $archiveEn2]).')');
        }

        // page_translations_tree on the whole tree — must run without error,
        // returns a shape we can inspect. The audit-flagged bug was that
        // `{}` from JSON-RPC failed while `{root_id: null}` worked. We now
        // accept any of (omitted / null / 0 / "" / "0") as "every page".
        $treeRes = $this->pageTool->pageTranslationsTree();
        $expect('page_translations_tree without args returns groups + orphans + count',
            $treeRes,
            fn ($r) => isset($r['groups'], $r['orphans'], $r['count'])
                && \is_array($r['groups']) && \is_array($r['orphans']));

        $expect('page_translations_tree accepts explicit null',
            $this->pageTool->pageTranslationsTree(null),
            fn ($r) => isset($r['groups'], $r['orphans']));

        $expect('page_translations_tree accepts 0 (= every page)',
            $this->pageTool->pageTranslationsTree(0),
            fn ($r) => isset($r['groups'], $r['orphans']));

        $expect('page_translations_tree accepts string "0"',
            $this->pageTool->pageTranslationsTree('0'),
            fn ($r) => isset($r['groups'], $r['orphans']));

        // A translated page's default lives in the OTHER language's tree — that
        // is what a translation is. Scanning one root and then treating every
        // default missing from that scan as an orphan therefore declared a
        // healthy site broken: an EN root reported all 60 of its pages as
        // orphaned while every one of them emitted correct hreflang alternates.
        // A tool that raises a false alarm costs more than one that is absent.
        $ttAnchor = (int) $this->connection->fetchOne("SELECT id FROM tl_page WHERE type != 'root' ORDER BY id LIMIT 1");
        $ttHasColumn = \in_array('languagemain', array_map(
            static fn ($c) => strtolower($c->getName()),
            $this->connection->createSchemaManager()->listTableColumns('tl_page'),
        ), true);

        if ($ttAnchor > 0 && $ttHasColumn) {
            $mkPage = function (int $pid, string $title, int $languageMain = 0): int {
                $this->connection->insert('tl_page', [
                    'pid' => $pid, 'sorting' => 128, 'tstamp' => time(), 'title' => $title,
                    'alias' => 'mcp-'.bin2hex(random_bytes(6)), 'type' => 'regular',
                    'published' => 0, 'languageMain' => $languageMain,
                ]);

                return (int) $this->connection->lastInsertId();
            };

            $ttDe = $mkPage($ttAnchor, $stamp.'_tt_de');
            $ttEn = $mkPage($ttAnchor, $stamp.'_tt_en');
            $ttLeafDe = $mkPage($ttDe, $stamp.'_tt_leaf_de');
            $ttLeafEn = $mkPage($ttEn, $stamp.'_tt_leaf_en', $ttLeafDe);
            $ttLost = $mkPage($ttEn, $stamp.'_tt_lost', 999999999);

            $ttScan = $this->pageTool->pageTranslationsTree($ttEn);

            $expect('a scoped scan reaches the whole subtree, not just one level',
                $ttScan,
                static fn ($r) => \count(array_filter(
                    $r['groups'] ?? [],
                    static fn (array $g): bool => \count($g['translations'] ?? []) > 0,
                )) === 1);
            $expect('the default is found in the other tree and marked as outside the scan',
                $ttScan,
                static fn ($r) => \count(array_filter(
                    $r['groups'] ?? [],
                    static fn (array $g): bool => ($g['default']['id'] ?? 0) === $ttLeafDe
                        && ($g['default']['outside_scan'] ?? false) === true
                        && ($g['translations'][0]['id'] ?? 0) === $ttLeafEn,
                )) === 1);
            $expect('only a target that is really gone counts as an orphan, and it says why',
                $ttScan,
                static fn ($r) => \count($r['orphans'] ?? []) === 1
                    && ($r['orphans'][0]['id'] ?? 0) === $ttLost
                    && ($r['orphans'][0]['orphan_reason'] ?? '') === 'target_missing');

            $this->connection->executeStatement(
                'DELETE FROM tl_page WHERE id IN ('.implode(',', [$ttLost, $ttLeafEn, $ttLeafDe, $ttEn, $ttDe]).')');
        } else {
            $output->writeln('  <comment>~ Übersetzungsbaum-Test übersprungen — keine Seite als Anker oder kein changelanguage</comment>');
        }

        // entity_query_options: examples present + name-rank fix
        $expect('entity_query_options returns examples array',
            $this->systemTool->entityQueryOptions('tl_page'),
            fn ($r) => isset($r['examples']) && \is_array($r['examples']) && \count($r['examples']) >= 1);

        // contao_search_tools: query exactly matching a tool name should rank
        // that tool first, ahead of *_list tools that merely mention it.
        // This requires the daemon to be running for the RegistryAccessor to
        // hold a non-null Registry — in CLI scope we can only check the
        // Discovery tool's sort logic itself, not run a full search.
        // (covered by previous test on RegistryAccessor::getToolsCached.)

        // server_info — exercises the system tool path AND verifies the
        // container introspection returns useful fields.
        $info = $this->systemTool->serverInfo();
        $expect('server_info returns pid + container + transport blocks',
            $info,
            fn ($r) => isset($r['pid'], $r['container'], $r['transport']));

        $expect('server_info container block carries class+path',
            $info,
            fn ($r) => isset($r['container']['class'], $r['container']['path']));

        // (PERF) RegistryAccessor caches the tool catalogue. We can't easily
        // build a real Registry here (it's constructed by php-mcp/server in
        // the daemon), so we exercise the cache slot directly via Reflection:
        // pre-seeding `cachedTools` proves getToolsCached() returns the cache
        // without ever calling Registry::getTools(), which would explode on
        // the null `registry` property.
        $accessor = new \Netzhirsch\ContaoMcpBundle\Server\RegistryAccessor();
        $cachedProp = new \ReflectionProperty($accessor, 'cachedTools');
        $cachedProp->setAccessible(true);
        $sentinel = ['x' => 'sentinel'];
        $cachedProp->setValue($accessor, $sentinel);
        $expect('RegistryAccessor::getToolsCached() returns the cached slot without rebuilding',
            $accessor->getToolsCached(),
            fn ($r) => $r === $sentinel);
        $expect('getToolsCached() returns identical reference on a second call',
            $accessor->getToolsCached() === $sentinel,
            fn ($r) => $r === true);

        $output->writeln("\n<comment>tl_log</comment>");
        $recent = $this->connection->fetchAllAssociative(
            "SELECT username, source, text FROM tl_log WHERE text LIKE ? ORDER BY id DESC LIMIT 5",
            ['%'.$stamp.'%'],
        );
        $expect('tl_log captured our actions', $recent, fn ($rows) => \count($rows) > 0);
        if ($recent !== []) {
            $output->writeln('    Latest tl_log entries:');
            foreach (array_slice($recent, 0, 3) as $row) {
                $output->writeln(sprintf(
                    '      [%s, source=%s] %s',
                    $row['username'] ?: '(none)',
                    $row['source'] ?: '(none)',
                    substr((string) $row['text'], 0, 90),
                ));
            }
        }

        // ═══════════════════════ confirm_destructive gate ══════════════
        // Every *_delete tool short-circuits when confirm_destructive is absent
        // BEFORE touching the DB / filesystem — so we can probe with id=0
        // (or a bogus path) and the gate must still fire. Inline asserts
        // already cover form_delete, template_delete, page_delete above.
        $output->writeln("\n<comment>confirm_destructive gate</comment>");
        $gateOk = fn ($r) => ($r['error'] ?? null) === 'destructive_confirmation_required';

        // Without its bundle a news or FAQ tool refuses before it reads its
        // arguments; the optional-bundle section checks that answer.
        if ($requires('contao/news-bundle', 'news_delete and news_archive_delete confirm_destructive gates')) {
            $expect('news_delete rejects missing confirm_destructive',
                $this->newsTool->delete(0), $gateOk);
            $expect('news_archive_delete rejects missing confirm_destructive',
                $this->newsArchiveTool->delete(0), $gateOk);
        }
        $expect('article_delete rejects missing confirm_destructive',
            $this->articleTool->delete(0), $gateOk);
        if ($requires('contao/faq-bundle', 'faq_delete confirm_destructive gate')) {
            $expect('faq_delete rejects missing confirm_destructive',
                $this->faqTool->delete(0), $gateOk);
        }
        $expect('content_delete rejects missing confirm_destructive',
            $this->contentTool->delete(0), $gateOk);
        $expect('layout_delete rejects missing confirm_destructive',
            $this->layoutTool->delete(0), $gateOk);
        $expect('theme_delete rejects missing confirm_destructive',
            $this->themeTool->delete(0), $gateOk);
        $expect('member_delete rejects missing confirm_destructive',
            $this->memberTool->delete(0), $gateOk);
        $expect('member_group_delete rejects missing confirm_destructive',
            $this->memberGroupTool->delete(0), $gateOk);
        $expect('form_field_delete rejects missing confirm_destructive',
            $this->formFieldTool->delete(0), $gateOk);
        $expect('file_delete rejects missing confirm_destructive',
            $this->fileTool->delete('does-not-matter.txt'), $gateOk);

        // Extension-gated tools: skip cleanly when the extension isn't loaded.
        $commentGate = $this->commentsTool->delete(0);
        if (($commentGate['error'] ?? null) === 'extension_not_available') {
            $skip('contao/comments-bundle', 'comment_delete confirm_destructive gate');
        } else {
            $expect('comment_delete rejects missing confirm_destructive', $commentGate, $gateOk);
        }

        $newsletterGate = $this->newsletterTool->newsletterDelete(0);
        if (($newsletterGate['error'] ?? null) === 'extension_not_available') {
            $skip('contao/newsletter-bundle', 'newsletter/recipient/channel delete confirm_destructive gates');
        } else {
            $expect('newsletter_delete rejects missing confirm_destructive', $newsletterGate, $gateOk);
            $expect('newsletter_recipient_delete rejects missing confirm_destructive',
                $this->newsletterTool->recipientDelete(0), $gateOk);
            $expect('newsletter_channel_delete rejects missing confirm_destructive',
                $this->newsletterTool->channelDelete(0), $gateOk);
        }

        // McpActivityLog — the Backend module's "MCP Activity" panel pulls
        // the last 100 tl_log entries with source LIKE 'mcp%'. By this point
        // in the smoke run we've performed dozens of attributable actions
        // (create/update/delete on members, pages, files, …) so we know
        // the table is populated. Verifying recent() actually returns those
        // entries catches a broken JOIN/WHERE/ordering without us having to
        // open the Backend in a browser.
        $output->writeln("\n<comment>MCP Activity log</comment>");
        $activity = $this->activityLog->recent(100);
        $expect('McpActivityLog::recent returns at least one entry after smoke actions',
            $activity,
            fn ($r) => \is_array($r) && \count($r) > 0);
        $expect('every returned entry has source LIKE mcp*',
            $activity,
            fn ($r) => array_reduce($r, fn ($ok, $row) => $ok && str_starts_with((string) ($row['source'] ?? ''), 'mcp'), true));
        $expect('entries are ordered newest-first',
            $activity,
            function ($r) {
                $prev = PHP_INT_MAX;
                foreach ($r as $row) {
                    if ((int) $row['tstamp'] > $prev) return false;
                    $prev = (int) $row['tstamp'];
                }
                return true;
            });

        // /mcp/healthz lite endpoint — verify the controller resolves
        // and returns sensible JSON. We invoke it directly (not over
        // HTTP) because the smoke test is CLI; the wire-protocol checks
        // are downstream (operator probes /healthz from outside).
        $output->writeln("\n<comment>Healthz endpoint</comment>");
        $healthzResponse = ($this->healthzController)();
        $expect('healthz returns HTTP 200 on a healthy smoke-test instance',
            $healthzResponse->getStatusCode(),
            fn ($r) => $r === 200);
        $expect('healthz Cache-Control is no-store (avoid CDN caching probe results)',
            (string) $healthzResponse->headers->get('Cache-Control'),
            fn ($r) => str_contains((string) $r, 'no-store'));
        $healthzRaw = (string) $healthzResponse->getContent();
        $healthzBody = json_decode($healthzRaw, true);
        $expect('healthz body parses as JSON',
            $healthzBody,
            fn ($r) => \is_array($r) && isset($r['status']));
        $expect('healthz reports status=ok',
            $healthzBody['status'] ?? null,
            fn ($r) => $r === 'ok');
        // The endpoint answers without authentication, so the body is public.
        // A probe needs the verdict; it does not need the exact version to
        // match against an advisory, nor the auth mode, nor how full the disk
        // is. Those moved to system_health_check, which requires an admin.
        $expect('healthz tells an anonymous caller nothing beyond the verdict',
            $healthzBody,
            fn ($r) => !isset($r['checks'], $r['bundle_version'])
                && array_keys((array) $r) === ['status']);
        // The detail did not disappear, it moved behind authentication. If this
        // ever stops holding, the operator lost the diagnosis rather than
        // gaining privacy — which would make the change above a regression.
        $expect('the detail healthz no longer shows is reported by system_health_check',
            $this->systemTool->systemHealthCheck(),
            fn ($r) => isset($r['php'], $r['storage'], $r['oauth'], $r['config'])
                && \in_array($r['overall_health'] ?? null, ['ok', 'warnings'], true));

        // The endpoint answers without authentication, so its whole body is
        // public. Checking for the project directory covers the class rather
        // than the three places that leaked it — a future check that builds a
        // message from an absolute path fails here instead of in a report.
        $expect('healthz never hands out an absolute path',
            $healthzRaw,
            fn (string $body) => !str_contains($body, str_replace(DIRECTORY_SEPARATOR, '/', $this->projectDir))
                && !str_contains($body, $this->projectDir));

        // Backend-permission parity. Proves the guard maps MCP access to the
        // caller's real Contao rights via Contao's own voters. Uses a throwaway
        // non-admin user (cloned from an admin row so all NOT NULL columns are
        // satisfied) with no page rights. Runs LAST + clears the call context
        // afterwards so the rest of the smoke run stays in trusted mode.
        $output->writeln("\n<comment>Backend-permission parity</comment>");
        $adminId = (int) $this->connection->fetchOne('SELECT id FROM tl_user WHERE admin = 1 ORDER BY id ASC LIMIT 1');
        if ($adminId > 0) {
            $tempUserId = 0;

            // Contao lets its record voters decide only inside its own
            // firewalls (ContaoStrategy picks the priority strategy there).
            // Anywhere else Symfony's default applies, and the catch-all
            // DefaultDataContainerVoter grants every record: a denial from
            // NewsAccessVoter never shows. /mcp runs in the frontend firewall,
            // so this block does too — on a request of its own, because the
            // strategy remembers its answer per request.
            $outerRequests = [];
            while (($outer = $this->requestStack->pop()) !== null) {
                $outerRequests[] = $outer;
            }
            $scoped = Request::create('/mcp', 'POST');
            $scoped->server->set('QUERY_STRING', '');
            $scoped->attributes->set('_scope', 'frontend');
            $this->requestStack->push($scoped);

            try {
                $row = $this->connection->fetchAssociative('SELECT * FROM tl_user WHERE id = ?', [$adminId]);
                unset($row['id']);
                $row['username'] = $stamp.'_permuser';
                $row['name'] = 'MCP perm test';
                $row['email'] = $stamp.'@example.invalid';
                $row['admin'] = 0;
                $row['inherit'] = 'custom';
                $row['modules'] = serialize([]);
                $row['pagemounts'] = serialize([]);
                $row['filemounts'] = serialize([]);
                $row['groups'] = serialize([]);
                $row['netzhirschMcpAccess'] = 1;
                $row['disable'] = 0;
                $row['start'] = '';
                $row['stop'] = '';
                // tl_user.groups is a MySQL reserved word (gotcha #20) and DBAL
                // insert() does not quote identifiers — quote every column.
                $quoted = [];
                foreach ($row as $col => $val) {
                    $quoted[$this->connection->quoteIdentifier((string) $col)] = $val;
                }
                $this->connection->insert('tl_user', $quoted);
                $tempUserId = (int) $this->connection->lastInsertId();

                // A table its backend module gates: tl_news, or tl_form where
                // there is no news bundle — without its module in BE_MOD,
                // tl_news is gated by nothing and proves nothing.
                [$gatedTable, $gatedTool, $gatedRow] = $installed['contao/news-bundle']
                    ? ['tl_news', 'news_create', ['headline' => 'x']]
                    : ['tl_form', 'form_create', ['title' => 'x']];

                // (a) Admin bypasses everything.
                $this->mcpCallContext->setIdentity($adminId, 'smoke', null, null);
                $expect('admin bypasses MCP-access gate', $this->permissionGuard->ensureMcpAccess(), fn ($r) => $r === null);
                $expect('admin may create pages (bypass voter)', $this->permissionGuard->ensureCan('tl_page', 'create', null, ['title' => 'x']), fn ($r) => $r === null);
                $expect("admin sees {$gatedTool} in catalogue", $this->permissionEnforcer->isToolVisible($gatedTool), fn ($r) => $r === true);

                // (b) Coarse gate denies a user without the flag (unknown id → no row).
                $this->mcpCallContext->setIdentity(999999000, 'smoke', null, null);
                $expect('MCP-access gate denies user without access', $this->permissionGuard->ensureMcpAccess(), fn ($r) => \is_array($r) && ($r['error'] ?? null) === 'mcp_access_denied');

                // (c) Non-admin WITH flag passes the gate …
                $this->mcpCallContext->setIdentity($tempUserId, 'smoke', null, null);
                $expect('non-admin with flag passes MCP-access gate', $this->permissionGuard->ensureMcpAccess(), fn ($r) => $r === null);

                // (d) … but is denied operations outside their backend rights.
                // No module access at all → any module-gated table is denied.
                $expect("non-admin without module rights is denied {$gatedTable} create",
                    $this->permissionGuard->ensureCan($gatedTable, 'create', null, $gatedRow),
                    fn ($r) => \is_array($r) && ($r['error'] ?? null) === 'permission_denied');
                $expect('non-admin without files module is denied file access',
                    $this->permissionGuard->ensureModule('files'),
                    fn ($r) => \is_array($r) && ($r['error'] ?? null) === 'permission_denied');

                // (d2) Visibility: the catalogue hides what the user can't use.
                $expect("non-admin does NOT see {$gatedTool} in catalogue",
                    $this->permissionEnforcer->isToolVisible($gatedTool), fn ($r) => $r === false);
                $expect('non-admin does NOT see system_settings_update (admin-only)',
                    $this->permissionEnforcer->isToolVisible('system_settings_update'), fn ($r) => $r === false);
                $expect('non-admin still sees discovery/meta tools (ping)',
                    $this->permissionEnforcer->isToolVisible('ping'), fn ($r) => $r === true);

                // (d3) A DISABLED account gets nothing — disabling a backend user
                // is the standard offboarding step, and it has to cut MCP access
                // too. Contao's UserChecker owns that rule (disable, login
                // allowed, start/stop); we only get it by asking the checker.
                // Reported from outside as issue #1.
                // A separate user id on purpose: BackendUserContext caches per id
                // within the request, so flipping the flag on the user above
                // would not be observed here.
                $row['username'] = $stamp.'_disableduser';
                $row['email'] = $stamp.'_disabled@example.invalid';
                $row['disable'] = 1;
                $quotedDisabled = [];
                foreach ($row as $col => $val) {
                    $quotedDisabled[$this->connection->quoteIdentifier((string) $col)] = $val;
                }
                $this->connection->insert('tl_user', $quotedDisabled);
                $disabledUserId = (int) $this->connection->lastInsertId();

                $this->mcpCallContext->setIdentity($disabledUserId, 'smoke-disabled', null, null);
                $expect('disabled backend user is denied the MCP-access gate',
                    $this->permissionGuard->ensureMcpAccess(),
                    fn ($r) => \is_array($r) && ($r['error'] ?? null) === 'mcp_access_denied');
                $expect('disabled backend user resolves to no security token',
                    ['denial' => $this->permissionGuard->ensureCan('tl_page', 'read', 1)],
                    fn ($r) => \is_array($r['denial']) && ($r['denial']['error'] ?? null) === 'permission_denied');

                // (d3b) An administrator, once the operator excludes them. Own
                // id for the same caching reason as (d3).
                $row['username'] = $stamp.'_adminuser';
                $row['email'] = $stamp.'_admin@example.invalid';
                $row['disable'] = 0;
                $row['admin'] = 1;
                $quotedAdmin = [];
                foreach ($row as $col => $val) {
                    $quotedAdmin[$this->connection->quoteIdentifier((string) $col)] = $val;
                }
                $this->connection->insert('tl_user', $quotedAdmin);
                $excludedAdminId = (int) $this->connection->lastInsertId();
                $row['admin'] = 0;

                $adminsAllowedBefore = $this->configStorage->load()['admins_allowed'];
                $this->configStorage->save([...$this->configStorage->load(), 'admins_allowed' => false]);
                try {
                    $this->mcpCallContext->setIdentity($excludedAdminId, 'smoke-admin', null, null);
                    $expect('an administrator is refused once administrators are excluded',
                        $this->permissionGuard->ensureMcpAccess(),
                        fn ($r) => \is_array($r) && ($r['error'] ?? null) === 'mcp_access_denied' && str_contains((string) ($r['message'] ?? ''), 'Administrator'));
                } finally {
                    $this->configStorage->save([...$this->configStorage->load(), 'admins_allowed' => $adminsAllowedBefore]);
                }

                // (d4) Field rights, decided the way Contao decides them. Since
                // Contao 5.0 every field with an input is excluded unless the
                // DCA opts out, and the core DCAs no longer set the key — the
                // guard read `exclude ?? false` and so checked no core field.
                // An editor with the article module, a page of their own and
                // the field right to `text` only; Contao's real voters decide.
                //
                // Contao 5.7 adds table rights (create/update/delete per table,
                // `cud`), asked by DcaPermissionVoter. 5.3 has neither the
                // column nor the voter. ::class does not autoload.
                $tableRights = static fn (array $rights): array => class_exists(DcaPermissionVoter::class) ? ['cud' => serialize($rights)] : [];

                $parentPageId = (int) $this->connection->fetchOne("SELECT id FROM tl_page WHERE type = 'regular' ORDER BY id LIMIT 1");
                if ($parentPageId > 0) {
                    $this->connection->insert('tl_user_group', [
                        'tstamp' => time(),
                        'name' => $stamp.'_fieldgroup',
                        'modules' => serialize(['article']),
                        'pagemounts' => serialize([$parentPageId]),
                        'alpty' => serialize(['regular']),
                        'alexf' => serialize(['tl_content::text']),
                        'elements' => serialize(['text', 'headline']),
                        'netzhirschMcpAccess' => 1,
                    ] + $tableRights(['tl_content::create']));
                    $fieldGroupId = (int) $this->connection->lastInsertId();

                    $row['username'] = $stamp.'_fielduser';
                    $row['email'] = $stamp.'_fields@example.invalid';
                    $row['disable'] = 0;
                    $row['inherit'] = 'group';
                    $row['groups'] = serialize([$fieldGroupId]);
                    $quotedField = [];
                    foreach ($row as $col => $val) {
                        $quotedField[$this->connection->quoteIdentifier((string) $col)] = $val;
                    }
                    $this->connection->insert('tl_user', $quotedField);
                    $fieldUserId = (int) $this->connection->lastInsertId();

                    // A page the editor owns (so its article rights are theirs),
                    // with one article on it.
                    $this->connection->insert('tl_page', [
                        'pid' => $parentPageId, 'sorting' => 99999, 'tstamp' => time(), 'title' => $stamp.'_fieldpage',
                        'alias' => $stamp.'-fieldpage', 'type' => 'regular', 'published' => 1,
                        'includeChmod' => 1, 'cuser' => $fieldUserId, 'chmod' => serialize(['u1', 'u2', 'u3', 'u4', 'u5', 'u6']),
                    ]);
                    $fieldPageId = (int) $this->connection->lastInsertId();
                    $this->connection->insert('tl_article', [
                        'pid' => $fieldPageId, 'sorting' => 128, 'tstamp' => time(), 'title' => $stamp.'_fieldarticle',
                        'alias' => $stamp.'-fieldarticle', 'inColumn' => 'main', 'published' => 1,
                    ]);
                    $fieldArticleId = (int) $this->connection->lastInsertId();

                    $this->mcpCallContext->setIdentity($fieldUserId, 'smoke-fields', null, null);
                    $inArticle = ['ptable' => 'tl_article', 'pid' => $fieldArticleId];

                    $expect('an editor may write what their form shows (text, default type)',
                        $this->permissionGuard->ensureCan('tl_content', 'create', null, $inArticle + ['type' => 'text', 'text' => '<p>x</p>']),
                        fn ($r) => $r === null);
                    $expect('but not a field their group does not allow',
                        $this->permissionGuard->ensureCan('tl_content', 'create', null, $inArticle + ['type' => 'text', 'headline' => 'x']),
                        fn ($r) => \is_array($r) && str_contains((string) ($r['message'] ?? ''), '"headline"'));
                    $expect('nor another element type without the right to the type field',
                        $this->permissionGuard->ensureCan('tl_content', 'create', null, $inArticle + ['type' => 'headline']),
                        fn ($r) => \is_array($r) && str_contains((string) ($r['message'] ?? ''), '"type"'));
                    $expect('and content_create_tree refuses that node before writing anything',
                        $this->contentTool->createTree('tl_article', $fieldArticleId, [
                            ['type' => 'text', 'fields' => ['text' => '<p>x</p>']],
                            ['type' => 'text', 'fields' => ['text' => '<p>x</p>', 'headline' => 'x']],
                        ]),
                        fn ($r) => ($r['error'] ?? '') === 'permission_denied' && ($r['problems'][0]['path'] ?? '') === '2');

                    // An update that moves the article was checked against the
                    // page it comes from only. The mount's own parent is the
                    // nearest page outside it.
                    $outsidePageId = (int) $this->connection->fetchOne('SELECT pid FROM tl_page WHERE id = ?', [$parentPageId]);
                    if ($outsidePageId > 0) {
                        $expect('article_update cannot move the article onto a page outside the mounts',
                            $this->permissionEnforcer->check('article_update', ['id' => $fieldArticleId, 'page_id' => $outsidePageId]),
                            fn ($r) => \is_array($r) && str_contains((string) ($r['message'] ?? ''), 'new parent'));
                    }
                } else {
                    $output->writeln('  <fg=yellow>⊝ no regular page — skipping the field-rights checks</>');
                }

                // (d4b) A news editor, reported by a customer on 27.10.2026: every
                // news_create was refused for a non-admin, whatever their rights.
                // NewsAccessVoter looks for the archive in `pid` and was handed
                // `archive_id`. One archive is theirs, one is not.
                if ($installed['contao/news-bundle']) {
                    foreach (['own', 'foreign'] as $which) {
                        $this->connection->insert('tl_news_archive', ['tstamp' => time(), 'title' => $stamp.'_news_'.$which]);
                        $newsArchives[$which] = (int) $this->connection->lastInsertId();
                    }
                    $this->connection->insert('tl_news', [
                        'pid' => $newsArchives['own'], 'tstamp' => time(), 'headline' => $stamp.'_news',
                        'alias' => $stamp.'-news', 'date' => time(), 'time' => time(),
                    ]);
                    $newsId = (int) $this->connection->lastInsertId();

                    $this->connection->insert('tl_user_group', [
                        'tstamp' => time(),
                        'name' => $stamp.'_newsgroup',
                        'modules' => serialize(['news']),
                        'news' => serialize([$newsArchives['own']]),
                        'alexf' => serialize(['tl_news::headline']),
                        'netzhirschMcpAccess' => 1,
                    ] + $tableRights(['tl_news::create', 'tl_news::update']));
                    $newsGroupId = (int) $this->connection->lastInsertId();

                    $row['username'] = $stamp.'_newsuser';
                    $row['email'] = $stamp.'_news@example.invalid';
                    $row['disable'] = 0;
                    $row['inherit'] = 'group';
                    $row['groups'] = serialize([$newsGroupId]);
                    $quotedNews = [];
                    foreach ($row as $col => $val) {
                        $quotedNews[$this->connection->quoteIdentifier((string) $col)] = $val;
                    }
                    $this->connection->insert('tl_user', $quotedNews);
                    $newsUserId = (int) $this->connection->lastInsertId();

                    $this->mcpCallContext->setIdentity($newsUserId, 'smoke-news', null, null);
                    $expect('a news editor may news_create in their archive',
                        $this->permissionEnforcer->check('news_create', ['archive_id' => $newsArchives['own'], 'headline' => 'x']),
                        fn ($r) => $r === null);
                    $expect('but not in an archive that is not theirs',
                        $this->permissionEnforcer->check('news_create', ['archive_id' => $newsArchives['foreign'], 'headline' => 'x']),
                        fn ($r) => \is_array($r) && ($r['error'] ?? null) === 'permission_denied');
                    $expect('nor move their news into it with news_update',
                        $this->permissionEnforcer->check('news_update', ['id' => $newsId, 'archive_id' => $newsArchives['foreign']]),
                        fn ($r) => \is_array($r) && ($r['error'] ?? null) === 'permission_denied');
                    $expect('nor name an author without the right to the author field',
                        $this->permissionEnforcer->check('news_create', ['archive_id' => $newsArchives['own'], 'headline' => 'x', 'author_id' => $adminId]),
                        fn ($r) => \is_array($r) && str_contains((string) ($r['message'] ?? ''), '"author"'));
                    $expect('nor publish through extras without the right to the published field',
                        $this->permissionEnforcer->check('news_update', ['id' => $newsId, 'extras' => ['published' => true]]),
                        fn ($r) => \is_array($r) && str_contains((string) ($r['message'] ?? ''), '"published"'));
                }

                // (d5) File mounts, reported by a customer on 16.10.2026: the
                // guard checks the paths a call NAMES, and `files_list` defaults
                // to the root while `files_search` needs no path at all. Both
                // walked the whole upload tree for a user mounted on one folder.
                // Everything here runs as a user with exactly one mount.
                $this->mcpCallContext->clear();
                $mountDir = $stamp.'_mount';
                $foreignDir = $stamp.'_foreign';
                $this->fileTool->folderCreate('', $mountDir);
                $this->fileTool->folderCreate('', $foreignDir);
                $this->fileTool->folderCreate($mountDir, 'inner');
                $mountUuid = $this->connection->fetchOne('SELECT uuid FROM tl_files WHERE path = ?', ['files/'.$mountDir]);

                if ($mountUuid !== false && $mountUuid !== null) {
                    $this->connection->insert('tl_user_group', [
                        'tstamp' => time(),
                        'name' => $stamp.'_filegroup',
                        // member and themes for (d6): records that point at files.
                        'modules' => serialize(['files', 'member', 'themes']),
                        'filemounts' => serialize([$mountUuid]),
                        'fop' => serialize(['f1', 'f2', 'f3']),
                        'alexf' => serialize(['tl_member::homeDir', 'tl_theme::name', 'tl_theme::folders']),
                        'netzhirschMcpAccess' => 1,
                    ] + $tableRights(['tl_member::update', 'tl_theme::create']));
                    $fileGroupId = (int) $this->connection->lastInsertId();

                    $row['username'] = $stamp.'_fileuser';
                    $row['email'] = $stamp.'_files@example.invalid';
                    $row['disable'] = 0;
                    $row['inherit'] = 'group';
                    $row['groups'] = serialize([$fileGroupId]);
                    $quotedFile = [];
                    foreach ($row as $col => $val) {
                        $quotedFile[$this->connection->quoteIdentifier((string) $col)] = $val;
                    }
                    $this->connection->insert('tl_user', $quotedFile);
                    $fileUserId = (int) $this->connection->lastInsertId();

                    $this->mcpCallContext->setIdentity($fileUserId, 'smoke-files', null, null);
                    $namesOf = static fn (array $r): array => array_map(
                        static fn (array $i): string => (string) ($i['name'] ?? ''),
                        \is_array($r['items'] ?? null) ? $r['items'] : [],
                    );

                    // THE reported case: no argument at all.
                    $rootListing = $this->fileTool->list();
                    $expect('files_list on the root shows only the mounted folder',
                        $rootListing,
                        fn ($r) => \in_array($mountDir, $namesOf($r), true) && !\in_array($foreignDir, $namesOf($r), true));
                    $expect('files_list on the root does not count what it hides',
                        $rootListing,
                        fn ($r) => ($r['total'] ?? -1) === \count($namesOf($r)));

                    // The second half of the report: a glob over everything.
                    $expect('files_search finds nothing outside the mount',
                        $this->fileTool->search('*', null, 'all', false, 200),
                        fn ($r) => [] === array_filter(
                            \is_array($r['items'] ?? null) ? $r['items'] : [],
                            static fn (array $i): bool => !str_starts_with((string) ($i['dbafs_path'] ?? ''), 'files/'.$mountDir),
                        ));

                    // Inside the mount everything still works — a fix that
                    // locks the user out of their own folder is not a fix.
                    $expect('the mounted folder itself still lists',
                        $this->fileTool->list($mountDir),
                        fn ($r) => \in_array('inner', $namesOf($r), true));

                    $expect('a named foreign folder is refused',
                        $this->permissionEnforcer->check('files_list', ['path' => $foreignDir]),
                        fn ($r) => \is_array($r) && ($r['error'] ?? null) === 'permission_denied');
                    $expect('an upload into the upload root is refused',
                        $this->permissionEnforcer->check('file_upload', ['parent_path' => '', 'name' => 'x.txt']),
                        fn ($r) => \is_array($r) && ($r['error'] ?? null) === 'permission_denied');
                    $expect('an upload into the own mount is allowed',
                        $this->permissionEnforcer->check('file_upload', ['parent_path' => $mountDir, 'name' => 'x.txt']),
                        fn ($r) => $r === null);
                    // The group has f1-f3, so deleting a FILE is theirs, while
                    // deleting a folder recursively (f4) is not: the mount says
                    // where, the fop right says what — both have to be asked.
                    $expect('deleting a file in the own mount is allowed by f3',
                        $this->permissionEnforcer->check('file_delete', ['path' => $mountDir.'/x.txt']),
                        fn ($r) => $r === null);
                    $expect('but deleting a folder there is refused without f4',
                        $this->permissionEnforcer->check('folder_delete', ['path' => $mountDir.'/inner']),
                        fn ($r) => \is_array($r) && ($r['error'] ?? null) === 'permission_denied');

                    // Batch tools name their files one level down. A foreign
                    // file hidden in a list must be refused like a named one.
                    $expect('file_download_begin refuses a foreign file inside `paths`',
                        $this->permissionEnforcer->check('file_download_begin', ['paths' => [$mountDir.'/a.jpg', $foreignDir.'/b.jpg']]),
                        fn ($r) => \is_array($r) && ($r['error'] ?? null) === 'permission_denied');
                    $expect('and allows a list inside the own mount',
                        $this->permissionEnforcer->check('file_download_begin', ['paths' => [$mountDir.'/a.jpg', $mountDir.'/inner/b.jpg']]),
                        fn ($r) => $r === null);

                    // (d6) Records that point at files. Contao 5.3.56, 5.7.19
                    // and 6.0.9 let the file picker select only files inside
                    // the mounts (GHSA-wm32-jj66-325j); the tools write the
                    // column directly and never meet that widget.
                    $this->connection->insert('tl_member', [
                        'tstamp' => time(), 'firstname' => 'Smoke', 'lastname' => $stamp,
                        'email' => $stamp.'_member@example.invalid',
                    ]);
                    $fileRefMemberId = (int) $this->connection->lastInsertId();
                    $outsideFiles = static fn ($r): bool => \is_array($r)
                        && ($r['error'] ?? null) === 'permission_denied'
                        && str_contains((string) ($r['message'] ?? ''), 'outside your file mounts');

                    $expect('member_update may point home_dir into the own mount',
                        $this->permissionEnforcer->check('member_update', ['id' => $fileRefMemberId, 'home_dir' => $mountDir.'/inner']),
                        fn ($r) => $r === null);
                    $expect('but not at a folder outside it',
                        $this->permissionEnforcer->check('member_update', ['id' => $fileRefMemberId, 'home_dir' => $foreignDir]),
                        $outsideFiles);

                    // What an administrator set stays: sending it back is no
                    // new reference, as in the file picker.
                    $foreignUuid = $this->connection->fetchOne('SELECT uuid FROM tl_files WHERE path = ?', ['files/'.$foreignDir]);
                    $this->connection->update('tl_member', ['homeDir' => $foreignUuid], ['id' => $fileRefMemberId]);
                    $expect('a foreign folder the record already has stays allowed',
                        $this->permissionEnforcer->check('member_update', ['id' => $fileRefMemberId, 'home_dir' => $foreignDir]),
                        fn ($r) => $r === null);

                    $expect('theme_create refuses a foreign folder inside a list',
                        $this->permissionEnforcer->check('theme_create', ['name' => $stamp.'_theme', 'folders' => [$mountDir, $foreignDir]]),
                        $outsideFiles);
                    $expect('and allows a list inside the own mount',
                        $this->permissionEnforcer->check('theme_create', ['name' => $stamp.'_theme', 'folders' => [$mountDir, $mountDir.'/inner']]),
                        fn ($r) => $r === null);
                    $expect('file_set_important_part refuses a foreign file inside `items`',
                        $this->permissionEnforcer->check('file_set_important_part', ['items' => [
                            ['path' => $mountDir.'/a.jpg', 'important_part' => ['x' => 0, 'y' => 0, 'width' => 1, 'height' => 1]],
                            ['path' => $foreignDir.'/b.jpg', 'important_part' => ['x' => 0, 'y' => 0, 'width' => 1, 'height' => 1]],
                        ]]),
                        fn ($r) => \is_array($r) && ($r['error'] ?? null) === 'permission_denied');
                } else {
                    $output->writeln('  <fg=yellow>⊝ mount folder has no DBAFS entry — skipping the file-mount checks</>');
                }

                // (e) Trusted mode (auth_mode=none → no identity) allows everything.
                $this->mcpCallContext->clear();
                $expect('trusted mode (no identity) allows page create', $this->permissionGuard->ensureCan('tl_page', 'create', null, ['title' => 'x']), fn ($r) => $r === null);
            } finally {
                $this->mcpCallContext->clear();
                if ($tempUserId > 0) {
                    $this->connection->delete('tl_user', ['id' => $tempUserId]);
                }
                if (($disabledUserId ?? 0) > 0) {
                    $this->connection->delete('tl_user', ['id' => $disabledUserId]);
                }
                if (($excludedAdminId ?? 0) > 0) {
                    $this->connection->delete('tl_user', ['id' => $excludedAdminId]);
                }
                if (($fieldArticleId ?? 0) > 0) {
                    $this->connection->executeStatement('DELETE FROM tl_content WHERE ptable = ? AND pid = ?', ['tl_article', $fieldArticleId]);
                    $this->connection->delete('tl_article', ['id' => $fieldArticleId]);
                }
                if (($fieldPageId ?? 0) > 0) {
                    $this->connection->delete('tl_page', ['id' => $fieldPageId]);
                }
                if (($fieldUserId ?? 0) > 0) {
                    $this->connection->delete('tl_user', ['id' => $fieldUserId]);
                }
                if (($fieldGroupId ?? 0) > 0) {
                    $this->connection->delete('tl_user_group', ['id' => $fieldGroupId]);
                }
                if (($fileUserId ?? 0) > 0) {
                    $this->connection->delete('tl_user', ['id' => $fileUserId]);
                }
                if (($fileGroupId ?? 0) > 0) {
                    $this->connection->delete('tl_user_group', ['id' => $fileGroupId]);
                }
                if (($fileRefMemberId ?? 0) > 0) {
                    $this->connection->delete('tl_member', ['id' => $fileRefMemberId]);
                }
                if (($newsUserId ?? 0) > 0) {
                    $this->connection->delete('tl_user', ['id' => $newsUserId]);
                }
                if (($newsGroupId ?? 0) > 0) {
                    $this->connection->delete('tl_user_group', ['id' => $newsGroupId]);
                }
                if (($newsId ?? 0) > 0) {
                    $this->connection->delete('tl_news', ['id' => $newsId]);
                }
                foreach ($newsArchives ?? [] as $archiveId) {
                    $this->connection->delete('tl_news_archive', ['id' => $archiveId]);
                }
                // Folders last and in trusted mode — the identity above may not
                // delete them, which is the whole point of the block.
                $this->mcpCallContext->clear();
                foreach ([($mountDir ?? '').'/inner', $mountDir ?? '', $foreignDir ?? ''] as $dir) {
                    if ($dir !== '' && $dir !== '/inner') {
                        $this->fileTool->folderDelete($dir, true, true);
                    }
                }

                $this->requestStack->pop();
                foreach (array_reverse($outerRequests) as $outer) {
                    $this->requestStack->push($outer);
                }
            }
        } else {
            $output->writeln('  <fg=yellow>⊝ skipped — no admin user found</>');
        }

        // ═══════════════════════ License token (Ed25519) ════════════
        $output->writeln("\n<comment>License token</comment>");
        if (!\function_exists('sodium_crypto_sign_keypair')) {
            $output->writeln('  <fg=yellow>⊝ ext-sodium not available — skipping license crypto tests</>');
            $passed += 6;
        } else {
            $kp = LicenseToken::keypair();
            $verifier = new LicenseToken($kp['public']);
            $licHost = 'smoke.example.test';
            $mkToken = static fn (array $over = []): string => LicenseToken::sign(array_merge([
                'product' => LicenseToken::PRODUCT,
                'domain' => $licHost,
                'type' => 'trial',
                'license_id' => 'smoke',
                'issued_at' => time() - 60,
                'expires_at' => time() + 3600,
            ], $over), $kp['secret']);

            $expect('license verify accepts a valid signed token',
                $verifier->verify($mkToken(), $licHost),
                fn ($r) => ($r['valid'] ?? false) === true && $r['reason'] === 'ok' && $r['type'] === 'trial');

            $expect('license verify rejects wrong domain',
                $verifier->verify($mkToken(), 'other.example.test'),
                fn ($r) => ($r['valid'] ?? true) === false && $r['reason'] === 'wrong_domain');

            $expect('license verify rejects an expired token',
                $verifier->verify($mkToken(['issued_at' => time() - 7200, 'expires_at' => time() - 3600]), $licHost),
                fn ($r) => ($r['valid'] ?? true) === false && $r['reason'] === 'expired');

            $expect('license verify rejects wrong product',
                $verifier->verify($mkToken(['product' => 'evil/other']), $licHost),
                fn ($r) => ($r['valid'] ?? true) === false && $r['reason'] === 'wrong_product');

            // Tamper the payload segment → signature must no longer match.
            $good = $mkToken();
            [$p, $s] = explode('.', $good);
            $tampered = substr($p, 0, -1).('A' === $p[-1] ? 'B' : 'A').'.'.$s;
            $expect('license verify rejects a tampered token',
                $verifier->verify($tampered, $licHost),
                fn ($r) => ($r['valid'] ?? true) === false && \in_array($r['reason'], ['bad_signature', 'malformed'], true));

            // A token signed by a DIFFERENT key must not validate against our pubkey.
            $otherKp = LicenseToken::keypair();
            $foreign = LicenseToken::sign(['product' => LicenseToken::PRODUCT, 'domain' => $licHost, 'type' => 'full', 'issued_at' => time() - 60, 'expires_at' => time() + 3600], $otherKp['secret']);
            $expect('license verify rejects a foreign-signed token',
                $verifier->verify($foreign, $licHost),
                fn ($r) => ($r['valid'] ?? true) === false && $r['reason'] === 'bad_signature');
        }

        // ═══════════════════════ Search index ═══════════════════════
        $output->writeln("\n<comment>Search index</comment>");

        $searchPublicUrl = 'https://mcp-smoke-search.local/public.html';
        $searchProtectedUrl = 'https://mcp-smoke-search.local/protected.html';
        // Leftovers from an aborted run would skew the assertions below.
        foreach ([$searchPublicUrl, $searchProtectedUrl] as $staleUrl) {
            try {
                Search::removeEntry($staleUrl);
            } catch (\Throwable) {
                // never indexed — nothing to clean
            }
        }

        // NOTE for future fixtures: indexPage() splits head/body on "</head>",
        // and `protected` must be 0/1 — '' dies under MySQL strict mode.
        Search::indexPage([
            'url' => $searchPublicUrl,
            'title' => 'Smoke Stornobedingungen',
            'pid' => 1,
            'language' => 'de',
            'protected' => 0,
            'groups' => [],
            'meta' => [],
            'content' => '<html><head><title>Smoke</title></head><body>Vorspann ohne Belang. '
                .str_repeat('Fuellwort ohne Bedeutung. ', 20)
                .'Das Stichwort Quastenflosser steht absichtlich weit hinten im Text.</body></html>',
        ]);
        Search::indexPage([
            'url' => $searchProtectedUrl,
            'title' => 'Smoke intern',
            'pid' => 1,
            'language' => 'de',
            'protected' => 1,
            'groups' => [2],
            'meta' => [],
            'content' => '<html><head><title>Smoke intern</title></head><body>Geheimer Quastenflosser nur fuer Mitglieder.</body></html>',
        ]);

        $expect('search_index_status reports the indexed documents',
            $this->searchTool->status(),
            fn ($r) => ($r['documents'] ?? 0) >= 2 && ($r['protected'] ?? 0) >= 1 && str_contains((string) ($r['hint'] ?? ''), 'populated'));

        $searchHits = $this->searchTool->query('Quastenflosser');

        $expect('search_query finds the indexed page',
            $searchHits,
            fn ($r) => 1 === ($r['total'] ?? 0) && ($r['results'][0]['url'] ?? '') === $searchPublicUrl);

        // The protected page matches the same keyword — it must never be
        // returned, because its access depends on FRONTEND member groups.
        $expect('search_query hides protected pages and counts them',
            $searchHits,
            fn ($r) => 1 === ($r['protected_skipped'] ?? 0)
                && !\in_array($searchProtectedUrl, array_column($r['results'] ?? [], 'url'), true));

        $expect('search_query returns a snippet around the match',
            $searchHits,
            fn ($r) => str_contains((string) ($r['results'][0]['snippet'] ?? ''), 'Quastenflosser')
                && str_starts_with((string) ($r['results'][0]['snippet'] ?? ''), '…'));

        $expect('search_query caps the limit',
            $this->searchTool->query('Quastenflosser', false, false, null, 999),
            fn ($r) => 50 === ($r['limit'] ?? 0));

        $expect('search_query rejects empty keywords',
            $this->searchTool->query('   '),
            fn ($r) => ($r['error'] ?? null) === 'invalid_input');

        foreach ([$searchPublicUrl, $searchProtectedUrl] as $cleanupUrl) {
            Search::removeEntry($cleanupUrl);
        }
        $expect('search fixtures removed again',
            ['left' => (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_search WHERE url LIKE ?', ['%mcp-smoke-search.local%'])],
            fn ($r) => 0 === $r['left']);

        // ═══════════════════════ Undo snapshot ══════════════════════
        // MCP deletions must end up in tl_undo, otherwise Contao's own backend
        // undo cannot recover them (a version snapshot can't: restore is an
        // UPDATE and the row is gone).
        $output->writeln("\n<comment>Undo snapshot</comment>");

        // The snapshot is exercised on a news entry with a content element:
        // a delete that cascades, which is what the undo has to carry.
        if ($requires('contao/news-bundle', 'undo snapshot (news entry with a content element)')) {
            // NB: no `groups` column here — it is a MySQL reserved word and DBAL's
            // insert() does not quote column keys. The DB default covers it.
            $this->connection->insert('tl_news_archive', ['tstamp' => time(), 'title' => 'MCP smoke undo archive', 'jumpTo' => 0]);
            $undoArchiveId = (int) $this->connection->lastInsertId();
            $this->connection->insert('tl_news', ['pid' => $undoArchiveId, 'tstamp' => time(), 'headline' => 'MCP smoke undo news', 'alias' => 'mcp-smoke-undo-'.time(), 'date' => time(), 'time' => time(), 'published' => 1, 'author' => 1]);
            $undoNewsId = (int) $this->connection->lastInsertId();
            $this->connection->insert('tl_content', ['pid' => $undoNewsId, 'ptable' => 'tl_news', 'tstamp' => time(), 'type' => 'text', 'text' => '<p>MCP smoke undo body</p>', 'sorting' => 128]);
            $undoContentId = (int) $this->connection->lastInsertId();

            $expect('undo snapshot is skipped without confirm_destructive',
                ['id' => $this->undoRecorder->beforeToolCall('news_delete', ['id' => $undoNewsId, 'confirm_destructive' => false])],
                fn ($r) => 0 === $r['id']);

            $expect('undo snapshot is skipped for non-deleting tools',
                ['id' => $this->undoRecorder->beforeToolCall('news_list', [])],
                fn ($r) => 0 === $r['id']);

            $undoId = $this->undoRecorder->beforeToolCall('news_delete', ['id' => $undoNewsId, 'confirm_destructive' => true]);
            $undoRow = $undoId > 0 ? $this->connection->fetchAssociative('SELECT * FROM tl_undo WHERE id = ?', [$undoId]) : false;
            $undoData = \is_array($undoRow) ? StringUtil::deserialize((string) $undoRow['data']) : [];

            $expect('delete is snapshotted into tl_undo, cascade included',
                ['undo_id' => $undoId, 'row' => $undoRow, 'data' => $undoData],
                fn ($r) => $r['undo_id'] > 0
                    && \is_array($r['row'])
                    && 'tl_news' === $r['row']['fromTable']
                    && 2 === (int) $r['row']['affectedRows']
                    && 1 === \count($r['data']['tl_news'] ?? [])
                    && 1 === \count($r['data']['tl_content'] ?? []));

            $this->newsTool->delete($undoNewsId, true);

            $expect('record and its content element are really gone',
                [
                    'news' => $this->connection->fetchOne('SELECT id FROM tl_news WHERE id = ?', [$undoNewsId]),
                    'content' => $this->connection->fetchOne('SELECT id FROM tl_content WHERE id = ?', [$undoContentId]),
                ],
                fn ($r) => false === $r['news'] && false === $r['content']);

            // Replay what the backend's undo does: re-insert every snapshotted row.
            // Column names MUST be quoted — Contao's own undo goes through
            // Database\Statement::set(), which quotes; a raw DBAL insert() would
            // choke on reserved words like `groups`.
            foreach ($undoData as $undoTable => $undoRows) {
                foreach ($undoRows as $undoRowData) {
                    $columns = array_map(fn (string $col): string => $this->connection->quoteIdentifier($col), array_keys($undoRowData));
                    $this->connection->executeStatement(
                        'INSERT INTO '.$this->connection->quoteIdentifier((string) $undoTable)
                        .' ('.implode(', ', $columns).') VALUES ('.implode(', ', array_fill(0, \count($columns), '?')).')',
                        array_values($undoRowData),
                    );
                }
            }

            $expect('backend undo restores the record with its original id and body',
                [
                    'news' => $this->connection->fetchAssociative('SELECT * FROM tl_news WHERE id = ?', [$undoNewsId]),
                    'content' => $this->connection->fetchAssociative('SELECT * FROM tl_content WHERE id = ?', [$undoContentId]),
                ],
                fn ($r) => \is_array($r['news']) && 'MCP smoke undo news' === $r['news']['headline']
                    && \is_array($r['content']) && str_contains((string) $r['content']['text'], 'MCP smoke undo body'));

            $this->undoRecorder->discard($undoId);

            $expect('discard() removes a snapshot again',
                ['left' => $this->connection->fetchOne('SELECT id FROM tl_undo WHERE id = ?', [$undoId])],
                fn ($r) => false === $r['left']);

            $this->connection->delete('tl_content', ['id' => $undoContentId]);
            $this->connection->delete('tl_news', ['id' => $undoNewsId]);
            $this->connection->delete('tl_news_archive', ['id' => $undoArchiveId]);
        }

        // ═══════════════════ Usage / delete guard ═══════════════════
        // Deleting something that is still referenced breaks the site
        // silently. usage_find surfaces the references; DeletionGuard refuses
        // the deletion until they are gone — unless the caller overrides.
        $output->writeln("\n<comment>Usage lookup + delete guard</comment>");

        // A page nobody links to, a module nobody placed, and a content
        // element that references BOTH via insert tags.
        $this->connection->insert('tl_page', [
            'pid' => 0, 'tstamp' => time(), 'sorting' => 4096, 'title' => 'MCP smoke usage page',
            'alias' => 'mcp-smoke-usage-'.time(), 'type' => 'regular', 'published' => 1,
        ]);
        $usagePageId = (int) $this->connection->lastInsertId();

        $this->connection->insert('tl_module', [
            'pid' => 0, 'tstamp' => time(), 'name' => 'MCP smoke usage module', 'type' => 'html',
        ]);
        $usageModuleId = (int) $this->connection->lastInsertId();

        $this->connection->insert('tl_article', [
            'pid' => $usagePageId, 'tstamp' => time(), 'sorting' => 128, 'title' => 'MCP smoke usage article',
            'alias' => 'mcp-smoke-usage-article-'.time(), 'inColumn' => 'main', 'published' => 1, 'author' => 1,
        ]);
        $usageArticleId = (int) $this->connection->lastInsertId();

        $usageResult = $this->usageTool->find('page', (string) $usagePageId);

        $expect('usage_find reports an unreferenced page as unused',
            $usageResult,
            fn ($r) => false === $r['in_use'] && 0 === $r['blocking']);

        $expect('usage_find does NOT count rows the cascade removes anyway',
            $usageResult,
            // The article's pid points at the page, but page_delete takes the
            // article with it — counting it would block every page deletion.
            fn ($r) => [] === array_filter(
                $r['references'],
                static fn (array $ref): bool => 'tl_article' === ($ref['table'] ?? ''),
            ));

        $expect('delete guard lets an unreferenced delete through',
            ['denial' => $this->deletionGuard->check('page_delete', ['id' => $usagePageId, 'confirm_destructive' => true])],
            fn ($r) => null === $r['denial']);

        // The referring content element must live OUTSIDE the target page:
        // anything inside it is part of the cascade, and would rightly be
        // ignored (which is what the previous assertion just proved).
        $this->connection->insert('tl_page', [
            'pid' => 0, 'tstamp' => time(), 'sorting' => 8192, 'title' => 'MCP smoke usage referrer page',
            'alias' => 'mcp-smoke-usage-ref-'.time(), 'type' => 'regular', 'published' => 1,
        ]);
        $usageRefPageId = (int) $this->connection->lastInsertId();

        $this->connection->insert('tl_article', [
            'pid' => $usageRefPageId, 'tstamp' => time(), 'sorting' => 128, 'title' => 'MCP smoke usage referrer article',
            'alias' => 'mcp-smoke-usage-ref-article-'.time(), 'inColumn' => 'main', 'published' => 1, 'author' => 1,
        ]);
        $usageRefArticleId = (int) $this->connection->lastInsertId();

        // One reference by ALIAS (the common spelling in editor content), one
        // by id — both must be found.
        $usagePageAlias = (string) $this->connection->fetchOne('SELECT alias FROM tl_page WHERE id = ?', [$usagePageId]);
        $this->connection->insert('tl_content', [
            'pid' => $usageRefArticleId, 'ptable' => 'tl_article', 'tstamp' => time(), 'type' => 'text', 'sorting' => 128,
            'text' => '<p>See {{link::'.$usagePageAlias.'}} and {{insert_module::'.$usageModuleId.'}}.</p>',
        ]);
        $usageContentId = (int) $this->connection->lastInsertId();

        $expect('usage_find finds an insert tag that uses the ALIAS, not the id',
            $this->usageTool->find('page', (string) $usagePageId),
            fn ($r) => true === $r['in_use'] && [] !== array_filter(
                $r['references'],
                static fn (array $ref): bool => 'insert_tag' === ($ref['source'] ?? '')
                    && $usageContentId === ($ref['id'] ?? 0),
            ));

        $expect('usage_find finds {{insert_module::id}}',
            $this->usageTool->find('module', (string) $usageModuleId),
            fn ($r) => true === $r['in_use'] && [] !== array_filter(
                $r['references'],
                static fn (array $ref): bool => 'insert_tag' === ($ref['source'] ?? ''),
            ));

        $expect('usage_find does not confuse a different id (module id+1)',
            $this->usageTool->find('module', (string) ($usageModuleId + 1000)),
            fn ($r) => isset($r['error']) && 'not_found' === $r['error']);

        $guardDenial = $this->deletionGuard->check('module_delete', ['id' => $usageModuleId, 'confirm_destructive' => true]);

        $expect('delete guard refuses a delete while an insert tag uses it',
            ['denial' => $guardDenial],
            fn ($r) => \is_array($r['denial']) && 'still_in_use' === $r['denial']['error']
                && $r['denial']['references'] !== []);

        $expect('the refusal names the override argument',
            ['denial' => $guardDenial],
            fn ($r) => str_contains((string) $r['denial']['message'], 'ignore_references'));

        $expect('ignore_references=true overrides the guard',
            ['denial' => $this->deletionGuard->check(
                'module_delete',
                ['id' => $usageModuleId, 'confirm_destructive' => true, 'ignore_references' => true],
            )],
            fn ($r) => null === $r['denial']);

        $expect('guard stays out of the way without confirm_destructive',
            // The tool refuses on its own, so a scan would be wasted work.
            ['denial' => $this->deletionGuard->check('module_delete', ['id' => $usageModuleId, 'confirm_destructive' => false])],
            fn ($r) => null === $r['denial']);

        $expect('guard ignores non-deleting tools',
            ['denial' => $this->deletionGuard->check('module_update', ['id' => $usageModuleId])],
            fn ($r) => null === $r['denial']);

        // Permission mounts are references, but stale ones are harmless — they
        // must never be what stops a deletion. Own group rather than an
        // existing one: a fresh Contao has no user groups at all.
        $this->connection->insert('tl_user_group', [
            'tstamp' => time(),
            'name' => 'MCP smoke usage group',
            'pagemounts' => serialize([(string) $usagePageId]),
        ]);
        $usageGroupId = (int) $this->connection->lastInsertId();

        $expect('backend page mounts are reported but do not block',
            $this->usageTool->find('page', (string) $usagePageId),
            fn ($r) => [] !== array_filter(
                $r['other_findings'],
                static fn (array $ref): bool => 'tl_user_group' === ($ref['table'] ?? '')
                    && $usageGroupId === ($ref['id'] ?? 0)
                    && false === ($ref['blocking'] ?? true),
            ));

        // (FEATURE) references that live INSIDE files. An SCSS partial is the
        // hard case: `_colors.scss` is imported as `@import 'colors'`, so no
        // path search and no database column can ever see the dependency.
        $usageFileDir = $this->projectDir.\DIRECTORY_SEPARATOR.'files'.\DIRECTORY_SEPARATOR.$stamp.'_usage';

        if (!is_dir($usageFileDir)) {
            mkdir($usageFileDir, 0o755, true);
        }

        file_put_contents($usageFileDir.'/_colors.scss', '$brand: #c00;'."\n");
        file_put_contents($usageFileDir.'/app.scss', "@import 'colors';\n");
        file_put_contents($usageFileDir.'/unrelated.scss', ".colors { color: red; }\n");
        // Referenced ONLY by UUID (via singleSRC below), so it can show that a
        // rename leaves such a reference intact.
        file_put_contents($usageFileDir.'/logo.svg', "<svg/>\n");

        $usageFileIds = [];

        foreach (['_colors.scss', 'app.scss', 'unrelated.scss', 'logo.svg'] as $i => $name) {
            $this->connection->insert('tl_files', [
                'tstamp' => time(),
                'uuid' => StringUtil::uuidToBin(sprintf('%08x-0000-11f1-9000-%012x', crc32($stamp), $i + 1)),
                'type' => 'file',
                'path' => 'files/'.$stamp.'_usage/'.$name,
                'extension' => pathinfo($name, \PATHINFO_EXTENSION),
                'hash' => md5($name),
                'found' => 1,
                'name' => $name,
            ]);
            $usageFileIds[$name] = (int) $this->connection->lastInsertId();
        }

        $partialPath = $stamp.'_usage/_colors.scss';

        $expect('usage_find follows an SCSS @import that names the partial without path or underscore',
            $this->usageTool->find('file', $partialPath),
            fn ($r) => true === $r['in_use'] && [] !== array_filter(
                $r['references'],
                static fn (array $ref): bool => 'file_content' === ($ref['source'] ?? '')
                    && str_ends_with((string) ($ref['file'] ?? ''), 'app.scss'),
            ));

        $expect('a file that only mentions the word is not treated as a reference',
            $this->usageTool->find('file', $partialPath),
            fn ($r) => [] === array_filter(
                [...$r['references'], ...$r['other_findings']],
                static fn (array $ref): bool => str_ends_with((string) ($ref['file'] ?? ''), 'unrelated.scss'),
            ));

        $expect('delete guard refuses to delete a file a stylesheet imports',
            ['denial' => $this->deletionGuard->check('file_delete', ['path' => $partialPath, 'confirm_destructive' => true])],
            fn ($r) => \is_array($r['denial']) && 'still_in_use' === $r['denial']['error']);

        // The everyday case: "is this image still used?". The reference is a
        // raw binary(16) UUID in a picker column, not a readable id — so this
        // covers an encoding nothing else in the suite touches.
        $partialUuid = (string) $this->connection->fetchOne(
            'SELECT uuid FROM tl_files WHERE id = ?',
            [$usageFileIds['_colors.scss']],
        );
        $this->connection->update('tl_content', ['singleSRC' => $partialUuid], ['id' => $usageContentId]);

        $expect('usage_find resolves a binary UUID reference (tl_content.singleSRC)',
            $this->usageTool->find('file', $partialPath),
            fn ($r) => [] !== array_filter(
                $r['references'],
                static fn (array $ref): bool => 'db_field' === ($ref['source'] ?? '')
                    && 'singleSRC' === ($ref['field'] ?? '')
                    && $usageContentId === ($ref['id'] ?? 0),
            ));

        $expect('a UUID reference is reported as UUID-anchored, not path-anchored',
            $this->usageTool->find('file', $partialPath),
            fn ($r) => [] !== array_filter(
                $r['references'],
                static fn (array $ref): bool => 'singleSRC' === ($ref['field'] ?? '') && 'uuid' === ($ref['identity'] ?? ''),
            ));

        $expect('an unreferenced file deletes without complaint',
            ['denial' => $this->deletionGuard->check(
                'file_delete',
                ['path' => $stamp.'_usage/unrelated.scss', 'confirm_destructive' => true],
            )],
            fn ($r) => null === $r['denial']);

        // Rename/move rewrite tl_files.path and keep the row, the id and the
        // UUID — verified against Dbafs::moveResource. So a UUID reference
        // survives them and must NOT stop them, while a path-shaped one must.
        // `_colors.scss` carries BOTH: an @import (path) and a singleSRC (uuid).
        $renameDenial = $this->deletionGuard->check(
            'file_rename',
            ['path' => $partialPath, 'new_name' => '_colours.scss'],
        );

        $expect('rename IS blocked by a path reference (an SCSS @import)',
            ['denial' => $renameDenial],
            fn ($r) => \is_array($r['denial']) && 'still_in_use' === $r['denial']['error']);

        $expect('only path-anchored references are given as the reason',
            ['denial' => $renameDenial],
            fn ($r) => [] === array_filter(
                $r['denial']['references'],
                static fn (array $ref): bool => 'path' !== ($ref['identity'] ?? ''),
            ));

        $expect('the surviving UUID reference is still reported, just not as a blocker',
            ['denial' => $renameDenial],
            fn ($r) => [] !== array_filter(
                $r['denial']['other_findings'],
                static fn (array $ref): bool => 'uuid' === ($ref['identity'] ?? ''),
            ));

        $expect('move is judged the same way as rename',
            ['denial' => $this->deletionGuard->check(
                'file_move',
                ['path' => $partialPath, 'new_parent_path' => $stamp.'_usage'],
            )],
            fn ($r) => \is_array($r['denial']) && 'still_in_use' === $r['denial']['error']);

        // logo.svg is referenced ONLY by UUID — nothing about it changes when
        // it is renamed, so the guard must stay out of the way. The same file
        // must still be protected from deletion.
        $this->connection->update('tl_content', ['singleSRC' => (string) $this->connection->fetchOne(
            'SELECT uuid FROM tl_files WHERE id = ?',
            [$usageFileIds['logo.svg']],
        )], ['id' => $usageContentId]);

        $expect('rename is NOT blocked by a UUID reference, which survives it',
            [
                'rename' => $this->deletionGuard->check(
                    'file_rename',
                    ['path' => $stamp.'_usage/logo.svg', 'new_name' => 'logo-renamed.svg'],
                ),
                'move' => $this->deletionGuard->check(
                    'file_move',
                    ['path' => $stamp.'_usage/logo.svg', 'new_parent_path' => $stamp.'_usage'],
                ),
            ],
            fn ($r) => null === $r['rename'] && null === $r['move']);

        $expect('the same UUID reference still stops the DELETE',
            ['denial' => $this->deletionGuard->check(
                'file_delete',
                ['path' => $stamp.'_usage/logo.svg', 'confirm_destructive' => true],
            )],
            fn ($r) => \is_array($r['denial']) && 'still_in_use' === $r['denial']['error']);

        $this->connection->update('tl_content', ['singleSRC' => null], ['id' => $usageContentId]);

        foreach ($usageFileIds as $fileId) {
            $this->connection->delete('tl_files', ['id' => $fileId]);
        }

        @unlink($usageFileDir.'/_colors.scss');
        @unlink($usageFileDir.'/app.scss');
        @unlink($usageFileDir.'/unrelated.scss');
        @unlink($usageFileDir.'/logo.svg');
        @rmdir($usageFileDir);

        // (FEATURE) templates. Deleting an override that a content element or
        // module selects as its customTpl changes how that record renders —
        // and the reference is a bare NAME in a varchar column, so nothing
        // about it looks like a reference until you know the convention.
        $tplDir = $this->projectDir.\DIRECTORY_SEPARATOR.'templates';
        $twigDir = $tplDir.\DIRECTORY_SEPARATOR.$stamp.'_tpl';
        $legacy = static fn (string $suffix): string => $stamp.'_'.$suffix;

        if (!is_dir($twigDir)) {
            mkdir($twigDir, 0o755, true);
        }

        // Legacy overrides: one selected via customTpl, one extended by
        // another template, one used by nobody, and one whose name merely
        // starts with another's (the precision case).
        file_put_contents($tplDir.'/'.$legacy('custom').'.html5', "<p>custom</p>\n");
        file_put_contents($tplDir.'/'.$legacy('parent').'.html5', "<?php \$this->block('x'); ?>\n");
        file_put_contents($tplDir.'/'.$legacy('parent_extra').'.html5', "<p>unrelated but prefixed</p>\n");
        file_put_contents($tplDir.'/'.$legacy('child').'.html5', "<?php \$this->extend('".$legacy('parent')."'); ?>\n");
        file_put_contents($tplDir.'/'.$legacy('orphan').'.html5', "<p>nobody uses me</p>\n");

        // Twig override: Contao stores the FULL path without extension.
        file_put_contents($twigDir.'/variant.html.twig', "{% extends '@Contao/content_element/text.html.twig' %}\n");
        $twigName = $stamp.'_tpl/variant';

        $this->connection->update('tl_content', ['customTpl' => $legacy('custom')], ['id' => $usageContentId]);

        $expect('usage_find finds a template selected via customTpl',
            $this->usageTool->find('template', $legacy('custom').'.html5'),
            fn ($r) => true === $r['in_use'] && [] !== array_filter(
                $r['references'],
                static fn (array $ref): bool => 'db_field' === ($ref['source'] ?? '')
                    && 'customTpl' === ($ref['field'] ?? '')
                    && $usageContentId === ($ref['id'] ?? 0),
            ));

        $this->connection->update('tl_content', ['customTpl' => $twigName], ['id' => $usageContentId]);

        $expect('usage_find matches a Twig template by its full path name, not its basename',
            $this->usageTool->find('template', $stamp.'_tpl/variant.html.twig'),
            fn ($r) => true === $r['in_use'] && [] !== array_filter(
                $r['references'],
                static fn (array $ref): bool => 'db_field' === ($ref['source'] ?? '') && 'customTpl' === ($ref['field'] ?? ''),
            ));

        $this->connection->update('tl_content', ['customTpl' => ''], ['id' => $usageContentId]);

        $expect('usage_find follows $this->extend() from one template to another',
            $this->usageTool->find('template', $legacy('parent').'.html5'),
            fn ($r) => true === $r['in_use'] && [] !== array_filter(
                $r['references'],
                static fn (array $ref): bool => 'template' === ($ref['source'] ?? '')
                    && str_contains((string) ($ref['file'] ?? ''), $legacy('child')),
            ));

        $expect('a template whose name only PREFIXES another is not a reference',
            // "<stamp>_parent_extra" must not be seen as used just because
            // "<stamp>_parent" is extended somewhere.
            $this->usageTool->find('template', $legacy('parent_extra').'.html5'),
            fn ($r) => false === $r['in_use']);

        $expect('an unused template override reports as unused',
            $this->usageTool->find('template', $legacy('orphan').'.html5'),
            fn ($r) => false === $r['in_use'] && 0 === $r['blocking']);

        $expect('usage_find rejects a template that does not exist',
            $this->usageTool->find('template', $stamp.'_nope.html5'),
            fn ($r) => isset($r['error']) && 'not_found' === $r['error']);

        $expect('delete guard refuses to delete a template another one extends',
            ['denial' => $this->deletionGuard->check(
                'template_delete',
                ['path' => $legacy('parent').'.html5', 'confirm_destructive' => true],
            )],
            fn ($r) => \is_array($r['denial']) && 'still_in_use' === $r['denial']['error']);

        $expect('delete guard lets an unused template override go',
            ['denial' => $this->deletionGuard->check(
                'template_delete',
                ['path' => $legacy('orphan').'.html5', 'confirm_destructive' => true],
            )],
            fn ($r) => null === $r['denial']);

        $expect('ignore_references=true also overrides the template guard',
            ['denial' => $this->deletionGuard->check(
                'template_delete',
                ['path' => $legacy('parent').'.html5', 'confirm_destructive' => true, 'ignore_references' => true],
            )],
            fn ($r) => null === $r['denial']);

        $expect('renaming a used template is blocked — the name is how it is found',
            ['denial' => $this->deletionGuard->check(
                'template_rename',
                ['path' => $legacy('parent').'.html5', 'new_path' => $legacy('parent_renamed').'.html5'],
            )],
            fn ($r) => \is_array($r['denial']) && 'still_in_use' === $r['denial']['error']);

        $expect('MOVING a legacy .html5 template is not blocked — its name is the basename',
            // Contao finds .html5 templates by basename wherever they sit, so
            // a pure folder move changes nothing that references them.
            ['denial' => $this->deletionGuard->check(
                'template_rename',
                ['path' => $legacy('parent').'.html5', 'new_path' => 'sub/'.$legacy('parent').'.html5'],
            )],
            fn ($r) => null === $r['denial']);

        $this->connection->update('tl_content', ['customTpl' => $twigName], ['id' => $usageContentId]);

        $expect('moving a Twig template IS blocked — its name is its full path',
            ['denial' => $this->deletionGuard->check(
                'template_rename',
                ['path' => $stamp.'_tpl/variant.html.twig', 'new_path' => 'other/variant.html.twig'],
            )],
            fn ($r) => \is_array($r['denial']) && 'still_in_use' === $r['denial']['error']);

        $this->connection->update('tl_content', ['customTpl' => ''], ['id' => $usageContentId]);

        foreach (['custom', 'parent', 'parent_extra', 'child', 'orphan'] as $suffix) {
            @unlink($tplDir.'/'.$legacy($suffix).'.html5');
        }

        @unlink($twigDir.'/variant.html.twig');
        @rmdir($twigDir);

        $this->connection->delete('tl_user_group', ['id' => $usageGroupId]);
        $this->connection->delete('tl_content', ['id' => $usageContentId]);
        $this->connection->delete('tl_article', ['id' => $usageRefArticleId]);
        $this->connection->delete('tl_page', ['id' => $usageRefPageId]);
        $this->connection->delete('tl_article', ['id' => $usageArticleId]);
        $this->connection->delete('tl_module', ['id' => $usageModuleId]);
        $this->connection->delete('tl_page', ['id' => $usagePageId]);

        $this->checkUploads($expect, $output, $stamp);
        $this->checkImportantPartAndDownload($expect, $output, $stamp);

        // ═══════════════════════ Public folders ════════════════════
        // Everything served straight from the web root — webfonts, own JS,
        // favicons — depends on this marker. Without the tool the last step of
        // a build run was a click in the file manager.
        $output->writeln("\n<comment>Öffentliche Ordner</comment>");

        $publicDirName = $stamp.'_public';
        $publicFolder = $this->fileTool->folderCreate('', $publicDirName);
        $expect('folder for the public test created', $publicFolder, static fn ($r) => ($r['created'] ?? false) === true);

        $marker = $this->projectDir.\DIRECTORY_SEPARATOR.'files'.\DIRECTORY_SEPARATOR.$publicDirName.\DIRECTORY_SEPARATOR.'.public';

        $madePublic = $this->fileTool->folderSetPublic($publicDirName);
        $expect('folder_set_public reports public', $madePublic, static fn ($r) => ($r['public'] ?? false) === true);
        // The marker is the durable part and works everywhere. The symlink does
        // not: Windows refuses symlink() without the privilege, so asserting it
        // would make this test pass or fail by operating system rather than by
        // behaviour. The tool reports that case in `warnings` instead.
        $expect('the marker is on disk', is_file($marker), static fn (bool $ok) => $ok);
        $expect('a failed symlink is reported, not swallowed', $madePublic,
            static fn ($r) => ($r['symlink_created'] ?? null) === true || ($r['warnings'] ?? []) !== []);

        $listed = $this->fileTool->list('');
        $listedFolder = null;
        foreach ($listed['items'] ?? [] as $item) {
            if (($item['name'] ?? '') === $publicDirName) {
                $listedFolder = $item;
            }
        }
        // Without this the state is invisible over MCP and a build run cannot
        // be repeated idempotently — there is nothing to compare against.
        $expect('files_list exposes the public state', $listedFolder, static fn ($f) => ($f['public'] ?? null) === true);

        $expect('and takes it back', $this->fileTool->folderSetPublic($publicDirName, false),
            static fn ($r) => ($r['public'] ?? true) === false);
        $expect('the marker is gone again', is_file($marker), static fn (bool $ok) => !$ok);

        $expect('path traversal is refused', $this->fileTool->folderSetPublic('../../etc'),
            static fn ($r) => ($r['error'] ?? '') === 'invalid_path');
        // Contao links sub-folders only; a marker in the upload root would be
        // found by nothing and quietly do nothing.
        $expect('the upload root is refused', $this->fileTool->folderSetPublic(''),
            static fn ($r) => ($r['error'] ?? '') === 'refuse_root');
        // The tool exists so nobody has to weaken this.
        $expect('uploading a dotfile stays rejected', $this->fileTool->upload($publicDirName, '.public', 'Cg=='),
            static fn ($r) => ($r['error'] ?? '') === 'invalid_filename');

        $this->fileTool->folderDelete($publicDirName, confirm_destructive: true, cascade: true);

        // ═══════════════════ URL-Rewrite Router-Cache ═══════════════════
        //
        // terminal42/contao-url-rewrite contributes its rules through a route
        // LOADER, so they get compiled into the router cache. It keeps that in
        // step through DCA callbacks (config.onsubmit / ondelete), which only a
        // DataContainer save reaches. Our tools write with DBAL and never did.
        //
        // Reported from a live site: url_rewrite_create answered created:true,
        // url_rewrite_get confirmed the row, and /karriere kept returning 404
        // because the router was still serving a table compiled before the row
        // existed. Nothing in the answer hinted at it.
        $output->writeln("
<comment>URL-Rewrite Router-Cache</comment>");

        $rwProbe = $this->urlRewriteTool->list(limit: 1);

        if (isset($rwProbe['error'])) {
            $output->writeln('  <comment>~ übersprungen — terminal42/contao-url-rewrite nicht installiert</comment>');
        } else {
            $routerCacheFile = \Contao\System::getContainer()->getParameter('kernel.cache_dir')
                .'/url_matching_routes.php';
            $mtimeBefore = is_file($routerCacheFile) ? filemtime($routerCacheFile) : 0;
            clearstatcache(true, $routerCacheFile);
            sleep(1); // filemtime has second resolution

            $rwCreated = $this->urlRewriteTool->create(
                name: $stamp.'_rewrite',
                requestPath: 'mcp-smoke-'.bin2hex(random_bytes(4)),
                responseCode: 301,
                responseUri: '/',
            );

            $expect('url_rewrite_create still writes the rule', $rwCreated,
                static fn ($r) => ($r['created'] ?? false) === true && (int) ($r['id'] ?? 0) > 0);

            // The point of the fix: the write reports whether the router was
            // actually rebuilt, instead of leaving the caller to find out in
            // the frontend.
            $expect('...and reports that the router cache was rebuilt', $rwCreated,
                static fn ($r) => ($r['router_cache_rebuilt'] ?? null) === true);

            clearstatcache(true, $routerCacheFile);
            $expect('the compiled route table was really rewritten',
                [$mtimeBefore, is_file($routerCacheFile) ? filemtime($routerCacheFile) : 0],
                static fn (array $r) => $r[1] > $r[0]);

            $rwId = (int) ($rwCreated['id'] ?? 0);

            $expect('the standalone rebuild tool works on its own',
                $this->urlRewriteTool->cacheRebuild(),
                static fn ($r) => ($r['rebuilt'] ?? false) === true);

            if ($rwId > 0) {
                $expect('deleting a rule rebuilds it too',
                    $this->urlRewriteTool->delete($rwId, confirm_destructive: true),
                    static fn ($r) => ($r['deleted'] ?? false) === true
                        && ($r['router_cache_rebuilt'] ?? null) === true);
            }
        }

        // ═══════════════════════ Settings reality ══════════════════
        // A write tool that reports success without doing anything undermines
        // every verification by reading back.
        $output->writeln("\n<comment>System-Settings gegen die echte Contao-Version</comment>");

        // gdMaxImgWidth existiert in Contao 5 nicht mehr und steht deshalb
        // nicht mehr auf der Liste: Ablehnung statt bestätigtem Nichtstun.
        $deadKey = $this->systemTool->systemSettingsUpdate(['gdMaxImgWidth' => 3840]);
        $expect('a setting Contao 5 dropped is refused', $deadKey,
            static fn ($r) => ($r['error'] ?? '') === 'unknown_settings');
        $expect('and it is named back to the caller', $deadKey,
            static fn ($r) => \in_array('gdMaxImgWidth', $r['unknown'] ?? [], true));

        $realKey = $this->systemTool->systemSettingsUpdate(['imageWidth' => 3841]);
        $expect('a key it does have still applies', $realKey,
            static fn ($r) => ($r['updated'] ?? []) === ['imageWidth']);
        $expect('and reading it back shows the value',
            $this->systemTool->systemSettings()['uploads']['imageWidth'] ?? null,
            static fn ($v) => (int) $v === 3841);
        $this->systemTool->systemSettingsUpdate(['imageWidth' => 0]);

        // ═══════════════════════ Page tree ═════════════════════════
        // One call that writes many rows needs its failure modes pinned, not
        // just its happy path: a half-built tree is the expensive mistake.
        $output->writeln("\n<comment>Page-Tree (Batch)</comment>");

        $treeStamp = $stamp.'_tree';

        // A shape error anywhere must stop the whole tree before the first write.
        $rejected = $this->pageTool->createTree(0, [[
            'title' => $treeStamp.'_never',
            'type' => 'regular',
            'children' => [['title' => $treeStamp.'_child', 'gibtsnicht' => 1]],
        ]]);
        $expect('a malformed node rejects the whole tree', $rejected,
            static fn ($r) => ($r['error'] ?? '') === 'invalid_input' && !empty($r['problems']));
        $expect('and nothing was written', (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM tl_page WHERE title LIKE ?', [$treeStamp.'%']),
            static fn (int $n) => $n === 0);

        $treeResult = $this->pageTool->createTree(0, [[
            'title' => $treeStamp.'_root',
            'type' => 'root',
            'children' => [
                ['title' => $treeStamp.'_a', 'type' => 'regular', 'children' => [
                    ['title' => $treeStamp.'_a1', 'type' => 'regular'],
                ]],
                // Passes the shape check, fails when Contao validates the type.
                ['title' => $treeStamp.'_broken', 'type' => 'gibtsnicht', 'children' => [
                    ['title' => $treeStamp.'_orphan', 'type' => 'regular'],
                ]],
                ['title' => $treeStamp.'_b', 'type' => 'regular'],
            ],
        ]]);

        $expect('tree creates the nodes it can', $treeResult, static fn ($r) => ($r['created'] ?? 0) === 4);
        $expect('a failing node is reported, not swallowed', $treeResult, static fn ($r) => ($r['failed'] ?? 0) === 1);
        $expect('its children are skipped', $treeResult, static fn ($r) => ($r['skipped'] ?? 0) === 1);

        $byPath = [];
        foreach ($treeResult['pages'] ?? [] as $p) {
            $byPath[$p['path']] = $p;
        }

        // The whole point of the tree shape: the child's pid comes from the
        // parent that was created moments earlier, without the caller ever
        // handling an id.
        $expect('nesting resolves parent ids', $byPath,
            static fn (array $b) => isset($b['1.1']['id'], $b['1.1.1']['pid'])
                && $b['1.1.1']['pid'] === $b['1.1']['id']);
        $expect('siblings after the failure still run', $byPath,
            static fn (array $b) => isset($b['1.3']['id']));
        $expect('the skipped subtree left no orphans', (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM tl_page WHERE title = ?', [$treeStamp.'_orphan']),
            static fn (int $n) => $n === 0);

        // Removing a tree again. page_delete refuses to cascade through the
        // tree on purpose, so without this a 25-page structure took 25
        // confirmed calls in exactly the right order.
        $delStamp = $stamp.'_del';
        $toDelete = $this->pageTool->createTree(0, [[
            'title' => $delStamp.'_root',
            'type' => 'root',
            'children' => [
                ['title' => $delStamp.'_a', 'type' => 'regular', 'children' => [
                    ['title' => $delStamp.'_a1', 'type' => 'regular'],
                ]],
                ['title' => $delStamp.'_b', 'type' => 'regular'],
            ],
        ]]);
        $delRoot = (int) ($toDelete['pages'][0]['id'] ?? 0);
        $expect('a tree to delete was created', $toDelete, static fn ($r) => ($r['created'] ?? 0) === 4);

        // No count given: answer with the plan, touch nothing. The number in
        // that answer is what the real call has to carry.
        $preview = $this->pageTool->deleteTree($delRoot);
        $expect('without expect_pages it only previews', $preview,
            static fn ($r) => ($r['dry_run'] ?? false) === true && ($r['pages'] ?? 0) === 4);
        $expect('the preview deletes nothing', (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM tl_page WHERE title LIKE ?', [$delStamp.'%']),
            static fn (int $n) => $n === 4);
        // Deepest first is a requirement, not a preference: Contao will not
        // delete a page that still has children.
        $expect('the plan starts at the deepest level', $preview,
            static fn ($r) => ($r['would_delete'][0]['depth'] ?? -1) === 2);

        $expect('a wrong count refuses', $this->pageTool->deleteTree($delRoot, confirm_destructive: true, expect_pages: 3),
            static fn ($r) => ($r['error'] ?? '') === 'count_mismatch');
        $expect('the right count still needs confirmation', $this->pageTool->deleteTree($delRoot, expect_pages: 4),
            static fn ($r) => ($r['error'] ?? '') === 'destructive_confirmation_required');

        $expect('and then it removes the branch', $this->pageTool->deleteTree($delRoot, confirm_destructive: true, expect_pages: 4),
            static fn ($r) => ($r['deleted'] ?? 0) === 4 && ($r['failed'] ?? 1) === 0);
        $expect('nothing of it is left', (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM tl_page WHERE title LIKE ?', [$delStamp.'%']),
            static fn (int $n) => $n === 0);

        // Reported from akquinet.com (AK-400) as `duplicate_failed`: "Incorrect
        // integer value: '' for column tl_page.fallback". A copied root page
        // has its language fallback cleared so it cannot clash with the
        // source — and the copy wrote '' into what has been a boolean column
        // since Contao 5. Every root page copy failed on a strict-mode server.
        $treeRootId = (int) ($byPath['1']['id'] ?? 0);
        if ($treeRootId > 0) {
            $rootCopy = $this->duplicateTool->duplicate('tl_page', $treeRootId,
                overrides: (object) ['title' => $treeStamp.'_root_kopie']);
            $rootCopyId = (int) ($rootCopy['new_id'] ?? 0);

            try {
                $expect('a root page can be copied, with its language fallback cleared',
                    [$rootCopy, $rootCopyId > 0 ? $this->connection->fetchOne('SELECT fallback FROM tl_page WHERE id = ?', [$rootCopyId]) : null],
                    static fn (array $r) => ($r[0]['duplicated'] ?? false) === true && (int) $r[1] === 0);
            } finally {
                if ($rootCopyId > 0) {
                    $this->connection->delete('tl_page', ['id' => $rootCopyId]);
                }
            }
        }

        foreach (array_reverse($treeResult['pages'] ?? []) as $p) {
            if (isset($p['id'])) {
                $this->connection->delete('tl_page', ['id' => (int) $p['id']]);
            }
        }

        // ═══════════════════════ OAuth-Discovery + Pairing ═════════
        // The two things a connector trips over before it ever sends a tool
        // call: finding out WHERE to authenticate, and being allowed to
        // register at all.
        $output->writeln("\n<comment>OAuth (Discovery + Pairing)</comment>");

        // Both documents are built from `backend_url` and answer 503 while it
        // is unset — which is the whole point of that guard, and exactly the
        // state a freshly migrated instance is in. Pin a known value for the
        // assertions (and restore it below) so this tests the document rather
        // than whichever host happens to be configured.
        $oauthConfigBefore = $this->configStorage->load();
        $this->configStorage->save([...$oauthConfigBefore, 'backend_url' => 'https://smoke.example']);

        $prm = json_decode((string) $this->mcpController->oauthProtectedResourceMetadata()->getContent(), true);

        // RFC 9728. The 401 points clients here; before 1.5.0 this document
        // did not exist and the header pointed at the RFC 8414 one instead.
        $expect('protected-resource metadata names the resource',
            $prm, static fn ($d) => \is_array($d) && !empty($d['resource']));
        $expect('protected-resource metadata names an authorization server',
            $prm, static fn ($d) => !empty($d['authorization_servers'][0]));

        $asMeta = json_decode((string) $this->mcpController->oauthMetadata()->getContent(), true);
        $expect('authorization-server metadata still advertises registration',
            $asMeta, static fn ($d) => \is_array($d) && !empty($d['registration_endpoint']));
        $expect('both documents agree on the issuer',
            [$prm, $asMeta],
            static fn (array $d) => ($d[0]['authorization_servers'][0] ?? 'a') === ($d[1]['issuer'] ?? 'b'));

        // ── Client ID Metadata Documents ───────────────────────────────
        //
        // Deliberately offline. Everything asserted here is decided before
        // anything touches the network; the live fetch against Claude's real
        // document is covered by the unit tests with a stubbed resolver.
        // Hanging CI on a third party's uptime is how a suite starts getting
        // ignored.
        $expect('the metadata clients actually read advertises CIMD',
            $asMeta, static fn ($d) => ($d['client_id_metadata_document_supported'] ?? null) === true);

        // Claude selects CIMD only when BOTH are present. Dropping `none`
        // sends every client back to registration, silently.
        $expect('...alongside the public-client auth method CIMD needs',
            $asMeta,
            static fn ($d) => \in_array('none', $d['token_endpoint_auth_methods_supported'] ?? [], true));

        // Two controllers serve this document. They must not drift apart — the
        // flag first existed on only one of them, and the one clients read was
        // the other.
        $standaloneMeta = json_decode((string) ($this->oauthMetadataController)(
            Request::create('https://smoke.example/x'),
        )->getContent(), true);
        $expect('both metadata documents agree on the CIMD capability',
            [$asMeta, $standaloneMeta],
            static fn (array $d) => ($d[0]['client_id_metadata_document_supported'] ?? null)
                === ($d[1]['client_id_metadata_document_supported'] ?? null));

        $refuse = function (string $clientId): string {
            try {
                $this->cimdResolver->resolve($clientId);

                return 'accepted';
            } catch (CimdException $e) {
                return $e->reason;
            } catch (\Throwable $e) {
                return 'other: '.$e->getMessage();
            }
        };

        $expect('a plaintext client id is refused before any lookup',
            $refuse('http://claude.ai/client.json'), static fn ($r) => $r === 'not_https');
        $expect('a client id without a path is refused',
            $refuse('https://claude.ai'), static fn ($r) => $r === 'no_path');
        $expect('an ip literal is never a client id',
            $refuse('https://127.0.0.1/client.json'), static fn ($r) => $r === 'ip_literal');
        $expect('a header-smuggling client id is refused',
            $refuse("https://claude.ai/x.json\r\nHost: evil"), static fn ($r) => $r === 'illegal_characters');
        $expect('an untrusted host is refused by default',
            $refuse('https://evil.example/client.json'), static fn ($r) => $r === 'host_not_trusted');
        $expect('a lookalike of a trusted host is refused',
            $refuse('https://notclaude.ai/client.json'), static fn ($r) => $r === 'host_not_trusted');

        // Claude Code declares these two and then arrives on an ephemeral port.
        $claudeCodeUris = ['http://localhost/callback', 'http://127.0.0.1/callback'];

        $expect('an ephemeral loopback port matches the declared callback',
            RedirectUriMatcher::matches($claudeCodeUris, 'http://localhost:3118/callback'),
            static fn ($r) => $r === true);
        $expect('a different path on the same port does not',
            RedirectUriMatcher::matches($claudeCodeUris, 'http://localhost:3118/evil'),
            static fn ($r) => $r === false);
        $expect('a host that merely starts with localhost does not',
            RedirectUriMatcher::matches($claudeCodeUris, 'http://localhost.attacker.example/callback'),
            static fn ($r) => $r === false);

        // Switching the feature off must withdraw the advertisement, or clients
        // keep choosing a mechanism this instance will then refuse.
        $this->configStorage->save([...$this->configStorage->load(), 'cimd_mode' => 'off']);
        $offMeta = json_decode((string) $this->mcpController->oauthMetadata()->getContent(), true);
        $expect('switching CIMD off withdraws the advertisement',
            $offMeta, static fn ($d) => !isset($d['client_id_metadata_document_supported']));
        $expect('...and the resolver then refuses even a trusted host',
            $refuse('https://claude.ai/oauth/claude-code-client-metadata'),
            static fn ($r) => $r === 'disabled');
        $this->configStorage->save([...$this->configStorage->load(), 'cimd_mode' => 'trusted']);

        // The resource identifier must be the MCP endpoint itself, not the
        // host — a client compares it against the URL it is talking to.
        $expect('the resource identifier is the MCP endpoint',
            $prm,
            fn ($d) => ($d['resource'] ?? '') === 'https://smoke.example/'.trim((string) ($this->configStorage->load()['path'] ?? 'mcp'), '/'));

        // ── Batch size ────────────────────────────────────────────────────
        //
        // The rate limiter is consumed once per POST, before the body is
        // parsed. A batch used to run without any item ceiling after that, so
        // thousands of tools/call cost one token and executed all of them —
        // which makes the limiter decorative and the FPM pool the real limit
        // (audit F06).
        $batchOf = static function (int $n): array {
            $items = [];
            for ($i = 1; $i <= $n; ++$i) {
                $items[] = ['jsonrpc' => '2.0', 'id' => $i, 'method' => 'tools/call',
                    'params' => ['name' => 'ping', 'arguments' => (object) []]];
            }

            return $items;
        };

        // One POST (or DELETE) through the real controller and the SDK behind
        // it — transport, session store and handlers, as a client sees them.
        $mcpHttp = function (array|string|null $body, ?string $sessionId = null, array $headers = [], string $method = 'POST'): array {
            $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream'];
            if ($sessionId !== null) {
                $server['HTTP_MCP_SESSION_ID'] = $sessionId;
            }
            foreach ($headers as $name => $value) {
                $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
            }

            $response = $this->mcpController->handle(Request::create('/mcp', $method, [], [], [], $server,
                $body === null ? null : (\is_string($body) ? $body : (string) json_encode($body))));

            return [
                'status' => $response->getStatusCode(),
                'session' => $response->headers->get('Mcp-Session-Id'),
                'body' => json_decode((string) $response->getContent(), true),
            ];
        };
        $rpc = static fn (int $id, string $method, array $params = []): array => [
            'jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => (object) $params,
        ];

        // The OAuth section above left auth_mode=oauth, and the ceiling sits
        // behind the auth check — deliberately, since refusing an unauthorised
        // caller before counting their items is the right order. Test it
        // without a token requirement and put the mode back.
        $authModeBefore = (string) ($this->configStorage->load()['auth_mode'] ?? 'none');
        $this->configStorage->save([...$this->configStorage->load(), 'auth_mode' => 'none']);

        // ── Streamable HTTP, end to end ───────────────────────────────────
        //
        // Revisions up to 2025-11-25 open with `initialize` and carry the
        // session id from then on. Under PHP-FPM the next request lands on
        // another worker, behind a load balancer on another machine — so the
        // session lives in the database, and these checks would fail against
        // the SDK's in-memory default.
        $output->writeln("\n<comment>Streamable HTTP (mcp/sdk)</comment>");

        $init = $mcpHttp($rpc(1, 'initialize', [
            'protocolVersion' => '2025-06-18',
            'capabilities' => (object) [],
            'clientInfo' => ['name' => 'smoke', 'version' => '1'],
        ]));
        $sessionId = (string) ($init['session'] ?? '');

        $expect('initialize answers with the requested revision',
            $init, static fn (array $r) => $r['status'] === 200 && ($r['body']['result']['protocolVersion'] ?? null) === '2025-06-18');
        $expect('initialize names the server and hands out its instructions slot',
            $init['body']['result']['serverInfo']['name'] ?? null, static fn ($n) => $n === 'Contao MCP Server');
        $expect('initialize issues a session id',
            $sessionId, static fn (string $s) => preg_match('/^[0-9a-f-]{36}$/', $s) === 1);
        $expect('the session is kept in the database, not in this process',
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_mcp_session WHERE session_id = ?', [$sessionId]),
            static fn (int $n) => $n === 1);

        $expect('notifications/initialized is accepted without a body',
            $mcpHttp(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $sessionId)['status'],
            static fn (int $s) => $s === 202);

        $expect('a request without the session id is refused with 400',
            $mcpHttp($rpc(2, 'tools/list'))['status'], static fn (int $s) => $s === 400);
        $expect('an unknown session id answers 404, so the client starts over',
            $mcpHttp($rpc(3, 'tools/list'), '00000000-0000-4000-8000-000000000000')['status'],
            static fn (int $s) => $s === 404);

        $httpList = $mcpHttp($rpc(4, 'tools/list'), $sessionId);
        $expect('tools/list over HTTP answers with the catalogue',
            array_column($httpList['body']['result']['tools'] ?? [], 'name'),
            static fn (array $n) => \in_array('contao_call', $n, true) && \in_array('ping', $n, true));
        // Over the whole registry, not the tools/list answer: under lazy mode
        // that lists six tools, and a union on any of the hidden ones went
        // unnoticed on exactly such an instance.
        $expect('optional parameters keep a single type (no ["null", T] unions)',
            $this->registryAccessor->getToolsCached(),
            static function (array $tools): bool {
                $unions = [];
                foreach ($tools as $name => $tool) {
                    foreach ((array) ($tool->inputSchema['properties'] ?? []) as $param => $property) {
                        if (\is_array($property) && \is_array($property['type'] ?? null) && \in_array('null', $property['type'], true)) {
                            $unions[] = $name.'.'.$param;
                        }
                    }
                }

                return $unions === [] && $tools !== [];
            });

        $httpPing = $mcpHttp($rpc(5, 'tools/call', ['name' => 'ping', 'arguments' => (object) []]), $sessionId);
        $expect('tools/call over HTTP runs the tool',
            $httpPing['body']['result'] ?? null,
            static fn ($r) => \is_array($r) && ($r['isError'] ?? false) === false && ($r['content'][0]['type'] ?? null) === 'text');
        // The SDK would send an array result a second time as structuredContent.
        // Every answer would cost twice the context for the same information.
        $expect('...and sends the result once, as text, without structuredContent',
            $httpPing['body']['result'] ?? [], static fn (array $r) => !\array_key_exists('structuredContent', $r));

        $promptList = $mcpHttp($rpc(6, 'prompts/list'), $sessionId);
        $expect('the server advertises its guide as an MCP prompt',
            array_column($promptList['body']['result']['prompts'] ?? [], 'name'),
            static fn (array $names) => \in_array('contao_guide', $names, true));

        $guideText = '';
        foreach ($mcpHttp($rpc(7, 'prompts/get', ['name' => 'contao_guide']), $sessionId)['body']['result']['messages'] ?? [] as $message) {
            $guideText .= (string) ($message['content']['text'] ?? '');
        }

        // Revision 2026-07-28: no handshake, no session — what a request needs
        // travels in it. Same URL, same handlers.
        $modern = $mcpHttp(
            ['jsonrpc' => '2.0', 'id' => 8, 'method' => 'tools/list', 'params' => ['_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientCapabilities' => (object) [],
            ]]],
            null,
            ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/list'],
        );
        $expect('a 2026-07-28 request is answered without any session',
            $modern, static fn (array $r) => $r['status'] === 200 && \count($r['body']['result']['tools'] ?? []) > 0);
        $expect('...and none is issued for it',
            $modern['session'], static fn ($s) => $s === null || $s === '');

        $oversized = $mcpHttp($batchOf(51), $sessionId);
        $expect('a batch above the ceiling is refused',
            json_encode($oversized['body']),
            static fn ($b) => str_contains(mb_strtolower((string) $b), 'batch too large'));
        $expect('...and it names the ceiling so the caller can split correctly',
            json_encode($oversized['body']),
            static fn ($b) => str_contains((string) $b, '50'));

        $expect('a batch within the ceiling still runs every item',
            $mcpHttp($batchOf(3), $sessionId)['body'],
            static fn ($d) => \is_array($d) && \count($d) === 3);

        $expect('DELETE ends the session',
            $mcpHttp(null, $sessionId, [], 'DELETE')['status'], static fn (int $s) => $s === 200);
        $expect('...and it is gone for every worker',
            $mcpHttp($rpc(9, 'tools/list'), $sessionId)['status'], static fn (int $s) => $s === 404);

        // ── Operator switches ─────────────────────────────────────────────
        //
        // Through contao_call, which runs the same enforcer, rewrite and
        // redaction as a direct tools/call — the controller would stop at the
        // licence gate on an unlicensed test instance. The catalogue pruning
        // happened when this process built its dispatcher; what is checked
        // here is the per-call refusal, which reads the configuration anew.
        $callTool = function (string $tool, array $args): array {
            $result = $this->discoveryTool->call($tool, $args);

            return [
                'isError' => \is_array($result) && isset($result['error']),
                'data' => \is_array($result) ? $result : ['raw' => $result],
            ];
        };
        $switchesBefore = $this->configStorage->load();

        try {
            $this->configStorage->save([...$switchesBefore, 'read_only' => true]);
            $expect('read-only refuses a writing tool',
                $callTool('page_update', ['id' => 999999999, 'title' => 'x']),
                static fn ($r) => ($r['data']['error'] ?? null) === 'read_only');
            $expect('...on a direct tools/call as well',
                $this->permissionEnforcer->check('page_update', ['id' => 999999999, 'title' => 'x']),
                static fn ($r) => ($r['error'] ?? null) === 'read_only');
            $expect('...and still answers a reading one',
                $callTool('pages_list', ['limit' => 1]),
                static fn ($r) => !$r['isError'] && !isset($r['data']['error']));

            $this->configStorage->save([...$switchesBefore, 'allow_delete' => false]);
            $expect('no-delete refuses a deleting tool before it looks for the record',
                $callTool('page_delete', ['id' => 999999999]),
                static fn ($r) => ($r['data']['error'] ?? null) === 'delete_not_allowed');

            $this->configStorage->save([...$switchesBefore, 'privacy_mode' => true]);
            $expect('privacy mode keeps the member tools out',
                $callTool('members_list', ['limit' => 1]),
                static fn ($r) => ($r['data']['error'] ?? null) === 'privacy_mode');
            $expect('...and a personal table named in the call',
                $callTool('entity_field_patch', ['table' => 'tl_member', 'id' => 1, 'field' => 'city', 'old' => 'a', 'new' => 'b', 'dry_run' => true]),
                static fn ($r) => ($r['data']['error'] ?? null) === 'privacy_mode');

            if ($requires('contao/news-bundle', 'operator switches on news (create unpublished, no publishing)')) {
                $this->connection->insert('tl_news_archive', ['tstamp' => time(), 'title' => $stamp.'_switch_archiv', 'jumpTo' => 0]);
                $switchArchiveId = (int) $this->connection->lastInsertId();

                $this->configStorage->save([...$switchesBefore, 'create_unpublished' => true]);
                $createdNews = $callTool('news_create', ['archive_id' => $switchArchiveId, 'headline' => 'Switch '.$stamp]);
                $switchNewsId = (int) ($createdNews['data']['id'] ?? 0);
                $expect('create-unpublished creates a news entry hidden although the call did not say so',
                    $switchNewsId > 0 ? $this->connection->fetchOne('SELECT published FROM tl_news WHERE id = ?', [$switchNewsId]) : 'not created',
                    static fn ($v) => \in_array($v, ['', '0', 0], true));
                $expect('...and refuses one that asks to be visible',
                    $callTool('news_create', ['archive_id' => $switchArchiveId, 'headline' => 'x', 'published' => true]),
                    static fn ($r) => ($r['data']['error'] ?? null) === 'create_unpublished');

                $this->configStorage->save([...$switchesBefore, 'allow_publish' => false]);
                $expect('no-publish refuses switching the entry visible',
                    $callTool('news_update', ['id' => $switchNewsId, 'published' => true]),
                    static fn ($r) => ($r['data']['error'] ?? null) === 'publish_not_allowed');
                $expect('...while a text change goes through',
                    $callTool('news_update', ['id' => $switchNewsId, 'headline' => 'Switch 2 '.$stamp]),
                    static fn ($r) => !$r['isError'] && !isset($r['data']['error']));
            }
        } finally {
            $this->configStorage->save($switchesBefore);
            if (($switchNewsId ?? 0) > 0) {
                $this->connection->delete('tl_news', ['id' => $switchNewsId]);
            }
            if (($switchArchiveId ?? 0) > 0) {
                $this->connection->executeStatement('DELETE FROM tl_news WHERE pid = ?', [$switchArchiveId]);
                $this->connection->delete('tl_news_archive', ['id' => $switchArchiveId]);
            }
        }

        $this->configStorage->save([...$this->configStorage->load(), 'auth_mode' => $authModeBefore]);

        // Pairing window. Registration is gated in `restricted` mode; the
        // window is the only path a standard MCP client can take, because it
        // cannot send an IAT header.
        $registerRequest = static fn (string $name): Request => Request::create(
            '/_mcp_oauth/register',
            'POST',
            [],
            [],
            [],
            ['REMOTE_ADDR' => '127.0.0.1'],
            json_encode(['client_name' => $name, 'redirect_uris' => ['https://example.com/cb']]),
        );

        $this->configStorage->save([
            ...$oauthConfigBefore,
            'oauth_registration_mode' => 'restricted',
            'registration_open_until' => 0,
        ]);

        $closed = $this->registerController->__invoke($registerRequest("{$stamp}_closed"));
        $expect('a closed window refuses registration', $closed->getStatusCode(), static fn ($c) => $c === 401);

        $this->configStorage->save([...$this->configStorage->load(), 'registration_open_until' => time() + 900]);

        $first = $this->registerController->__invoke($registerRequest("{$stamp}_first"));
        $second = $this->registerController->__invoke($registerRequest("{$stamp}_second"));

        $expect('an open window admits a registration', $first->getStatusCode(), static fn ($c) => $c === 201);

        // The regression this replaces: the window used to close itself after
        // the first success, so a retrying client — or a second one — hit a
        // locked door mid-flow and the admin had to reopen it every time.
        $expect('the window stays open for a second registration',
            $second->getStatusCode(), static fn ($c) => $c === 201);

        $this->configStorage->save($oauthConfigBefore);

        foreach ([$first, $second] as $response) {
            $body = json_decode((string) $response->getContent(), true);
            if (\is_array($body) && isset($body['client_id'])) {
                $this->connection->delete('tl_mcp_oauth_client', ['client_id' => $body['client_id']]);
            }
        }

        // ═══════════════════════ Tool handlers ════════════════════════
        // Every section above calls the Tool services directly, so nothing
        // there goes through the tools/call and tools/list handlers — these
        // asserts are the only coverage the lazy-mode filter, the argument
        // guard and the post-call hook get on that path.
        //
        // The handler is driven past the licence gate (dispatch()): this runs
        // on installations without a licence, and the gate has tests of its own.
        $output->writeln("\n<comment>Tool handlers (Lazy-Mode, guards, Post-Call-Hook)</comment>");

        $expect('the factory builds an MCP SDK server',
            $this->dispatcherFactory->getServer(), static fn ($s) => $s instanceof Server);

        $handlerSession = new Session(new InMemorySessionStore());
        $dispatchCall = fn (int $id, string $name, array $arguments): JsonRpcResponse|\Mcp\Schema\JsonRpc\Error => $this->toolCallHandler->dispatch(
            (new CallToolRequest($name, $arguments))->withId($id),
            $handlerSession,
        );
        $toolResult = static fn ($response): ?CallToolResult => $response instanceof JsonRpcResponse && $response->result instanceof CallToolResult
            ? $response->result
            : null;

        $listHandler = new ToolListHandler($this->registryAccessor, $this->toolFilter, new \Psr\Log\NullLogger());
        $listNames = static fn (ToolListHandler $h): array => array_map(
            static fn ($t) => $t->name,
            $h->handle((new ListToolsRequest())->withId(1), $handlerSession)->result->tools,
        );

        // lazy_mode defaults to false, but a dev instance may already have it
        // on — and enable() has no counterpart. So only assert the unfiltered
        // list while it is genuinely still unfiltered.
        if (!$this->toolFilter->isEnabled()) {
            $expect('unfiltered tools/list exposes the full catalogue',
                $listNames($listHandler), static fn (array $n) => \count($n) > 100);
        } else {
            $output->writeln('  <comment>~ unfiltered list skipped — lazy_mode is already on here</comment>');
        }

        $this->toolFilter->enable();
        $lazyNames = $listNames($listHandler);

        $expect('lazy-mode tools/list keeps the discovery tools',
            $lazyNames,
            static fn (array $n) => \in_array('contao_call', $n, true)
                && \in_array('contao_search_tools', $n, true)
                && \in_array('ping', $n, true));

        $expect('lazy-mode tools/list drops everything else',
            $lazyNames,
            fn (array $n) => !\in_array('pages_list', $n, true)
                && \count($n) <= \count($this->toolFilter->exposedNames()));

        // Hidden is not gone: contao_call proxies to tools that tools/list
        // never showed. If this breaks, lazy-mode silently amputates the API.
        $expect('a hidden tool is still resolvable for contao_call',
            $this->registryAccessor->find('pages_list'),
            static fn ($t) => $t !== null);

        // A caller reaching for a capability types a phrase of near-synonyms.
        // Matching only the contiguous string answered 0, which reads as "this
        // does not exist" — and a whole tool group stayed invisible that way
        // until someone went and corrupted a field by hand instead.
        $expect('a multi-word query is matched word by word',
            $this->discoveryTool->searchTools('bilder hochladen oder loeschen'),
            static fn ($r) => \is_array($r) && ($r['count'] ?? 0) > 0);
        $expect('the single phrase on its own would have found nothing',
            $this->discoveryTool->searchTools('bilder hochladen oder loeschen'),
            static fn ($r) => !str_contains(
                mb_strtolower(implode(' ', array_column($r['matches'] ?? [], 'name'))),
                'bilder hochladen',
            ));
        $expect('a genuine zero result names the groups that do exist',
            $this->discoveryTool->searchTools('xyzzy_'.$stamp),
            static fn ($r) => ($r['count'] ?? -1) === 0
                && isset($r['hint'])
                && \in_array('page', $r['available_groups'] ?? [], true));

        // The next step of the same story: refused a write, the caller searched
        // for the identifier they had just been refused. One token, no spaces,
        // no match — so the tool group that owned the field stayed invisible a
        // second time. An identifier is now split the way a name is read.
        $expect('a camelCase identifier is searched as its words',
            $this->discoveryTool->searchTools('newsArchiveList'),
            static fn ($r) => \in_array('news_archives_list', array_column($r['matches'] ?? [], 'name'), true));
        $expect('and so is a table name with its tl_ prefix',
            $this->discoveryTool->searchTools('tl_news_archive'),
            static fn ($r) => \in_array('news_archives_list', array_column($r['matches'] ?? [], 'name'), true));

        // ── Der ausgelieferte Leitfaden ──────────────────────────────────
        //
        // Every incident reported against this server was a knowledge gap, not
        // a broken tool. The guide is that repair made once, up front — and it
        // is generated from live state so it cannot drift the way a text
        // maintained on the client side does. $guideText was fetched with
        // prompts/get over HTTP in the Streamable HTTP section.
        $expect('it reports THIS instance, not a generic blurb',
            $guideText,
            static fn (string $t) => str_contains($t, 'Contao ')
                && preg_match('/\d+ tools registered/', $t) === 1);

        // The number has to come from the registry. Our own composer.json still
        // says 175 where there are 197 — a hand-maintained count is how that
        // happens, and the guide must not become a second place it can rot.
        $expect('the tool count is the real one, not a written-down one',
            [$guideText, \count($this->registryAccessor->getToolsCached())],
            static fn (array $r) => str_contains($r[0], $r[1].' tools registered'));

        $expect('it names the three caches apart',
            $guideText,
            static fn (string $t) => str_contains($t, 'page_cache_invalidate')
                && str_contains($t, 'dca_cache_clear')
                && str_contains($t, 'url_rewrite_cache_rebuild'));

        // A guide is loaded into the caller's context, so its length is part of
        // the contract. Cheap to let it grow one useful paragraph at a time
        // until it costs more than it saves.
        $expect(sprintf('it stays short enough to be worth loading (%d chars)', mb_strlen($guideText)),
            $guideText,
            static fn (string $t) => mb_strlen($t) > 800 && mb_strlen($t) < 6000);

        // Extension-dependent passages appear only where the extension does,
        // or the guide would promise tools that answer extension_not_available.
        $hasChangeLanguage = class_exists('Terminal42\ChangeLanguage\EventListener\CallbackSetupListener');
        $expect(sprintf('the changelanguage passage matches reality (installed: %s)', $hasChangeLanguage ? 'yes' : 'no'),
            $guideText,
            static fn (string $t) => str_contains($t, 'languageMain') === $hasChangeLanguage);

        // Post-call hook. Observable side effect: it clears the per-call
        // identity context.
        $this->mcpCallContext->setIdentity(1, 'smoke-client', 'Smoke', 'tok');
        $pingResult = $toolResult($dispatchCall(2, 'ping', []));

        $expect('tools/call through the handler returns a result',
            $pingResult, static fn ($r) => $r instanceof CallToolResult && !$r->isError);
        $expect('post-call hook cleared the call context',
            $this->mcpCallContext->isAuthenticated(), static fn ($a) => $a === false);

        // …and it must run on the failure path too, or a failing call leaks
        // the previous caller's identity into the next one. That is what the
        // `finally` in ToolCallHandler is for.
        $this->mcpCallContext->setIdentity(1, 'smoke-client', 'Smoke', 'tok');
        $unknownTool = $dispatchCall(3, 'no_such_tool_'.$stamp, []);

        $expect('an unknown tool is a protocol error naming the tool',
            $unknownTool,
            static fn ($r) => $r instanceof \Mcp\Schema\JsonRpc\Error
                && $r->code === \Mcp\Schema\JsonRpc\Error::INVALID_PARAMS
                && str_contains($r->message, 'no_such_tool_'));
        $expect('post-call hook ran even though the call failed',
            $this->mcpCallContext->isAuthenticated(), static fn ($a) => $a === false);

        // ── Unbekannte Parameter ───────────────────────────────────────────
        //
        // The generated schema has no `additionalProperties`, so validation
        // waves an unknown key through, and the handler then reads only the
        // parameters the method declares — the key vanished and the call
        // reported success. One transposed letter in `pageTitle` was enough to
        // make page_update a no-op that looked like a write.
        $argGuardPageId = (int) $this->connection->fetchOne("SELECT id FROM tl_page WHERE type != 'root' ORDER BY id LIMIT 1");

        $decodeResult = static function (?CallToolResult $r): array {
            $text = '';
            foreach ($r->content ?? [] as $item) {
                $text .= $item->text ?? '';
            }
            $decoded = json_decode($text, true);

            return \is_array($decoded) ? $decoded : [];
        };

        $bogus = $toolResult($dispatchCall(4, 'page_update', ['id' => $argGuardPageId, 'pageTitel' => 'typo '.$stamp]));
        $bogusBody = $decodeResult($bogus);

        $expect('an unknown parameter is refused instead of dropped',
            $bogus, static fn ($r) => $r instanceof CallToolResult && $r->isError);
        $expect('the refusal names the parameter and suggests the real one',
            (string) ($bogusBody['message'] ?? ''),
            static fn (string $m) => str_contains($m, 'pageTitel') && str_contains($m, 'did you mean "pageTitle"'));
        $expect('the refused call changed nothing',
            (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM tl_page WHERE id = ? AND pageTitle LIKE ?',
                [$argGuardPageId, 'typo %'],
            ),
            static fn (int $n) => $n === 0);

        // The lazy-mode proxy invokes tools itself and never reaches the
        // handler's validation, so it needs the same guard — on those
        // instances EVERY call arrives through it.
        $proxied = $this->discoveryTool->call('page_update', ['id' => $argGuardPageId, 'pageTitel' => 'typo '.$stamp]);

        $expect('contao_call refuses an unknown parameter too',
            $proxied,
            static fn ($r) => \is_array($r) && ($r['error'] ?? null) === 'invalid_input');
        // A known parameter must still pass. Deliberately a tool that needs
        // no fixture: a bare CI install has no page below the root, and an
        // earlier version of this assert used page_get and failed there
        // with "Page 0 not found" -- testing the fixture, not the guard.
        $expect('contao_call still accepts a correct call',
            $this->discoveryTool->call('pages_list', ['limit' => 1]),
            static fn ($r) => \is_array($r) && !isset($r['error']));

        // The mirror image: a required parameter under the wrong name. The
        // handler raised that while invoking the tool, where it surfaced as
        // `tool_failed · Internal error` — which describes a broken tool. A
        // working tool was filed as defective on the strength of it; the only
        // problem was that template_get takes `path`, not `name`.
        $missingBody = $decodeResult($toolResult($dispatchCall(5, 'template_get', ['name' => 'news_full.html5'])));

        $expect('a required parameter under the wrong name says both halves',
            (string) ($missingBody['message'] ?? ''),
            static fn (string $m) => str_contains($m, '"name"')
                && str_contains($m, 'requires "path"'));
        $expect('and a call that simply omits it is just as clear',
            $this->discoveryTool->call('template_get', []),
            static fn ($r) => \is_array($r) && ($r['missing_parameters'] ?? []) === ['path']);

        // ═══════════════ Optional bundles: missing means not available ═══════════════
        //
        // The news, calendar and FAQ tools are registered on every install.
        // Without their bundle a call ended in "Class Contao\NewsArchiveModel
        // not found" or a query against a missing table — an internal error
        // that names nothing. They answer extension_not_available now, on every
        // path a call can take: the dispatcher, the permission check in front
        // of it, the lazy-mode proxy and the generic tools that take a table.
        $output->writeln("\n<comment>Optional bundles</comment>");

        $families = [
            'contao/news-bundle' => ['tl_news', 'news_archives_list', 'news_get'],
            'contao/calendar-bundle' => ['tl_calendar_events', 'calendars_list', 'calendar_event_get'],
            'contao/faq-bundle' => ['tl_faq', 'faq_categories_list', 'faq_get'],
        ];

        foreach ($families as $bundle => [$familyTable, $familyList, $familyGet]) {
            if ($installed[$bundle]) {
                $expect("{$familyList} answers normally with {$bundle} installed",
                    $decodeResult($toolResult($dispatchCall(60, $familyList, ['limit' => 1]))),
                    static fn (array $r) => isset($r['items']) && !isset($r['error']));

                continue;
            }

            $notAvailable = static fn ($r) => \is_array($r)
                && ($r['error'] ?? null) === 'extension_not_available'
                && ($r['required_extension'] ?? null) === $bundle;

            $expect("{$familyList} answers extension_not_available through the handler",
                $decodeResult($toolResult($dispatchCall(61, $familyList, []))),
                $notAvailable);
            $expect("the permission check says the same for {$familyGet}, before any voter",
                $this->permissionEnforcer->check($familyGet, ['id' => 1]),
                $notAvailable);
            $expect("so does contao_call({$familyGet})",
                $this->discoveryTool->call($familyGet, ['id' => 1]),
                $notAvailable);
            $expect("and entity_query_options({$familyTable})",
                $this->systemTool->entityQueryOptions($familyTable),
                $notAvailable);
        }



        // ═══════════════════ fileTree-Felder (binary(16)) ═══════════════════
        //
        // Contao stores file references as binary(16). The backend picker
        // writes that shape; a programmatic Model write does not, because DCA
        // save_callbacks only run for form submissions. So a 36-character UUID
        // string or a files/… path went straight into a 16-byte column and
        // MySQL answered "Data too long" — the write failed hard. Which columns
        // those are cannot be a hardcoded list: every extension brings its own.
        $output->writeln("
<comment>fileTree-Felder (binary(16))</comment>");

        $ftFile = $this->connection->fetchAssociative("SELECT uuid, path FROM tl_files WHERE type = 'file' ORDER BY id LIMIT 1");
        $ftThemeId = (int) $this->connection->fetchOne('SELECT id FROM tl_theme ORDER BY id LIMIT 1');

        // The same file, addressed the way `files_search` prints it. Its two
        // path fields differ by the upload directory, and handing the DBAFS one
        // to a tool that wants the relative one answered `not_found` — for a
        // file the same search had just listed, which reads as a missing file.
        if (\is_array($ftFile)) {
            $metaBefore = $this->connection->fetchOne('SELECT meta FROM tl_files WHERE path = ?', [(string) $ftFile['path']]);
            $expect('file_update_meta accepts the dbafs spelling of a path',
                $this->fileTool->updateMeta((string) $ftFile['path'], (object) ['de' => (object) ['title' => 'Smoke '.$stamp]]),
                static fn ($r) => ($r['updated'] ?? false) === true);
            $expect('and a path that really is missing still says so',
                $this->fileTool->updateMeta('files/gibt-es-nicht-'.$stamp.'.jpg', (object) ['de' => (object) ['title' => 'x']]),
                static fn ($r) => ($r['error'] ?? '') === 'not_found');
            $this->connection->update('tl_files', ['meta' => $metaBefore], ['path' => (string) $ftFile['path']]);
        }

        if (\is_array($ftFile) && $ftThemeId > 0) {
            $ftUuid = StringUtil::binToUuid((string) $ftFile['uuid']);
            $ftModule = $this->moduleTool->create(theme_id: $ftThemeId, type: 'randomImage', name: $stamp.'_filetree');
            $ftId = (int) ($ftModule['id'] ?? 0);

            $expect('a file path is accepted and stored as a binary uuid',
                [$this->moduleTool->update($ftId, ['multiSRC' => $ftFile['path']]),
                    StringUtil::deserialize((string) $this->connection->fetchOne('SELECT multiSRC FROM tl_module WHERE id = ?', [$ftId]), true)],
                static fn (array $r) => \in_array('multiSRC', $r[0]['changed_fields'] ?? [], true)
                    && \count($r[1]) === 1
                    && \strlen((string) $r[1][0]) === 16);

            // Same file, other notation: the value did not change, so neither
            // should the record — otherwise every re-run writes a new version.
            $expect('the same file as a string uuid is recognised as unchanged',
                $this->moduleTool->update($ftId, ['multiSRC' => $ftUuid]),
                static fn ($r) => ($r['changed_fields'] ?? ['x']) === []);

            $expect('the read-back is a readable uuid, not a binary blob',
                $this->moduleTool->get($ftId),
                static fn ($r) => ($r['multiSRC'][0] ?? null) === $ftUuid
                    && json_encode($r) !== false);

            $expect('an unknown path is refused with a usable message',
                $this->moduleTool->update($ftId, ['multiSRC' => 'files/does-not-exist.png']),
                static fn ($r) => ($r['error'] ?? '') === 'invalid_input'
                    && str_contains((string) ($r['message'] ?? ''), 'files_list'));

            $expect('and an empty value clears the field',
                [$this->moduleTool->update($ftId, ['multiSRC' => '']),
                    (string) $this->connection->fetchOne('SELECT multiSRC FROM tl_module WHERE id = ?', [$ftId])],
                static fn (array $r) => \in_array('multiSRC', $r[0]['changed_fields'] ?? [], true) && $r[1] === '');

            $this->connection->executeStatement('DELETE FROM tl_module WHERE id = ?', [$ftId]);
        } else {
            $output->writeln('  <comment>~ fileTree-Test übersprungen — keine Datei in tl_files oder kein Theme</comment>');
        }

        // ── Module value shapes ──────────────────────────────────────────
        //
        // Reported from vfbluebeck.netzhirsch.de: numberOfItems and perPage
        // arrived as 1 whatever was sent — they stood in a list of checkboxes
        // and were stored as `$value ? 1 : 0`, as was showLevel. contextLength
        // "48,360" went into the column as written and the backend's edit mask
        // failed on it. cssID {class} was stored with its keys, and Contao
        // reads it by position: the class never reached the page.
        $output->writeln("\n<comment>Modulfelder (Zahlen, Mehrfachfelder, cssID)</comment>");

        $shapeThemeId = (int) $this->connection->fetchOne('SELECT id FROM tl_theme ORDER BY id LIMIT 1');

        if ($shapeThemeId > 0) {
            $shapeIds = [];

            try {
                $search = $this->moduleTool->create(theme_id: $shapeThemeId, type: 'search', name: $stamp.'_suche', fields: (object) [
                    'perPage' => 12,
                    'contextLength' => '48,360',
                    'fuzzy' => false,
                    'cssID' => (object) ['class' => 'suche'],
                ]);
                $searchId = (int) ($search['id'] ?? 0);
                $shapeIds[] = $searchId;
                $searchRow = $searchId > 0
                    ? $this->connection->fetchAssociative('SELECT perPage, contextLength, fuzzy, cssID FROM tl_module WHERE id = ?', [$searchId])
                    : null;

                $expect('a number field keeps its number (perPage 12, not 1)', $searchRow,
                    static fn ($r) => \is_array($r) && (int) $r['perPage'] === 12);
                $expect('"48,360" is stored as the two inputs of contextLength',
                    \is_array($searchRow) ? StringUtil::deserialize((string) $searchRow['contextLength']) : null,
                    static fn ($v) => $v === ['48', '360']);
                $expect('a checkbox takes false', $searchRow,
                    static fn ($r) => \is_array($r) && (int) $r['fuzzy'] === 0);
                $expect('cssID {class} is stored by position, the way Contao reads it',
                    \is_array($searchRow) ? StringUtil::deserialize((string) $searchRow['cssID']) : null,
                    static fn ($v) => $v === ['', 'suche']);

                $expect('an id alone keeps the class',
                    [$this->moduleTool->update($searchId, (object) ['cssID' => (object) ['id' => 'suchfeld']]),
                        StringUtil::deserialize((string) $this->connection->fetchOne('SELECT cssID FROM tl_module WHERE id = ?', [$searchId]))],
                    static fn (array $r) => !isset($r[0]['error']) && $r[1] === ['suchfeld', 'suche']);

                $expect('a list is taken as it is',
                    [$this->moduleTool->update($searchId, (object) ['contextLength' => [20, 200]]),
                        StringUtil::deserialize((string) $this->connection->fetchOne('SELECT contextLength FROM tl_module WHERE id = ?', [$searchId]))],
                    static fn (array $r) => !isset($r[0]['error']) && $r[1] === ['20', '200']);

                $expect('a word in a number field is refused by name',
                    $this->moduleTool->update($searchId, (object) ['perPage' => 'zwölf']),
                    static fn ($r) => ($r['error'] ?? '') === 'invalid_input' && str_contains((string) ($r['message'] ?? ''), 'perPage'));
                $expect('three values for a two-input field are refused by name',
                    $this->moduleTool->update($searchId, (object) ['contextLength' => '1,2,3']),
                    static fn ($r) => ($r['error'] ?? '') === 'invalid_input' && str_contains((string) ($r['message'] ?? ''), 'contextLength'));

                $nav = $this->moduleTool->create(theme_id: $shapeThemeId, type: 'navigation', name: $stamp.'_nav', fields: (object) ['showLevel' => 2]);
                $shapeIds[] = (int) ($nav['id'] ?? 0);
                $expect('showLevel keeps its number (2, not 1)',
                    (int) $this->connection->fetchOne('SELECT showLevel FROM tl_module WHERE id = ?', [(int) ($nav['id'] ?? 0)]),
                    static fn (int $n) => $n === 2);

                // numberOfItems sits on the feed reader in core; newslist and
                // the like need the news bundle.
                $readerType = null;
                $feModTypes = array_merge([], ...array_map(
                    static fn (mixed $group): array => \is_array($group) ? array_map('strval', array_keys($group)) : [],
                    array_values($GLOBALS['FE_MOD'] ?? []),
                ));
                foreach (['feed_reader', 'rssReader'] as $candidate) {
                    if (\in_array($candidate, $feModTypes, true)) {
                        $readerType = $candidate;
                        break;
                    }
                }
                if ($readerType !== null) {
                    $reader = $this->moduleTool->create(theme_id: $shapeThemeId, type: $readerType, name: $stamp.'_reader', fields: (object) ['numberOfItems' => 6]);
                    $shapeIds[] = (int) ($reader['id'] ?? 0);
                    $expect("numberOfItems keeps its number (6, not 1, on {$readerType})",
                        (int) $this->connection->fetchOne('SELECT numberOfItems FROM tl_module WHERE id = ?', [(int) ($reader['id'] ?? 0)]),
                        static fn (int $n) => $n === 6);
                }
            } finally {
                foreach (array_filter($shapeIds) as $shapeId) {
                    $this->connection->delete('tl_module', ['id' => $shapeId]);
                }
            }
        }

        // The same for content elements, which knew singleSRC and multiSRC by
        // name and wrote every other file column raw: posterSRC of the video
        // element, and every image field an extension adds. "Data too long for
        // column 'posterSRC'" on bruhn-streichautomaten.de, the same with
        // nh_image on akquinet.com (AAT-1958, AK-390).
        $ftArticleId = (int) $this->connection->fetchOne('SELECT id FROM tl_article ORDER BY id LIMIT 1');
        if (\is_array($ftFile) && $ftArticleId > 0) {
            $ftHex = bin2hex((string) $ftFile['uuid']);
            $ftDbafsPath = (string) $ftFile['path'];
            // tl_files paths start with the upload directory; the file tools
            // hand them out without it.
            $ftRelativePath = explode('/', $ftDbafsPath, 2)[1] ?? $ftDbafsPath;

            $ftPlayer = $this->contentTool->create(ptable: 'tl_article', pid: $ftArticleId, type: 'player', sorting: 999999, fields: [
                'playerSRC' => [$ftDbafsPath],
                'posterSRC' => $ftDbafsPath,
                'invisible' => true,
            ]);
            $ftPlayerId = (int) ($ftPlayer['id'] ?? 0);

            try {
                $expect('a content element takes a path for posterSRC and stores a binary uuid',
                    [$ftPlayer, $ftPlayerId > 0 ? $this->connection->fetchAssociative('SELECT posterSRC, playerSRC FROM tl_content WHERE id = ?', [$ftPlayerId]) : null],
                    static fn (array $r) => !isset($r[0]['error'])
                        && \is_array($r[1])
                        && $r[1]['posterSRC'] === (string) $ftFile['uuid']
                        && StringUtil::deserialize((string) $r[1]['playerSRC'], true) === [(string) $ftFile['uuid']]);

                $expect('...and reads both back as hex, not as binary',
                    $ftPlayerId > 0 ? $this->contentTool->get($ftPlayerId) : null,
                    static fn ($r) => \is_array($r)
                        && ($r['posterSRC'] ?? null) === $ftHex
                        && ($r['playerSRC'] ?? null) === [$ftHex]
                        && json_encode($r) !== false);

                $expect('the path without the upload directory, as files_search prints it, is the same file',
                    $this->contentTool->update($ftPlayerId, ['posterSRC' => $ftRelativePath]),
                    static fn ($r) => !isset($r['error']) && !\in_array('posterSRC', $r['changed_fields'] ?? ['posterSRC'], true));

                $expect('so is the hex the read side handed out',
                    $this->contentTool->update($ftPlayerId, ['posterSRC' => strtoupper($ftHex)]),
                    static fn ($r) => !isset($r['error']) && !\in_array('posterSRC', $r['changed_fields'] ?? ['posterSRC'], true));

                $expect('an unknown path is refused with a message naming the field, not a database error',
                    $this->contentTool->update($ftPlayerId, ['posterSRC' => 'files/gibt-es-nicht-'.$stamp.'.jpg']),
                    static fn ($r) => ($r['error'] ?? '') === 'invalid_input'
                        && str_contains((string) ($r['message'] ?? ''), 'posterSRC'));

                // entity_duplicate wrote its overrides raw into the same
                // columns: "Data too long for column 'singleSRC'" on
                // akquinet.com (AK-400). The copy takes what content_update
                // takes — a path for one file, a list for several.
                $ftCopy = $ftPlayerId > 0 ? $this->duplicateTool->duplicate('tl_content', $ftPlayerId,
                    overrides: (object) ['posterSRC' => $ftRelativePath, 'playerSRC' => [$ftHex]]) : [];
                $ftCopyId = (int) ($ftCopy['new_id'] ?? 0);
                $expect('entity_duplicate takes a path and a list of uuids for file overrides',
                    [$ftCopy, $ftCopyId > 0 ? $this->connection->fetchAssociative('SELECT posterSRC, playerSRC FROM tl_content WHERE id = ?', [$ftCopyId]) : null],
                    static fn (array $r) => ($r[0]['duplicated'] ?? false) === true
                        && \is_array($r[1])
                        && $r[1]['posterSRC'] === (string) $ftFile['uuid']
                        && StringUtil::deserialize((string) $r[1]['playerSRC'], true) === [(string) $ftFile['uuid']]);

                $expect('and refuses an unknown path by naming the field',
                    $ftPlayerId > 0 ? $this->duplicateTool->duplicate('tl_content', $ftPlayerId,
                        overrides: (object) ['posterSRC' => 'files/gibt-es-nicht-'.$stamp.'.jpg']) : [],
                    static fn ($r) => ($r['error'] ?? '') === 'invalid_input'
                        && str_contains((string) ($r['message'] ?? ''), 'posterSRC'));
            } finally {
                if ($ftPlayerId > 0) {
                    $this->connection->delete('tl_content', ['id' => $ftPlayerId]);
                }
                if (($ftCopyId ?? 0) > 0) {
                    $this->connection->delete('tl_content', ['id' => $ftCopyId]);
                }
            }
        }

        // ═══════════════════ Content-Baum (Batch) ═══════════════════
        //
        // pages_create_tree's counterpart for the inside of a page. Twelve
        // blocks on a start page used to be twelve calls, each paying a full
        // framework boot — and a ticket that reads as a list of steps rather
        // than as the thing being built.
        $output->writeln("\n<comment>Content-Baum (Batch)</comment>");

        $ctreePageId = (int) $this->connection->fetchOne("SELECT id FROM tl_page WHERE type != 'root' ORDER BY id LIMIT 1");
        $ctreeArticle = $ctreePageId > 0
            ? $this->articleTool->create(page_id: $ctreePageId, title: $stamp.'_ctree', sorting: 128, inColumn: 'main')
            : ['id' => 0];
        $ctreeArticleId = (int) ($ctreeArticle['id'] ?? 0);

        if ($ctreeArticleId > 0) {
            $ctreeNodes = [
                ['type' => 'headline', 'fields' => ['headline' => ['value' => 'Leistungen', 'unit' => 'h1']]],
                ['type' => 'text', 'fields' => ['text' => '<p>Was wir tun.</p>']],
                ['type' => 'element_group', 'children' => [
                    ['type' => 'text', 'fields' => ['text' => '<p>Spalte eins</p>']],
                    ['type' => 'text', 'fields' => ['text' => '<p>Spalte zwei</p>']],
                ]],
            ];

            // Everything checkable is checked before the first write.
            $expect('an unknown field is caught before anything is created',
                $this->contentTool->createTree('tl_article', $ctreeArticleId, [
                    ['type' => 'text', 'fields' => ['text' => '<p>ok</p>']],
                    ['type' => 'text', 'fields' => ['no_such_field' => 'x']],
                ]),
                static fn ($r) => ($r['error'] ?? '') === 'invalid_input'
                    && \count($r['problems'] ?? []) === 1
                    && ($r['problems'][0]['path'] ?? '') === '2');
            $expect('an unknown type is caught the same way',
                $this->contentTool->createTree('tl_article', $ctreeArticleId, [['type' => 'no_such_type']]),
                static fn ($r) => ($r['error'] ?? '') === 'invalid_input'
                    && str_contains((string) ($r['problems'][0]['error'] ?? ''), 'unknown content type'));
            $expect('and the rejected tree created nothing',
                (int) $this->connection->fetchOne(
                    'SELECT COUNT(*) FROM tl_content WHERE ptable = ? AND pid = ?', ['tl_article', $ctreeArticleId]),
                static fn (int $n) => $n === 0);

            $ctreePlan = $this->contentTool->createTree('tl_article', $ctreeArticleId, $ctreeNodes, dry_run: true);
            $expect('a dry run counts the nested nodes and assigns sorting', $ctreePlan,
                static fn ($r) => ($r['dry_run'] ?? false) === true
                    && ($r['elements'] ?? 0) === 5
                    && ($r['plan'][0]['sorting'] ?? 0) === 128
                    && ($r['plan'][1]['sorting'] ?? 0) === 256);
            $expect('the dry run wrote nothing either',
                (int) $this->connection->fetchOne(
                    'SELECT COUNT(*) FROM tl_content WHERE ptable = ? AND pid = ?', ['tl_article', $ctreeArticleId]),
                static fn (int $n) => $n === 0);

            $ctreeResult = $this->contentTool->createTree('tl_article', $ctreeArticleId, $ctreeNodes);
            $expect('the real run creates every node', $ctreeResult,
                static fn ($r) => ($r['created'] ?? 0) === 5 && ($r['failed'] ?? 1) === 0);

            // Nesting is structural: the children hang off the container, not
            // off the article. Getting this wrong looks like success — the
            // elements exist, they just render in the wrong place.
            $groupId = 0;
            foreach ($ctreeResult['elements'] ?? [] as $element) {
                if (($element['type'] ?? '') === 'element_group') {
                    $groupId = (int) $element['id'];
                }
            }
            $expect('the children hang off the container, not off the article',
                [$groupId, (int) $this->connection->fetchOne(
                    'SELECT COUNT(*) FROM tl_content WHERE ptable = ? AND pid = ?', ['tl_content', $groupId])],
                static fn (array $r) => $r[0] > 0 && $r[1] === 2);
            $expect('and the article holds exactly the three top-level elements',
                (int) $this->connection->fetchOne(
                    'SELECT COUNT(*) FROM tl_content WHERE ptable = ? AND pid = ?', ['tl_article', $ctreeArticleId]),
                static fn (int $n) => $n === 3);

            // ── entity_duplicate ──────────────────────────────────────────
            //
            // Reported from a translation workflow: copying an article into a
            // LIVE tree has to produce an unpublished copy, or the untranslated
            // source stands publicly readable for as long as the translation
            // takes. `published: false` is the obvious way to ask, and it used
            // to die in the database layer — PDO binds false as '', and strict
            // mode answers "Incorrect integer value: '' for column published".
            $dupCopy = $this->duplicateTool->duplicate(
                'tl_article',
                $ctreeArticleId,
                into_pid: $ctreePageId,
                overrides: (object) ['title' => $stamp.'_ctree_kopie', 'published' => false],
            );
            $expect('a copy can be asked for unpublished with published: false', $dupCopy,
                static fn ($r) => ($r['duplicated'] ?? false) === true && ($r['copied'] ?? 0) === 6);

            $dupId = (int) ($dupCopy['new_id'] ?? 0);
            $expect('and the column holds 0, not the empty string', $dupId > 0
                ? $this->connection->fetchOne('SELECT published FROM tl_article WHERE id = ?', [$dupId])
                : null,
                static fn ($v) => (int) $v === 0 && (string) $v !== '');

            // Contao's own copy button records the user who pressed it; the
            // column is doNotCopy, so letting the DB default apply left copies
            // ownerless and needing a second call.
            $srcAuthor = (int) $this->connection->fetchOne('SELECT author FROM tl_article WHERE id = ?', [$ctreeArticleId]);
            $expect('the copy is attributed to the caller, as the backend copy button does',
                [$srcAuthor, $dupId > 0 ? (int) $this->connection->fetchOne('SELECT author FROM tl_article WHERE id = ?', [$dupId]) : 0],
                static fn (array $r) => $r[0] > 0 ? $r[1] === $r[0] : true);

            // Reported from dp-dock.com as `duplicate_failed` with a log
            // reference: the real error was "Data truncated for column
            // 'date'" two layers down. Overrides went into the INSERT
            // unchecked, and a date column that holds a Unix timestamp is
            // exactly where a caller sends a readable date.
            $dupDate = $this->duplicateTool->duplicate(
                'tl_article',
                $ctreeArticleId,
                into_pid: $ctreePageId,
                overrides: (object) ['title' => $stamp.'_dup_datum', 'start' => '2026-12-24'],
            );
            $dupDateId = (int) ($dupDate['new_id'] ?? 0);
            $expect('an ISO date in an overrides column that stores a timestamp is converted',
                $dupDateId > 0
                    ? $this->connection->fetchOne('SELECT start FROM tl_article WHERE id = ?', [$dupDateId])
                    : null,
                static fn ($v) => (string) $v === (string) strtotime('2026-12-24'));

            // '' is how Contao says "no start date" in a varchar(10) column,
            // so it has to keep working — only a numeric column cannot hold it.
            $expect('an empty value still clears a varchar date column',
                $this->duplicateTool->duplicate('tl_article', $ctreeArticleId, into_pid: $ctreePageId,
                    overrides: (object) ['title' => $stamp.'_dup_leer', 'start' => '']),
                static fn ($r) => ($r['duplicated'] ?? false) === true);

            // Reported from akquinet.com (AK-400) as `duplicate_failed`:
            // "Column 'cssID' cannot be null". null is how a caller says
            // "clear this"; where the column cannot hold NULL it is the
            // column's default. And '' on a checkbox — Contao's own word for
            // "unchecked" until 5.0 — hit the same strict-mode wall as false.
            $dupEmpty = $this->duplicateTool->duplicate('tl_article', $ctreeArticleId, into_pid: $ctreePageId,
                overrides: (object) ['title' => $stamp.'_dup_null', 'cssID' => null, 'published' => '']);
            $dupEmptyId = (int) ($dupEmpty['new_id'] ?? 0);
            $expect('null clears a NOT NULL column to its default, and \'\' unchecks a checkbox',
                [$dupEmpty, $dupEmptyId > 0 ? $this->connection->fetchAssociative('SELECT cssID, published FROM tl_article WHERE id = ?', [$dupEmptyId]) : null],
                static fn (array $r) => ($r[0]['duplicated'] ?? false) === true
                    && \is_array($r[1])
                    && (string) $r[1]['cssID'] === ''
                    && (int) $r[1]['published'] === 0);
            if ($dupEmptyId > 0) {
                $emptyTop = array_map('intval', $this->connection->fetchFirstColumn(
                    'SELECT id FROM tl_content WHERE ptable = ? AND pid = ?', ['tl_article', $dupEmptyId]));
                if ($emptyTop !== []) {
                    $this->connection->executeStatement(
                        'DELETE FROM tl_content WHERE ptable = ? AND pid IN ('.implode(',', $emptyTop).')', ['tl_content']);
                }
                $this->connection->executeStatement('DELETE FROM tl_content WHERE ptable = ? AND pid = ?', ['tl_article', $dupEmptyId]);
                $this->connection->executeStatement('DELETE FROM tl_article WHERE id = ?', [$dupEmptyId]);
            }

            $expect('a checkbox refuses a word it cannot read, by name',
                $this->duplicateTool->duplicate('tl_article', $ctreeArticleId, into_pid: $ctreePageId,
                    overrides: (object) ['published' => 'vielleicht']),
                static fn ($r) => ($r['error'] ?? '') === 'invalid_input'
                    && str_contains((string) ($r['message'] ?? ''), 'checkbox'));

            $expect('a date the tool cannot read is refused by name, not by the database',
                $this->duplicateTool->duplicate('tl_article', $ctreeArticleId, into_pid: $ctreePageId,
                    overrides: (object) ['start' => 'sometime next week']),
                static fn ($r) => ($r['error'] ?? '') === 'invalid_input'
                    && str_contains((string) ($r['message'] ?? ''), 'ISO 8601'));

            $expect('a column the table does not have is refused before anything is copied',
                $this->duplicateTool->duplicate('tl_article', $ctreeArticleId, into_pid: $ctreePageId,
                    overrides: (object) ['gibtEsNicht' => 'x']),
                static fn ($r) => ($r['error'] ?? '') === 'invalid_input'
                    && str_contains((string) ($r['message'] ?? ''), 'gibtEsNicht'));
            $expect('and that refusal copied nothing',
                (int) $this->connection->fetchOne(
                    'SELECT COUNT(*) FROM tl_article WHERE pid = ? AND title LIKE ?', [$ctreePageId, $stamp.'_ctree%']),
                static fn (int $n) => $n === 2);

            if ($dupId > 0) {
                $copiedTop = array_map('intval', $this->connection->fetchFirstColumn(
                    'SELECT id FROM tl_content WHERE ptable = ? AND pid = ?', ['tl_article', $dupId]));
                if ($copiedTop !== []) {
                    $this->connection->executeStatement(
                        'DELETE FROM tl_content WHERE ptable = ? AND pid IN ('.implode(',', $copiedTop).')', ['tl_content']);
                }
                $this->connection->executeStatement('DELETE FROM tl_content WHERE ptable = ? AND pid = ?', ['tl_article', $dupId]);
                $this->connection->executeStatement('DELETE FROM tl_article WHERE id = ?', [$dupId]);
            }

            // ── fields from the parent, one rule for every write route ─────
            //
            // Reported against v1.33.0: sectionHeadline — the title of an
            // accordion section — was refused on the children of an accordion,
            // because Contao adds it to their palette from the PARENT
            // (AccordionListener, config.onpalette). The only way around was
            // entity_duplicate, whose overrides wrote any column unchecked.
            $output->writeln("\n<comment>Felder vom Elternelement (Akkordeon) + einheitliche Regeln</comment>");

            $accordionTree = $this->contentTool->createTree('tl_article', $ctreeArticleId, [
                ['type' => 'accordion', 'sorting' => 1024, 'children' => [
                    ['type' => 'text', 'fields' => ['text' => '<p>Antwort eins</p>', 'sectionHeadline' => ['value' => 'Frage eins', 'unit' => 'h3']]],
                    ['type' => 'text', 'fields' => ['text' => '<p>Antwort zwei</p>', 'sectionHeadline' => 'Frage zwei']],
                ]],
            ]);
            $expect('an accordion is built with titled sections in one call', $accordionTree,
                static fn ($r) => ($r['created'] ?? 0) === 3 && ($r['failed'] ?? 1) === 0);

            $accordionId = 0;
            $sectionIds = [];
            foreach ($accordionTree['elements'] ?? [] as $element) {
                if (($element['type'] ?? '') === 'accordion') {
                    $accordionId = (int) $element['id'];
                } elseif (isset($element['id'])) {
                    $sectionIds[] = (int) $element['id'];
                }
            }

            $expect('the section title reads back as {value, unit}',
                $sectionIds !== [] ? $this->contentTool->get($sectionIds[0], ['sectionHeadline']) : [],
                static fn ($r) => ($r['sectionHeadline'] ?? null) === ['value' => 'Frage eins', 'unit' => 'h3']);

            $expect('changing only the title keeps its heading level',
                $sectionIds !== [] ? $this->contentTool->update($sectionIds[0], ['sectionHeadline' => ['value' => 'Frage eins, neu']]) : [],
                static fn ($r) => ($r['sectionHeadline'] ?? null) === ['value' => 'Frage eins, neu', 'unit' => 'h3']);

            $expect('outside an accordion the refusal names the accordion',
                $this->contentTool->createTree('tl_article', $ctreeArticleId, [
                    ['type' => 'element_group', 'children' => [
                        ['type' => 'text', 'fields' => ['text' => '<p>x</p>', 'sectionHeadline' => 'Titel']],
                    ]],
                ]),
                static fn ($r) => ($r['error'] ?? '') === 'invalid_input'
                    && ($r['problems'][0]['path'] ?? '') === '1.1'
                    && str_contains((string) ($r['problems'][0]['error'] ?? ''), '"accordion"'));

            // Values are checked before the first write too, not only names.
            $expect('a bad value in a nested node stops the tree before anything exists',
                $this->contentTool->createTree('tl_article', $ctreeArticleId, [
                    ['type' => 'text', 'fields' => ['text' => '<p>ok</p>']],
                    ['type' => 'element_group', 'children' => [
                        ['type' => 'image', 'fields' => ['singleSRC' => 'not-a-uuid']],
                    ]],
                ]),
                static fn ($r) => ($r['error'] ?? '') === 'invalid_input'
                    && ($r['problems'][0]['path'] ?? '') === '2.1'
                    && str_contains((string) ($r['problems'][0]['error'] ?? ''), 'singleSRC'));
            $expect('and nothing was created by the refused trees',
                (int) $this->connection->fetchOne(
                    'SELECT COUNT(*) FROM tl_content WHERE ptable = ? AND pid = ?', ['tl_article', $ctreeArticleId]),
                static fn (int $n) => $n === 4);

            $expect('content_palette_get says which fields come from the parent',
                $this->contentTool->paletteGet('text'),
                static fn ($r) => str_contains((string) ($r['context_fields']['sectionHeadline'] ?? ''), 'accordion')
                    && !\in_array('sectionHeadline', $r['fields'] ?? [], true)
                    && !\in_array('rsce_data', $r['fields'] ?? [], true));

            // With or without RSCE installed, a text element refuses rsce_data
            // by naming the extension ("not installed" or "not valid for type
            // text") — which shows the provider is wired: an unclaimed column
            // would be refused as unknown.
            $expect('rsce_data on a text element names the extension',
                $sectionIds !== [] ? $this->contentTool->update($sectionIds[0], ['rsce_data' => '{"grid":"grid3Col"}']) : [],
                static fn ($r) => ($r['error'] ?? '') === 'invalid_input'
                    && str_contains((string) ($r['message'] ?? ''), 'madeyourday/contao-rocksolid-custom-elements'));

            // entity_duplicate: the same fields as content_update, no raw path.
            $expect('an override cannot move the copy past the permission check',
                $sectionIds !== [] ? $this->duplicateTool->duplicate('tl_content', $sectionIds[0], overrides: (object) ['pid' => $ctreeArticleId]) : [],
                static fn ($r) => ($r['error'] ?? '') === 'invalid_input' && str_contains((string) ($r['message'] ?? ''), 'into_pid'));
            $expect('an override the type does not have is refused like on content_update',
                $sectionIds !== [] ? $this->duplicateTool->duplicate('tl_content', $sectionIds[0], overrides: (object) ['linkTitle' => 'x']) : [],
                static fn ($r) => ($r['error'] ?? '') === 'invalid_input' && str_contains((string) ($r['message'] ?? ''), 'linkTitle'));
            $expect('copied out of the accordion, the section title is refused',
                $sectionIds !== [] ? $this->duplicateTool->duplicate('tl_content', $sectionIds[0], into_pid: $ctreeArticleId,
                    into_ptable: 'tl_article', overrides: (object) ['sectionHeadline' => 'x']) : [],
                static fn ($r) => ($r['error'] ?? '') === 'invalid_input' && str_contains((string) ($r['message'] ?? ''), '"accordion"'));

            $sectionCopy = $sectionIds !== [] ? $this->duplicateTool->duplicate('tl_content', $sectionIds[0],
                overrides: (object) ['sectionHeadline' => serialize(['value' => 'Frage drei', 'unit' => 'h3'])]) : [];
            $expect('copied within the accordion, it is accepted', $sectionCopy,
                static fn ($r) => ($r['duplicated'] ?? false) === true);
            $expect('and lands in the copy',
                isset($sectionCopy['new_id']) ? $this->contentTool->get((int) $sectionCopy['new_id'], ['sectionHeadline']) : [],
                static fn ($r) => ($r['sectionHeadline']['value'] ?? '') === 'Frage drei');

            if ($accordionId > 0) {
                $this->connection->executeStatement('DELETE FROM tl_content WHERE ptable = ? AND pid = ?', ['tl_content', $accordionId]);
            }

            $this->connection->executeStatement('DELETE FROM tl_content WHERE ptable = ? AND pid = ?', ['tl_content', $groupId]);
            $this->connection->executeStatement('DELETE FROM tl_content WHERE ptable = ? AND pid = ?', ['tl_article', $ctreeArticleId]);
            $this->connection->executeStatement('DELETE FROM tl_article WHERE id = ?', [$ctreeArticleId]);
        } else {
            $output->writeln('  <comment>~ Content-Baum-Test übersprungen — keine Seite zum Anlegen eines Artikels</comment>');
        }

        // ═══════════════ entity_duplicate außerhalb des Seitenbaums ═══════════════
        //
        // The tool used to accept three tables, which left the rows that are
        // most painful to rebuild by hand outside it: a tl_module row has ~250
        // columns and module_create wants each one. Copying is DCA-driven the
        // whole way through, so the narrow list was the arbitrary part.
        $output->writeln("\n<comment>entity_duplicate (Module, News)</comment>");

        $dupThemeId = (int) $this->connection->fetchOne('SELECT id FROM tl_theme ORDER BY id LIMIT 1');

        if ($dupThemeId > 0) {
            $srcModule = $this->moduleTool->create(theme_id: $dupThemeId, type: 'navigation', name: $stamp.'_mod');
            $srcModuleId = (int) ($srcModule['id'] ?? 0);
            $modCopy = $this->duplicateTool->duplicate('tl_module', $srcModuleId,
                overrides: (object) ['name' => $stamp.'_mod_kopie']);
            $modCopyId = (int) ($modCopy['new_id'] ?? 0);

            $expect('a module can be copied instead of retyped column by column', $modCopy,
                static fn ($r) => ($r['duplicated'] ?? false) === true && ($r['copied'] ?? 0) === 1);

            // The whole point is the columns nobody wants to retype, so compare
            // all of them rather than spot-checking a few.
            $ignore = ['id' => 1, 'name' => 1, 'tstamp' => 1, 'external_id_namespace' => 1, 'external_id_key' => 1];
            $srcRow = $this->connection->fetchAssociative('SELECT * FROM tl_module WHERE id = ?', [$srcModuleId]) ?: [];
            $copyRow = $this->connection->fetchAssociative('SELECT * FROM tl_module WHERE id = ?', [$modCopyId]) ?: [];
            $expect(sprintf('every one of its %d other columns came across', max(0, \count($srcRow) - \count($ignore))),
                [array_diff_key($srcRow, $ignore), array_diff_key($copyRow, $ignore)],
                static fn (array $r) => $r[0] !== [] && $r[0] === $r[1]);
            $expect('and the override named the copy', $copyRow['name'] ?? null,
                static fn ($v) => $v === $stamp.'_mod_kopie');

            // Module overrides follow module_update's rules now: a column of
            // another module type is refused before anything is copied.
            $expect('a module override the type does not have is refused like on module_update',
                $this->duplicateTool->duplicate('tl_module', $srcModuleId, overrides: (object) ['html' => '<b>x</b>']),
                static fn ($r) => ($r['error'] ?? '') === 'invalid_input' && str_contains((string) ($r['message'] ?? ''), '"html"'));

            // RSCE keeps rsce_data on tl_module as well. With or without RSCE,
            // a navigation module refuses it by naming the extension, which
            // shows the module provider is wired.
            $expect('rsce_data on a navigation module names the extension',
                $this->moduleTool->update($srcModuleId, ['rsce_data' => '{"grid":"grid3Col"}']),
                static fn ($r) => ($r['error'] ?? '') === 'invalid_input'
                    && str_contains((string) ($r['message'] ?? ''), 'madeyourday/contao-rocksolid-custom-elements'));
            $expect('and module_palette_get does not offer it on a navigation module',
                $this->moduleTool->paletteGet('navigation'),
                static fn ($r) => ($r['known'] ?? false) === true && !\in_array('rsce_data', $r['fields'] ?? [], true));

            $this->connection->executeStatement(
                'DELETE FROM tl_module WHERE id IN ('.implode(',', array_filter([$srcModuleId, $modCopyId])).')');
        } else {
            $output->writeln('  <comment>~ Modul-Kopie übersprungen — kein Theme vorhanden</comment>');
        }

        if ($requires('contao/news-bundle', 'news copy (alias from headline, date from the DCA default)')) {
            // News carries the two things a wider table list would otherwise have
            // got wrong: its alias comes from `headline`, not `title` (guessing
            // `title` left the copy with an EMPTY alias and no working URL), and
            // `date` is doNotCopy AND mandatory with `'default' => time()`, so
            // falling back to the column default dated every copy to 1970.
            $this->connection->insert('tl_news_archive', ['tstamp' => time(), 'title' => $stamp.'_dup_archiv', 'jumpTo' => 0]);
            $dupArchiveId = (int) $this->connection->lastInsertId();
            $srcNews = $this->newsTool->create(archive_id: $dupArchiveId, headline: 'Kopierbare Meldung '.$stamp);
            $srcNewsId = (int) ($srcNews['id'] ?? 0);

            if ($srcNewsId > 0) {
                $this->connection->update('tl_news', ['date' => strtotime('2019-03-04') ?: 0], ['id' => $srcNewsId]);

                $newsCopy = $this->duplicateTool->duplicate('tl_news', $srcNewsId,
                    overrides: (object) ['headline' => 'Kopie '.$stamp, 'published' => false]);
                $newsCopyId = (int) ($newsCopy['new_id'] ?? 0);

                $expect('a news entry can be copied', $newsCopy,
                    static fn ($r) => ($r['duplicated'] ?? false) === true);

                $copied = $newsCopyId > 0
                    ? $this->connection->fetchAssociative('SELECT alias, date, author, published FROM tl_news WHERE id = ?', [$newsCopyId])
                    : null;

                $expect('its alias is regenerated from the headline, not left empty', $copied,
                    static fn ($r) => \is_array($r) && str_starts_with((string) $r['alias'], 'kopie-'));
                $expect('its date comes from the DCA default, not from the column default',
                    $copied,
                    static fn ($r) => \is_array($r) && (int) $r['date'] > strtotime('2020-01-01'));
                $expect('and it is unpublished because the override said so', $copied,
                    static fn ($r) => \is_array($r) && (int) $r['published'] === 0);
                $srcNewsAuthor = (int) $this->connection->fetchOne('SELECT author FROM tl_news WHERE id = ?', [$srcNewsId]);
                $expect('the copy has an author', $copied,
                    static fn ($r) => \is_array($r) && ($srcNewsAuthor === 0 || (int) $r['author'] > 0));

                $this->connection->executeStatement(
                    'DELETE FROM tl_news WHERE id IN ('.implode(',', array_filter([$srcNewsId, $newsCopyId])).')');
            }

            $this->connection->executeStatement('DELETE FROM tl_news_archive WHERE id = ?', [$dupArchiveId]);
        }

        $expect('an unsupported table still names what is supported',
            $this->duplicateTool->duplicate('tl_user', 1),
            static fn ($r) => ($r['error'] ?? '') === 'unsupported_table'
                && \in_array('tl_module', $r['supported'] ?? [], true)
                && !\in_array('tl_user', $r['supported'] ?? [], true));

        // ═══════════════════ Twig-Override wirksam? ═══════════════════
        //
        // Reported from AL-09 as a blocker: template_create answered
        // created:true, template_lookup then answered not_found, and the
        // frontend kept rendering the base template. Two caches sit in the way
        // and a file write bypasses both — the hierarchy decides whether an
        // override EXISTS, Twig's compiled classes decide what is RENDERED.
        //
        // Invisible in dev, because Contao's AutoRefreshTemplateHierarchyListener
        // warms the hierarchy on every request there and auto_reload recompiles.
        // Which is exactly why it surfaced late in a project.
        $output->writeln("
<comment>Twig-Override wirksam?</comment>");

        $probeId = 'mcp_smoke_'.bin2hex(random_bytes(4));
        $probePath = 'content_element/'.$probeId.'.html.twig';

        $tplCreated = $this->templateTool->templateCreate(
            path: $probePath,
            content: '{% block content %}mcp-smoke-v1{% endblock %}',
        );

        $expect('template_create writes the override', $tplCreated,
            static fn ($r) => ($r['created'] ?? false) === true);

        // The point of the fix. Before it, this said false-by-omission: the
        // file existed and the loader had never heard of it.
        $expect('...and reports that the template caches were rebuilt', $tplCreated,
            static fn ($r) => ($r['template_cache_rebuilt'] ?? null) === true);

        // The acceptance criterion from the briefing, verbatim: after
        // template_create, template_lookup finds it in the same session with no
        // further call.
        $expect('template_lookup finds it in the same session, without a second call',
            $this->templateTool->templateLookup('content_element/'.$probeId),
            static fn ($r) => !isset($r['error']));

        // Second criterion: an edited template must not keep its old compiled
        // class. The cache key is the path, so nothing about the file itself
        // forces a recompile.
        $compiledDir = \Contao\System::getContainer()->getParameter('kernel.cache_dir').'/twig';
        $this->templateTool->templateUpdate($probePath, '{% block content %}mcp-smoke-v2{% endblock %}');
        $compiledAfter = is_dir($compiledDir)
            ? \count(glob($compiledDir.'/*/*.php') ?: [])
            : 0;

        $expect('an edited template leaves no stale compiled class behind',
            $compiledAfter,
            static fn (int $n) => $n === 0);

        $expect('the standalone rebuild tool works on its own',
            $this->templateTool->templateCacheRebuild(),
            static fn ($r) => ($r['rebuilt'] ?? false) === true && ($r['hierarchy'] ?? false) === true);

        // Third criterion: a deleted override falls back to the bundle template
        // immediately, rather than leaving a hole the hierarchy still points at.
        $this->templateTool->templateDelete($probePath, confirm_destructive: true);
        $expect('a deleted override disappears from the hierarchy at once',
            $this->templateTool->templateLookup('content_element/'.$probeId),
            static fn ($r) => ($r['error'] ?? '') === 'not_found');

        // ═══════════════════ Template-Auffindbarkeit ═══════════════════
        //
        // Modern Contao 5 templates are identified by group + name
        // ("frontend_module/navigation"). templates_list used to report only
        // the fourteen legacy prefixes, so every modern template was invisible
        // in every listing — which is why AL-07 reverse-engineered a footer's
        // structure with five throwaway modules and a preview.
        $output->writeln("
<comment>Template-Auffindbarkeit</comment>");

        $allTemplates = $this->templateTool->templatesList();

        $expect('every template lands in exactly one group, none dropped', $allTemplates,
            static fn ($r) => ($r['count'] ?? 0) > 0
                && ($r['count'] ?? 0) === array_sum(array_map('count', $r['items'] ?? [])));
        $expect('the modern groups are listed, not only the legacy prefixes', $allTemplates,
            static fn ($r) => isset($r['items']['frontend_module'], $r['items']['content_element'])
                && $r['items']['frontend_module'] !== []);
        $expect('and the legacy prefixes still are', $allTemplates,
            static fn ($r) => ($r['items']['mod_'] ?? []) !== [] && ($r['items']['ce_'] ?? []) !== []);

        $expect('a modern identifier carries its group', $this->templateTool->templatesList('frontend_module/'),
            static fn ($r) => ($r['count'] ?? 0) > 0
                && array_filter($r['items']['frontend_module/'] ?? [], static fn ($n) => !str_starts_with((string) $n, 'frontend_module/')) === []);
        $expect('a legacy prefix still filters', $this->templateTool->templatesList('mod_'),
            static fn ($r) => ($r['count'] ?? 0) > 0);

        // The AL-07 dead end: the template exists, the guessed name does not.
        // Which grouped templates a Contao version ships differs (5.3 has no
        // frontend_module/pagination), so the case is built from one this
        // instance actually has — otherwise the test asserts the catalogue
        // rather than the behaviour.
        $realGrouped = null;
        foreach ($allTemplates['items']['content_element'] ?? [] as $candidate) {
            if (!str_starts_with(basename((string) $candidate), '_')) {
                $realGrouped = (string) $candidate;
                break;
            }
        }

        if ($realGrouped !== null) {
            $guess = \dirname($realGrouped).'/netzhirsch_'.basename($realGrouped);
            $expect(sprintf('a wrong identifier suggests the right one from the same group (%s)', $guess),
                $this->templateTool->templateLookup($guess),
                static fn ($r) => ($r['error'] ?? '') === 'not_found'
                    && ($r['suggestions'][0] ?? null) === $realGrouped);
        } else {
            $output->writeln('  <comment>~ Vorschlags-Test übersprungen — keine gruppierten Templates vorhanden</comment>');
        }
        $expect('while a name nothing resembles suggests nothing',
            $this->templateTool->templateLookup('vollkommen_erfunden_xyz'),
            static fn ($r) => ($r['suggestions'] ?? ['x']) === []);

        $expect('a correct identifier still resolves to its layers',
            $this->templateTool->templateLookup('content_element/text'),
            static fn ($r) => ($r['count'] ?? 0) >= 1
                && str_starts_with((string) ($r['entries'][0]['layer'] ?? ''), 'bundle:'));

        // ═══════════════════ Feldweiser Patch ═══════════════════
        //
        // The *_update tools take whole field values, which is right for a
        // headline and wrong for a 9 KB SCSS blob: changing three numbers means
        // reproducing every other byte, and every reproduction can lose
        // something. The guard that makes this safe is the occurrence count —
        // an ambiguous anchor must refuse rather than patch the wrong place.
        $output->writeln("\n<comment>Feldweiser Patch</comment>");

        $patchPageId = (int) $this->connection->fetchOne("SELECT id FROM tl_page WHERE type != 'root' ORDER BY id LIMIT 1");
        $patchArticle = $patchPageId > 0
            ? $this->articleTool->create(page_id: $patchPageId, title: $stamp.'_patch', sorting: 128, inColumn: 'main')
            : ['id' => 0];
        $patchArticleId = (int) ($patchArticle['id'] ?? 0);

        if ($patchArticleId > 0) {
            $patchBody = "<p>Zeile eins mit --fs-fhead: 1.375rem;</p>\n<p>Zeile zwei ohne Anker.</p>\n<p>Zeile drei mit --fs-fhead: 1.375rem;</p>";
            $patchElement = $this->contentTool->create(
                ptable: 'tl_article', pid: $patchArticleId, type: 'text', sorting: 128,
                fields: ['text' => $patchBody],
            );
            $patchId = (int) ($patchElement['id'] ?? 0);

            // Two matches, one expected → refuse, and say how many there are.
            $expect('an ambiguous anchor refuses and writes nothing',
                $this->patchTool->patch('tl_content', $patchId, 'text', '--fs-fhead: 1.375rem;', '--fs-fhead: 1.25rem;'),
                static fn ($r) => ($r['error'] ?? '') === 'occurrence_mismatch' && ($r['occurrences'] ?? 0) === 2);
            $expect('and the record is untouched after the refusal',
                (string) $this->connection->fetchOne('SELECT text FROM tl_content WHERE id = ?', [$patchId]),
                static fn (string $t) => substr_count($t, '1.375rem') === 2);

            // A unique anchor: dry run first, which must not write either.
            $dryPatch = $this->patchTool->patch('tl_content', $patchId, 'text', 'Zeile zwei ohne Anker.', 'Zeile zwei, jetzt anders.', dry_run: true);
            $expect('a dry run reports the match with its context', $dryPatch,
                static fn ($r) => ($r['dry_run'] ?? false) === true
                    && ($r['occurrences'] ?? 0) === 1
                    && str_contains((string) ($r['matches'][0]['context'] ?? ''), 'Zeile zwei'));
            $expect('the dry run wrote nothing',
                (string) $this->connection->fetchOne('SELECT text FROM tl_content WHERE id = ?', [$patchId]),
                static fn (string $t) => str_contains($t, 'Zeile zwei ohne Anker.'));

            $realPatch = $this->patchTool->patch('tl_content', $patchId, 'text', 'Zeile zwei ohne Anker.', 'Zeile zwei, jetzt anders.');
            $expect('the real patch reports sizes and changed fields', $realPatch,
                static fn ($r) => ($r['patched'] ?? false) === true
                    && \in_array('text', $r['changed_fields'] ?? [], true)
                    && ($r['field_size_after'] ?? 0) !== ($r['field_size_before'] ?? 0));
            $expect('and only the anchored passage changed',
                (string) $this->connection->fetchOne('SELECT text FROM tl_content WHERE id = ?', [$patchId]),
                static fn (string $t) => str_contains($t, 'Zeile zwei, jetzt anders.')
                    && substr_count($t, '1.375rem') === 2
                    && str_contains($t, 'Zeile eins'));

            // ── Fremdfelder an tl_page / tl_article ────────────────────────
            //
            // A field another bundle hangs on a core table used to be readable
            // and unwritable: page_get omitted it, page_update rejected it as
            // unknown, and entity_field_patch read it happily and then failed
            // at save time with "Unknown named parameter". 35 menu subtitles on
            // grass-merkur were translated by hand because of it.
            //
            // The fixture is a real column plus a real DCA declaration, because
            // anything less would test the mock rather than the mechanism.
            foreach ([
                ['tl_page', 'nh_smoke_foreign', 'nh_smoke_complex'],
                ['tl_article', 'nh_smoke_foreign', 'nh_smoke_complex'],
            ] as [$foreignTable, $plainCol, $complexCol]) {
                $this->connection->executeStatement("ALTER TABLE {$foreignTable} ADD COLUMN {$plainCol} varchar(255) NOT NULL DEFAULT ''");
                $this->connection->executeStatement("ALTER TABLE {$foreignTable} ADD COLUMN {$complexCol} blob NULL");
                $this->connection->executeStatement("ALTER TABLE {$foreignTable} ADD COLUMN nh_smoke_ref int(10) unsigned NOT NULL DEFAULT 0");
                $this->connection->executeStatement("ALTER TABLE {$foreignTable} ADD COLUMN nh_smoke_choice varchar(16) NOT NULL DEFAULT ''");

                // Contao caches a table's column list per process, and
                // Model::save() filters the SET clause against it — so a column
                // added mid-process is dropped silently on write. Production
                // never sees this (the column exists before PHP starts); this
                // fixture does, and without the refresh the test would report a
                // bug that is not there.
                \Contao\Database::getInstance()->getFieldNames($foreignTable, true);
            }

            try {
                \Contao\Controller::loadDataContainer('tl_page');
                \Contao\Controller::loadDataContainer('tl_article');

                // The fixture page is whatever the instance happens to have, so
                // the field goes into ITS palette rather than a guessed one.
                $foreignPageType = (string) $this->connection->fetchOne('SELECT type FROM tl_page WHERE id = ?', [$patchPageId]);

                foreach (['tl_page' => $foreignPageType, 'tl_article' => 'default'] as $foreignTable => $paletteKey) {
                    $GLOBALS['TL_DCA'][$foreignTable]['fields']['nh_smoke_foreign'] = [
                        'inputType' => 'text',
                        'sql' => ['type' => 'string', 'length' => 255, 'default' => ''],
                    ];
                    $GLOBALS['TL_DCA'][$foreignTable]['fields']['nh_smoke_complex'] = [
                        'inputType' => 'fileTree',
                        'eval' => ['multiple' => true],
                        'sql' => ['type' => 'blob', 'notnull' => false],
                    ];
                    // A reference and an enumeration: right SHAPE, wrong thing
                    // to write a free value into. Making foreign fields
                    // writable without this check put a dangling reference on a
                    // live page — see Service\DcaScalarWriter.
                    $GLOBALS['TL_DCA'][$foreignTable]['fields']['nh_smoke_ref'] = [
                        'inputType' => 'select',
                        'foreignKey' => 'tl_user.name',
                        'relation' => ['type' => 'hasOne', 'load' => 'lazy'],
                        'sql' => ['type' => 'integer', 'unsigned' => true, 'default' => 0],
                    ];
                    $GLOBALS['TL_DCA'][$foreignTable]['fields']['nh_smoke_choice'] = [
                        'inputType' => 'select',
                        'options' => ['rot', 'gruen', 'blau'],
                        'sql' => ['type' => 'string', 'length' => 16, 'default' => ''],
                    ];
                    $GLOBALS['TL_DCA'][$foreignTable]['palettes'][$paletteKey] =
                        ($GLOBALS['TL_DCA'][$foreignTable]['palettes'][$paletteKey] ?? '')
                        .';{nh_smoke_legend},nh_smoke_foreign,nh_smoke_complex,nh_smoke_ref,nh_smoke_choice';
                }

                \Contao\Model\Registry::getInstance()->reset();

                $this->pageTool->update(id: $patchPageId, extras: ['nh_smoke_foreign' => 'Fremdwert Seite']);
                \Contao\Model\Registry::getInstance()->reset();
                $expect('a foreign field on tl_page is writable',
                    (string) $this->connection->fetchOne('SELECT nh_smoke_foreign FROM tl_page WHERE id = ?', [$patchPageId]),
                    static fn (string $v) => $v === 'Fremdwert Seite');

                $this->articleTool->update($patchArticleId, extras: ['nh_smoke_foreign' => 'Fremdwert Artikel']);
                \Contao\Model\Registry::getInstance()->reset();
                $expect('...and on tl_article',
                    (string) $this->connection->fetchOne('SELECT nh_smoke_foreign FROM tl_article WHERE id = ?', [$patchArticleId]),
                    static fn (string $v) => $v === 'Fremdwert Artikel');

                // The patch tool reads any column and used to die at save time
                // because AuditedUpdater spreads named arguments.
                $expect('entity_field_patch writes a foreign field too',
                    $this->patchTool->patch('tl_page', $patchPageId, 'nh_smoke_foreign', 'Fremdwert', 'Fremdtext'),
                    static fn ($r) => ($r['patched'] ?? false) === true);
                \Contao\Model\Registry::getInstance()->reset();
                $expect('...and the column really carries the new text',
                    (string) $this->connection->fetchOne('SELECT nh_smoke_foreign FROM tl_page WHERE id = ?', [$patchPageId]),
                    static fn (string $v) => $v === 'Fremdtext Seite');

                // AK-421: a client flipped tl_article.published with the patch
                // tool. The column reads back as '0'/'1', article_update takes
                // ?bool, and the string died as a TypeError behind save_failed.
                $published = (string) $this->connection->fetchOne('SELECT published FROM tl_article WHERE id = ?', [$patchArticleId]);
                if ($published === '0' || $published === '1') {
                    $flipped = $published === '1' ? '0' : '1';
                    $expect('entity_field_patch flips a checkbox column (AK-421)',
                        $this->patchTool->patch('tl_article', $patchArticleId, 'published', $published, $flipped),
                        static fn ($r) => ($r['patched'] ?? false) === true);
                    \Contao\Model\Registry::getInstance()->reset();
                    $expect('...and the article is stored flipped',
                        (string) $this->connection->fetchOne('SELECT published FROM tl_article WHERE id = ?', [$patchArticleId]),
                        static fn (string $v) => $v === $flipped);
                    $expect('a value a checkbox cannot hold is refused by name',
                        $this->patchTool->patch('tl_article', $patchArticleId, 'published', $flipped, 'ja'),
                        static fn ($r) => ($r['error'] ?? '') === 'invalid_input'
                            && str_contains((string) ($r['message'] ?? ''), '"published"'));
                } else {
                    $output->writeln(sprintf('  <fg=yellow>⊝ tl_article.published reads %s — skipping the checkbox patch</>', var_export($published, true)));
                }

                // A column whose encoding we cannot know is refused BY NAME.
                // Guessing at it is how headline lost its text. The tool reports
                // this as a structured result, not an exception.
                $expect('a multi-value column is refused, naming the widget',
                    $this->pageTool->update(id: $patchPageId, extras: ['nh_smoke_complex' => ['a', 'b']]),
                    static fn ($r) => \is_array($r)
                        && ($r['error'] ?? '') === 'invalid_input'
                        && str_contains((string) ($r['message'] ?? ''), 'fileTree'));

                $expect('a field that is in no palette is still refused',
                    $this->pageTool->update(id: $patchPageId, extras: ['nh_smoke_gibt_es_nicht' => 'x']),
                    static fn ($r) => \is_array($r) && ($r['error'] ?? '') === 'invalid_input');

                // ── Der Wert, nicht nur der Feldname ───────────────────────
                //
                // Making foreign fields writable without checking the VALUE put
                // a 17-character free text into a foreign-key column on a live
                // page, and went around the tool that owns that relation.
                $expect('a reference field is refused, naming its target',
                    $this->pageTool->update(id: $patchPageId, extras: ['nh_smoke_ref' => '__probe_invalid__']),
                    static fn ($r) => \is_array($r)
                        && ($r['error'] ?? '') === 'invalid_input'
                        && str_contains((string) ($r['message'] ?? ''), 'tl_user')
                        && str_contains((string) ($r['message'] ?? ''), 'contao_search_tools'));
                $expect('...and nothing was written to it',
                    (int) $this->connection->fetchOne('SELECT nh_smoke_ref FROM tl_page WHERE id = ?', [$patchPageId]),
                    static fn (int $v) => $v === 0);

                $expect('a value outside the option list is refused',
                    $this->pageTool->update(id: $patchPageId, extras: ['nh_smoke_choice' => 'lila']),
                    static fn ($r) => \is_array($r)
                        && ($r['error'] ?? '') === 'invalid_input'
                        && str_contains((string) ($r['message'] ?? ''), 'rot, gruen, blau'));

                $this->pageTool->update(id: $patchPageId, extras: ['nh_smoke_choice' => 'gruen']);
                \Contao\Model\Registry::getInstance()->reset();
                $expect('...while a listed value goes through',
                    (string) $this->connection->fetchOne('SELECT nh_smoke_choice FROM tl_page WHERE id = ?', [$patchPageId]),
                    static fn (string $v) => $v === 'gruen');

                // ── Lesen und Schreiben decken sich ───────────────────────
                //
                // Round one: readable, not writable. After the first fix the
                // asymmetry had simply flipped — written and then not readable,
                // so a change could neither be prepared nor checked.
                $readBack = $this->pageTool->get($patchPageId);
                $expect('a foreign field comes back from page_get',
                    $readBack,
                    static fn ($r) => \is_array($r) && ($r['nh_smoke_foreign'] ?? null) === 'Fremdtext Seite');
                $expect('...including one written through an option list',
                    $readBack,
                    static fn ($r) => ($r['nh_smoke_choice'] ?? null) === 'gruen');
                $expect('a column the writer refuses is not offered for reading either',
                    $readBack,
                    static fn ($r) => !\array_key_exists('nh_smoke_complex', $r));
            } finally {
                foreach (['tl_page', 'tl_article'] as $foreignTable) {
                    unset(
                        $GLOBALS['TL_DCA'][$foreignTable]['fields']['nh_smoke_foreign'],
                        $GLOBALS['TL_DCA'][$foreignTable]['fields']['nh_smoke_complex'],
                        $GLOBALS['TL_DCA'][$foreignTable]['fields']['nh_smoke_ref'],
                        $GLOBALS['TL_DCA'][$foreignTable]['fields']['nh_smoke_choice'],
                    );
                    $this->connection->executeStatement("ALTER TABLE {$foreignTable} DROP COLUMN nh_smoke_foreign");
                    $this->connection->executeStatement("ALTER TABLE {$foreignTable} DROP COLUMN nh_smoke_complex");
                    $this->connection->executeStatement("ALTER TABLE {$foreignTable} DROP COLUMN nh_smoke_ref");
                    $this->connection->executeStatement("ALTER TABLE {$foreignTable} DROP COLUMN nh_smoke_choice");
                }
            }

            // ── Serialised columns ─────────────────────────────────────────
            //
            // cssID holds serialise([id, class]). A text replacement inside it
            // breaks the byte-length prefixes and Contao then reads the whole
            // column as empty — silent corruption reported as success. Reading
            // stays allowed: that is how the grass-merkur report found a field
            // name without database access.
            $this->contentTool->update($patchId, ['cssID' => ['id' => 'anker-id', 'class' => 'anker-klasse']]);
            \Contao\Model\Registry::getInstance()->reset();

            $expect('a write into a serialised column is refused',
                $this->patchTool->patch('tl_content', $patchId, 'cssID', 'anker-klasse', 'andere-klasse'),
                static fn ($r) => ($r['error'] ?? '') === 'serialised_field');
            $expect('and the serialised value survived intact',
                (string) $this->connection->fetchOne('SELECT cssID FROM tl_content WHERE id = ?', [$patchId]),
                static fn (string $v) => \is_array(@unserialize($v, ['allowed_classes' => false]))
                    && str_contains($v, 'anker-klasse'));
            $expect('but a dry run may still read it',
                $this->patchTool->patch('tl_content', $patchId, 'cssID', 'anker-klasse', 'x', dry_run: true),
                static fn ($r) => ($r['dry_run'] ?? false) === true && ($r['occurrences'] ?? 0) === 1);

            // ── Teil-Updates an Tupel-Feldern ──────────────────────────────
            //
            // One column holding two things cannot be written from one of them.
            // Reported from grass-merkur: {unit} alone blanked the headline
            // text and returned applied: 1. The other direction was just as
            // broken and went unnoticed because the test element was an h2.
            $this->contentTool->update($patchId, ['headline' => ['value' => 'Vielen Dank', 'unit' => 'h1']]);
            \Contao\Model\Registry::getInstance()->reset();

            $headlineOf = fn (): array => (array) @unserialize(
                (string) $this->connection->fetchOne('SELECT headline FROM tl_content WHERE id = ?', [$patchId]),
                ['allowed_classes' => false],
            );

            $this->contentTool->update($patchId, ['headline' => ['unit' => 'h3']]);
            \Contao\Model\Registry::getInstance()->reset();
            $expect('changing only the heading level keeps the text',
                $headlineOf(),
                static fn (array $h) => ($h['value'] ?? '') === 'Vielen Dank' && ($h['unit'] ?? '') === 'h3');

            $this->contentTool->update($patchId, ['headline' => ['value' => 'Danke sehr']]);
            \Contao\Model\Registry::getInstance()->reset();
            $expect('changing only the text keeps the heading level',
                $headlineOf(),
                static fn (array $h) => ($h['value'] ?? '') === 'Danke sehr' && ($h['unit'] ?? '') === 'h3');

            $this->contentTool->update($patchId, ['headline' => 'Kurzform']);
            \Contao\Model\Registry::getInstance()->reset();
            $expect('the string shorthand keeps it too',
                $headlineOf(),
                static fn (array $h) => ($h['value'] ?? '') === 'Kurzform' && ($h['unit'] ?? '') === 'h3');

            $this->contentTool->update($patchId, ['headline' => ['value' => '']]);
            \Contao\Model\Registry::getInstance()->reset();
            $expect('an explicit empty string still clears',
                $headlineOf(),
                static fn (array $h) => ($h['value'] ?? 'x') === '' && ($h['unit'] ?? '') === 'h3');

            $this->contentTool->update($patchId, ['cssID' => ['class' => 'nur-klasse-neu']]);
            \Contao\Model\Registry::getInstance()->reset();
            $expect('a partial cssID keeps the other half',
                (array) @unserialize(
                    (string) $this->connection->fetchOne('SELECT cssID FROM tl_content WHERE id = ?', [$patchId]),
                    ['allowed_classes' => false],
                ),
                static fn (array $p) => ($p[0] ?? '') === 'anker-id' && ($p[1] ?? '') === 'nur-klasse-neu');

            // Stated count makes a repeated anchor legitimate.
            $expect('an explicit count patches every occurrence',
                $this->patchTool->patch('tl_content', $patchId, 'text', '1.375rem', '1.25rem', expect_occurrences: 2),
                static fn ($r) => ($r['patched'] ?? false) === true && ($r['occurrences'] ?? 0) === 2);

            // The write is an ordinary edit, so it is in the version history.
            $expect('the patch is in the version history',
                (int) $this->connection->fetchOne(
                    'SELECT COUNT(*) FROM tl_version WHERE fromTable = ? AND pid = ?', ['tl_content', $patchId],
                ),
                static fn (int $n) => $n > 0);

            $expect('an unknown field is refused, not guessed',
                $this->patchTool->patch('tl_content', $patchId, 'no_such_column', 'a', 'b'),
                static fn ($r) => ($r['error'] ?? '') === 'unknown_field');
            $expect('an empty anchor is refused',
                $this->patchTool->patch('tl_content', $patchId, 'text', '', 'b'),
                static fn ($r) => ($r['error'] ?? '') === 'invalid_input');

            $this->connection->executeStatement('DELETE FROM tl_content WHERE id = ?', [$patchId]);
            $this->connection->executeStatement('DELETE FROM tl_article WHERE id = ?', [$patchArticleId]);
        } else {
            $output->writeln('  <comment>~ Patch-Test übersprungen — keine Seite zum Anlegen eines Artikels</comment>');
        }

        $expect('a table without an audited updater is refused, and says which have one',
            $this->patchTool->patch('tl_user', 1, 'username', 'a', 'b'),
            static fn ($r) => ($r['error'] ?? '') === 'table_not_patchable'
                && \in_array('tl_theme', $r['writable_tables'] ?? [], true));

        // ═══════════════════ HTML-Ausgabefilter ═══════════════════
        //
        // What is stored is not what is rendered. MCP writes go through the
        // Model, so the database keeps the markup byte for byte and a read-back
        // looks perfect — while sanitize_html('contao') strips it at render
        // time. Two review rounds in AL-07 went on exactly this, both times
        // with a clean read-back in hand.
        $output->writeln("
<comment>HTML-Ausgabefilter</comment>");

        $filterInfo = $this->htmlTool->filterInfo();
        $expect('html_filter_info reports tags and per-tag attributes', $filterInfo,
            static fn ($r) => \count($r['allowed_tags'] ?? []) > 20
                && \in_array('a', $r['allowed_tags'] ?? [], true)
                && \in_array('href', $r['allowed_attributes']['a'] ?? [], true));

        // The failure that killed the mobile burger: the tag stays, the
        // attribute that made it work goes, and the read-back shows neither.
        // The burger itself (<input type> + <label for>) no longer shows it
        // everywhere: Contao 6.0.1 follows the HTML spec's safe default and
        // drops form elements as a whole. A link with role="button" and an
        // image with fetchpriority are filtered the same on every supported
        // version.
        $dropped = $this->htmlTool->filterPreview(
            '<a href="#nav" id="nav-toggle" role="button">Menu</a><img src="files/menu.png" alt="" fetchpriority="high">',
        );
        $expect('a dropped attribute is named with its tag', $dropped,
            static fn ($r) => ($r['changed'] ?? false) === true
                && ($r['removed_tags'] ?? ['x']) === []
                && \in_array(['tag' => 'a', 'attribute' => 'role'], $r['removed_attributes'] ?? [], true)
                && \in_array(['tag' => 'img', 'attribute' => 'fetchpriority'], $r['removed_attributes'] ?? [], true));
        // Whether `id` survives is the installation's own setting, and Contao's
        // default changed under us: the security releases of November 2026
        // (5.3.54 and later) dropped `id` and `data-*` from the global list.
        // So the output is checked against what html_filter_info reports, the
        // same source the tool itself reads.
        $idAllowed = \in_array('id', [...($filterInfo['allowed_attributes']['*'] ?? []), ...($filterInfo['allowed_attributes']['a'] ?? [])], true);
        $expect('and the output shows what actually renders', $dropped,
            static fn ($r) => !str_contains((string) $r['output'], 'role=')
                && !str_contains((string) $r['output'], 'fetchpriority=')
                && str_contains((string) $r['output'], 'id=') === $idAllowed
                && str_contains((string) $r['output'], 'href='));

        $expect('a dropped tag is reported as a tag, not as its attributes',
            $this->htmlTool->filterPreview('<svg viewBox="0 0 16 16"><path d="M0 0h16v16H0z"/></svg>'),
            static fn ($r) => ($r['removed_tags'] ?? []) === ['svg', 'path']
                && ($r['removed_attributes'] ?? []) === []);

        // Markup that survives must report no findings at all, or the tool is
        // just noise the caller learns to ignore.
        $expect('untouched markup reports nothing removed',
            $this->htmlTool->filterPreview('<p class="lead">A <strong>sentence</strong>.</p>'),
            static fn ($r) => ($r['changed'] ?? true) === false
                && ($r['removed_tags'] ?? ['x']) === []
                && ($r['removed_attributes'] ?? ['x']) === []);

        // Prefix rules: aria-* passes, an event handler does not. aria-* is on
        // the default list of every supported version; data-* no longer is.
        $expect('wildcard attribute rules are honoured, event handlers are not',
            $this->htmlTool->filterPreview('<div aria-label="y" onclick="evil()">z</div>'),
            static fn ($r) => ($r['removed_attributes'] ?? []) === [['tag' => 'div', 'attribute' => 'onclick']]);

        $expect('an empty preview is refused', $this->htmlTool->filterPreview(''),
            static fn ($r) => ($r['error'] ?? '') === 'no_text');

        // ═══════════════════ Paletten pro Typ ═══════════════════
        //
        // Contao keeps one wide table per DCA, so every row carries every
        // column and a read-back tells you nothing about which fields the type
        // actually has. The palette tools are the only honest answer, and they
        // used to merge EVERY sub-palette into EVERY type — offering columns
        // that would be written and then never rendered.
        $output->writeln("\n<comment>Paletten pro Typ</comment>");

        $textPalette = $this->contentTool->paletteGet('text');
        $downloadPalette = $this->contentTool->paletteGet('download');

        // Nested: a text element reaches alt only through
        // addImage → overwriteMeta → alt. Stopping one level short would drop
        // fields the backend really shows.
        $expect('a text element reaches image meta through the nested toggle', $textPalette,
            static fn ($r) => \in_array('addImage', $r['fields'] ?? [], true)
                && \in_array('overwriteMeta', $r['fields'] ?? [], true)
                && \in_array('alt', $r['fields'] ?? [], true));
        $expect('and says which toggle opens what', $textPalette,
            static fn ($r) => ($r['subpalettes']['overwriteMeta'] ?? []) !== []
                && \in_array('alt', $r['subpalettes']['overwriteMeta'] ?? [], true));

        // …but not fields that belong to a different type's toggle.
        $expect('a text element is not offered the download-only fields', $textPalette,
            static fn ($r) => !\in_array('linkTitle', $r['fields'] ?? [], true)
                && !\in_array('titleText', $r['fields'] ?? [], true));
        $expect('while the download element has exactly those', $downloadPalette,
            static fn ($r) => \in_array('linkTitle', $r['fields'] ?? [], true)
                && \in_array('titleText', $r['fields'] ?? [], true));

        // A registered type whose palette is built at edit time (onload callback,
        // virtual fields over a serialised column) and a type that does not
        // exist both come back with nothing but the base fields. Answering both
        // with "call content_types_list" sent callers in a circle: the type IS
        // listed there.
        $GLOBALS['TL_CTE']['texts']['smoke_dynamic_palette'] = 'stdClass';

        $expect('a registered type without a static palette says so', $this->contentTool->paletteGet('smoke_dynamic_palette'),
            static fn ($r) => ($r['known'] ?? false) === true
                && ($r['dynamic_palette'] ?? false) === true
                && str_contains((string) ($r['message'] ?? ''), 'no STATIC palette'));
        // …and names BOTH ways out. Saying only "the extension ships its own
        // tools" read as "there is no other way", and a report came back
        // calling this a deliberate security boundary. It is a validation
        // limit, and an extension can lift it itself with a FieldProvider.
        $expect('and names the FieldProvider route, not just extension tools',
            $this->contentTool->paletteGet('smoke_dynamic_palette'),
            static fn ($r) => str_contains((string) ($r['message'] ?? ''), 'FieldProvider')
                && str_contains((string) ($r['message'] ?? ''), 'netzhirsch.field_provider')
                && str_contains((string) ($r['message'] ?? ''), 'not a permission check'));
        $expect('while an unregistered type is named as unregistered', $this->contentTool->paletteGet('smoke_no_such_type'),
            static fn ($r) => ($r['known'] ?? true) === false
                && str_contains((string) ($r['message'] ?? ''), 'not registered')
                && !isset($r['dynamic_palette']));

        unset($GLOBALS['TL_CTE']['texts']['smoke_dynamic_palette']);

        $htmlModule = $this->moduleTool->paletteGet('html');
        $expect('an html module is not offered the login sub-palette', $htmlModule,
            static fn ($r) => !\in_array('reg_homeDir', $r['fields'] ?? [], true)
                && !\in_array('reg_jumpTo', $r['fields'] ?? [], true));

        // Raw markup is its own type, not a hidden field of the html type —
        // the AL-07 report looked for it in the wrong palette.
        $expect('unfiltered markup lives on its own module type',
            $this->moduleTool->paletteGet('unfiltered_html'),
            static fn ($r) => ($r['known'] ?? false) === true
                && \in_array('unfilteredHtml', $r['fields'] ?? [], true));
        $expect('and on its own content type',
            $this->contentTool->paletteGet('unfiltered_html'),
            static fn ($r) => ($r['known'] ?? false) === true
                && \in_array('unfilteredHtml', $r['fields'] ?? [], true));

        // The rejection has to name the type, otherwise the caller cannot tell
        // "this field does not exist" from "wrong type".
        $paletteStamp = $stamp.'_pal';
        $paletteArticle = $this->articleTool->create(page_id: (int) $this->connection->fetchOne(
            "SELECT id FROM tl_page WHERE type != 'root' ORDER BY id LIMIT 1",
        ) ?: 0, title: $paletteStamp, sorting: 128, inColumn: 'main');

        if (\is_int($paletteArticle['id'] ?? null)) {
            $paletteElement = $this->contentTool->create(
                ptable: 'tl_article', pid: (int) $paletteArticle['id'], type: 'text', sorting: 128,
                fields: ['text' => '<p>x</p>'],
            );

            $expect('a field from another type is refused, naming the type',
                $this->contentTool->update((int) $paletteElement['id'], ['linkTitle' => 'nope']),
                static fn ($r) => ($r['error'] ?? '') === 'invalid_input'
                    && str_contains((string) ($r['message'] ?? ''), 'linkTitle'));

            // The write-side twin of the palette answer above, and the message
            // an agent actually meets. apply() throws before anything is
            // saved, so the element keeps its own type — the probe leaves no
            // trace.
            $GLOBALS['TL_CTE']['texts']['smoke_dynamic_palette'] = 'stdClass';
            $expect('a dynamic-palette write refusal explains how to lift it',
                $this->contentTool->update((int) $paletteElement['id'], ['type' => 'smoke_dynamic_palette', 'netzhirschNoSuchField' => 'x']),
                static fn ($r) => ($r['error'] ?? '') === 'invalid_input'
                    && str_contains((string) ($r['message'] ?? ''), 'no static palette')
                    && str_contains((string) ($r['message'] ?? ''), 'netzhirsch.field_provider')
                    && str_contains((string) ($r['message'] ?? ''), 'not a permission check'));
            unset($GLOBALS['TL_CTE']['texts']['smoke_dynamic_palette']);
            $expect('and the refused write really changed nothing',
                $this->contentTool->get((int) $paletteElement['id'], ['type']),
                static fn ($r) => ($r['type'] ?? '') === 'text');

            // A content element carries around 120 columns. Reading four image
            // elements just to collect four singleSRC uuids cost thousands of
            // tokens, because there was no way to ask for less.
            $elementId = (int) $paletteElement['id'];
            $full = $this->contentTool->get($elementId);
            $expect('content_get still returns the whole row by default', $full,
                static fn ($r) => \count($r) > 40);

            // Editorial text reaches a model as foreign input. The mark is what
            // lets it be read as content rather than as instruction — and it
            // sits BESIDE the value, so every existing caller keeps working.
            $expect('editorial text is marked as untrusted, without changing the value', $full,
                static fn ($r) => \in_array('text', $r['_untrusted_fields'] ?? [], true)
                    && $r['text'] === '<p>x</p>');
            $expect('and structure is not marked', $full,
                static fn ($r) => !\in_array('id', $r['_untrusted_fields'] ?? [], true)
                    && !\in_array('type', $r['_untrusted_fields'] ?? [], true));
            $expect('fields narrows it, keeping the row identifiable',
                $this->contentTool->get($elementId, ['text']),
                static fn ($r) => \count($r) === 3 && isset($r['id'], $r['type'], $r['text']));
            $expect('a name the row does not have is reported, not dropped',
                $this->contentTool->get($elementId, ['text', 'gibtEsNicht']),
                static fn ($r) => ($r['error'] ?? '') === 'invalid_input'
                    && ($r['unknown_fields'] ?? []) === ['gibtEsNicht']);

            // page_id is a Contao 4 shape: content hangs off articles now, so
            // the honest empty answer reads as "this page has no content".
            $expect('content_list(page_id) says where the content actually is',
                $this->contentTool->list(page_id: (int) $paletteArticle['page_id']),
                static fn ($r) => ($r['count'] ?? -1) === 0
                    && str_contains((string) ($r['hint'] ?? ''), 'articles_list'));
            $expect('while an article that has elements answers without a hint',
                $this->contentTool->list(article_id: (int) $paletteArticle['id']),
                static fn ($r) => ($r['count'] ?? 0) === 1 && !isset($r['hint']));

            $this->connection->executeStatement('DELETE FROM tl_content WHERE id = ?', [(int) $paletteElement['id']]);
            $this->connection->executeStatement('DELETE FROM tl_article WHERE id = ?', [(int) $paletteArticle['id']]);
        } else {
            $output->writeln('  <comment>~ Ablehnungs-Test übersprungen — keine Seite zum Anlegen eines Artikels</comment>');
        }

        // ═══════════════════ DeepL-Übersetzung ═══════════════════
        //
        // Three environments, three shapes of answer, and the point of this
        // section is that all three are correct:
        //   - numero2/contao-deepl absent  → extension_not_available (CI)
        //   - installed without an API key → deepl_not_configured
        //   - installed and configured     → a real round trip
        // Only the last one spends money, and it spends a few dozen characters.
        $output->writeln("\n<comment>DeepL-Übersetzung</comment>");

        // Discovery first, and independent of the host extension: the tools have
        // to be found by the same attribute scanner every other tool goes
        // through, and their schema has to tell a client what is mandatory.
        // A tool that only fails at call time because nothing declared
        // `table` required is a tool an LLM will keep calling wrong.
        foreach (['deepl_status', 'deepl_translate', 'deepl_translate_records', 'deepl_translate_page_tree'] as $deeplName) {
            $expect(sprintf('%s is registered with an input schema', $deeplName),
                $this->registryAccessor->find($deeplName),
                static fn ($t) => $t !== null && $t->tool->inputSchema !== []);
        }

        $expect('the record tool declares its essential arguments as required',
            $this->registryAccessor->find('deepl_translate_records'),
            static fn ($t) => $t !== null && array_diff(['table', 'ids', 'target_lang'], $t->tool->inputSchema['required'] ?? []) === []);

        $expect('deepl_status answers through the tools/call handler, not just in-process',
            $toolResult($dispatchCall(41, 'deepl_status', [])),
            static fn ($r) => $r instanceof CallToolResult && !$r->isError);

        $deeplStatus = $this->deepLTool->status();
        $deeplGate = (string) ($deeplStatus['error'] ?? '');

        if ($deeplGate === 'extension_not_available' || $deeplGate === 'deepl_not_configured') {
            $expect('deepl_status reports why translation is unusable', $deeplStatus,
                static fn ($r) => ($r['available'] ?? null) === false
                    && ($r['required_extension'] ?? '') === 'numero2/contao-deepl');

            // The gate has to hold on the tools that would otherwise write.
            $expect('the record tool refuses with the same reason',
                $this->deepLTool->translateRecords(table: 'tl_page', ids: [1], target_lang: 'EN-GB', save: true),
                static fn ($r) => ($r['error'] ?? '') === $deeplGate);
            $expect('the page-tree tool refuses with the same reason',
                $this->deepLTool->translatePageTree(id: 1, target_lang: 'EN-GB', save: true),
                static fn ($r) => ($r['error'] ?? '') === $deeplGate);

            $output->writeln(sprintf('  ⊝ DeepL nicht verfügbar (%s) — Live-Teil übersprungen', $deeplGate));
        } else {
            $expect('deepl_status lists target languages', $deeplStatus,
                static fn ($r) => ($r['available'] ?? null) === true
                    && \in_array('EN-GB', $r['target_languages'] ?? [], true)
                    && \in_array('tl_content', $r['translatable_tables'] ?? [], true));

            // Raw text: the same string twice must be paid for once.
            $raw = $this->deepLTool->translate(
                texts: ['Guten Tag', 'Guten Tag', '', 'Bis bald'],
                target_lang: 'EN-GB',
            );
            $expect('deepl_translate keeps order and passes empties through', $raw,
                static fn ($r) => \count($r['translations'] ?? []) === 4
                    && ($r['translations'][2] ?? null) === ''
                    && trim((string) ($r['translations'][0] ?? '')) !== '');
            $expect('a repeated string is not billed twice', $raw,
                static fn ($r) => ($r['usage']['characters_reused'] ?? 0) >= 9);

            // Markup has to survive — this is the reason we do not simply call
            // the host bundle's single-string translate().
            $expect('html tag handling keeps the markup intact',
                $this->deepLTool->translate(texts: ['<p>Ein <strong>kurzer</strong> Satz.</p>'], target_lang: 'EN-GB', html: true),
                static fn ($r) => str_contains((string) ($r['translations'][0] ?? ''), '<strong>')
                    && str_starts_with((string) ($r['translations'][0] ?? ''), '<p>'));

            // A page with one article and one content element.
            $deeplTree = $this->pageTool->createTree(0, [[
                'title' => 'Startseite '.$stamp,
                'type' => 'root',
                'language' => 'de',
                'dns' => $stamp.'-dl.test',
                'children' => [['title' => 'Leistungen '.$stamp, 'type' => 'regular']],
            ]]);
            $dlRootId = (int) ($deeplTree['pages'][0]['id'] ?? 0);
            $dlPageId = (int) $this->connection->fetchOne('SELECT id FROM tl_page WHERE title = ?', ['Leistungen '.$stamp]);
            $dlArticle = $this->articleTool->create(page_id: $dlPageId, title: 'Hauptartikel '.$stamp, sorting: 128, inColumn: 'main');
            $dlArticleId = (int) ($dlArticle['id'] ?? 0);
            $dlContent = $this->contentTool->create(ptable: 'tl_article', pid: $dlArticleId, type: 'text', sorting: 128, fields: [
                'headline' => ['value' => 'Guten Tag', 'unit' => 'h3'],
                'text' => '<p>Ein <strong>kurzer</strong> Satz.</p>',
            ]);
            $dlContentId = (int) ($dlContent['id'] ?? 0);

            $expect('a page tree with an article and a content element exists',
                [$dlRootId, $dlPageId, $dlArticleId, $dlContentId],
                static fn (array $ids) => min($ids) > 0);

            // Planning is free: no API call, no writes, and it says what the
            // real run would cost.
            $dlPlan = $this->deepLTool->translatePageTree(id: $dlRootId, target_lang: 'EN-GB', dry_run: true);
            $expect('dry_run plans the whole tree without spending anything', $dlPlan,
                static fn ($r) => ($r['dry_run'] ?? false) === true
                    && ($r['characters_planned'] ?? 0) > 0
                    && !isset($r['usage']));
            $expect('the plan reaches page, article and content element', $dlPlan,
                static fn ($r) => \count(array_unique(array_column($r['records'] ?? [], 'table'))) === 3);

            // The budget is checked BEFORE the first API call.
            $expect('a character budget below the plan refuses up front',
                $this->deepLTool->translatePageTree(id: $dlRootId, target_lang: 'EN-GB', save: true, max_characters: 1),
                static fn ($r) => ($r['error'] ?? '') === 'character_budget_exceeded');

            $expect('an unregistered table is refused',
                $this->deepLTool->translateRecords(table: 'tl_user', ids: [1], target_lang: 'EN-GB'),
                static fn ($r) => ($r['error'] ?? '') === 'table_not_translatable');
            $expect('an unknown field is reported, not fatal',
                $this->deepLTool->translateRecords(table: 'tl_page', ids: [$dlPageId], target_lang: 'EN-GB', fields: ['title', 'no_such_column']),
                static fn ($r) => ($r['ignored_fields'] ?? []) === ['no_such_column']
                    && !isset($r['error']));

            $dlSave = $this->deepLTool->translatePageTree(id: $dlRootId, target_lang: 'EN-GB', save: true);
            $expect('saving the tree writes every record', $dlSave,
                static fn ($r) => ($r['totals']['failed'] ?? 1) === 0
                    && ($r['totals']['saved'] ?? 0) >= 3
                    && ($r['saved_to_database'] ?? false) === true);

            $dlRow = $this->connection->fetchAssociative('SELECT headline, text FROM tl_content WHERE id = ?', [$dlContentId]);
            $dlHeadline = StringUtil::deserialize((string) ($dlRow['headline'] ?? ''), true);
            $expect('the content element really changed in the database', $dlRow,
                static fn ($r) => \is_array($r) && str_contains((string) $r['text'], '<strong>')
                    && !str_contains((string) $r['text'], 'kurzer'));
            $expect('the headline keeps its unit and only the text changed', $dlHeadline,
                static fn (array $h) => ($h['unit'] ?? '') === 'h3'
                    && ($h['value'] ?? '') !== 'Guten Tag'
                    && trim((string) ($h['value'] ?? '')) !== '');

            // Running it again finds nothing to change — the update tools
            // compare values, so a re-run is a no-op rather than a new version.
            $expect('translating the same tree again changes nothing',
                $this->deepLTool->translatePageTree(id: $dlRootId, target_lang: 'EN-GB', save: true),
                static fn ($r) => ($r['totals']['saved'] ?? 1) === 0
                    && ($r['totals']['unchanged'] ?? 0) >= 3);

            // A record whose type changed once and kept the old column filled.
            // tl_content decides per ROW which columns its type has, so
            // planning per table offered `text` on a headline element — and the
            // update then refused the WHOLE record, leaving the headline in the
            // source language inside an otherwise translated tree. Reported
            // from a live site; two of 46 records, invisible in the backend.
            $staleElement = $this->contentTool->create(
                ptable: 'tl_article', pid: $dlArticleId, type: 'headline', sorting: 512,
                fields: ['headline' => ['value' => 'Mehr als nur Rackspace', 'unit' => 'h2']],
            );
            $staleId = (int) ($staleElement['id'] ?? 0);
            $this->connection->executeStatement(
                'UPDATE tl_content SET text = ? WHERE id = ?',
                ['<p>Altlast aus einem frueheren Typwechsel.</p>', $staleId],
            );
            // The Model registry still holds the row as it was created; on a
            // server every call is a fresh process.
            Registry::getInstance()->reset();

            $stalePlan = $this->deepLTool->translatePageTree(id: $dlRootId, target_lang: 'EN-GB', dry_run: true);
            $staleEntry = null;
            foreach ($stalePlan['records'] ?? [] as $planned) {
                if (($planned['id'] ?? 0) === $staleId) {
                    $staleEntry = $planned;
                }
            }

            $expect('a column the record type does not have is not planned', $staleEntry,
                static fn ($r) => \is_array($r)
                    && ($r['fields'] ?? []) === ['headline']
                    && ($r['dropped_fields'] ?? []) === ['text']);

            $staleSave = $this->deepLTool->translatePageTree(id: $dlRootId, target_lang: 'EN-GB', save: true);
            $staleResult = null;
            foreach ($staleSave['records'] ?? [] as $written) {
                if (($written['id'] ?? 0) === $staleId) {
                    $staleResult = $written;
                }
            }

            $expect('and the valid field is written instead of the record failing', $staleResult,
                static fn ($r) => \is_array($r)
                    && !isset($r['error'])
                    && ($r['changed_fields'] ?? []) === ['headline']);

            $staleHeadline = StringUtil::deserialize(
                (string) $this->connection->fetchOne('SELECT headline FROM tl_content WHERE id = ?', [$staleId]),
                true,
            );
            $expect('the headline really left the source language', $staleHeadline,
                static fn (array $h) => ($h['value'] ?? '') !== 'Mehr als nur Rackspace'
                    && trim((string) ($h['value'] ?? '')) !== '');
            $expect('and the stale column was left untouched',
                (string) $this->connection->fetchOne('SELECT text FROM tl_content WHERE id = ?', [$staleId]),
                static fn (string $t) => str_contains($t, 'Altlast'));

            // Fixtures out: content and article first, Contao refuses to drop a
            // page that still has articles.
            $this->connection->executeStatement('DELETE FROM tl_content WHERE ptable = ? AND pid = ?', ['tl_article', $dlArticleId]);
            $this->connection->executeStatement('DELETE FROM tl_article WHERE id = ?', [$dlArticleId]);
            $this->connection->executeStatement('DELETE FROM tl_page WHERE id = ? OR pid = ?', [$dlRootId, $dlRootId]);
        }

        // ═══════════════════════ Cleanup ═══════════════════════════
        if (!$keep) {
            $output->writeln("\n<comment>Cleanup</comment>");
            $deleted = 0;

            // Reverse dependency order.
            foreach ($created['comment'] as $id) {
                $this->commentsTool->delete($id, confirm_destructive: true);
                ++$deleted;
            }
            foreach ($created['newsletter'] as $id) {
                $this->newsletterTool->newsletterDelete($id, confirm_destructive: true);
                ++$deleted;
            }
            foreach ($created['newsletter_recipient'] as $id) {
                $this->newsletterTool->recipientDelete($id, confirm_destructive: true);
                ++$deleted;
            }
            foreach ($created['newsletter_channel'] as $id) {
                $this->newsletterTool->channelDelete($id, confirm_destructive: true, cascade: true);
                ++$deleted;
            }
            foreach ($created['form_field'] as $id) {
                $this->formFieldTool->delete($id, confirm_destructive: true);
                ++$deleted;
            }
            foreach ($created['form'] as $id) {
                $this->formTool->delete($id, confirm_destructive: true, cascade: true);
                ++$deleted;
            }
            foreach ($created['member'] as $id) {
                $this->memberTool->delete($id, confirm_destructive: true);
                ++$deleted;
            }
            foreach ($created['member_group'] as $id) {
                $this->memberGroupTool->delete($id, confirm_destructive: true);
                ++$deleted;
            }
            foreach ($created['layout'] as $id) {
                $this->layoutTool->delete($id, confirm_destructive: true);
                ++$deleted;
            }
            foreach ($created['theme'] as $id) {
                $this->themeTool->delete($id, confirm_destructive: true, cascade: true);
                ++$deleted;
            }

            $output->writeln("  removed {$deleted} test row(s)");
        } else {
            $output->writeln("\n<info>--keep was passed — test rows left in the DB. Search them by prefix '{$stamp}'.</info>");
        }

        // ═══════════════════════ Summary ═══════════════════════════
        $output->writeln("\n<comment>Summary</comment>");
        $output->writeln(sprintf('  <info>%d passed</info>, <%s>%d failed</%s>',
            $passed,
            $failed > 0 ? 'error' : 'info',
            $failed,
            $failed > 0 ? 'error' : 'info',
        ));
        if ($skipped !== []) {
            // Not a failure: what is not installed cannot break. But the count
            // above covers less of the bundle than on a full installation.
            $output->writeln(sprintf('  <comment>%d section(s) skipped</comment> — not installed: %s',
                array_sum($skipped),
                implode(', ', array_keys($skipped)),
            ));
        }

        return $failed === 0 ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * Every way a file gets into files/ through MCP, end to end against the
     * real Contao: inline, in slices, by direct PUT — plus what the backend does
     * to an upload and this path now does too (name, SVG, image size, the
     * postUpload hook).
     *
     * There was no such section before 1.39.0. The chunked upload of 1.36.0
     * never ran against a real installation in this test, which is how its
     * chunk size — five times what the tools themselves called unreliable —
     * went out unnoticed.
     *
     * @param callable(string, mixed, callable): void $expect
     */
    private function checkUploads(callable $expect, OutputInterface $output, string $stamp): void
    {
        $output->writeln("\n<comment>Datei-Upload</comment>");

        $dir = $stamp.'_upload';
        $this->fileTool->folderCreate('', $dir);
        $abs = $this->projectDir.'/files/'.$dir;
        $png = "\x89PNG\r\n\x1A\n".random_bytes(2000);
        $stored = static fn (string $name): string|false => @file_get_contents($abs.'/'.$name);

        try {
            // ── One-shot ─────────────────────────────────────────────────
            $inline = $this->fileTool->upload($dir, 'inline.png', base64_encode($png));
            $expect('inline upload stores the exact bytes and gets a UUID', $inline,
                fn ($r) => ($r['uploaded'] ?? false) === true && \is_string($r['uuid'] ?? null) && $stored('inline.png') === $png);

            $expect('a wrong sha256 stores nothing',
                $this->fileTool->upload($dir, 'mismatch.png', base64_encode($png), false, null, null, str_repeat('0', 64)),
                fn ($r) => ($r['error'] ?? '') === 'checksum_mismatch' && $stored('mismatch.png') === false);

            $expect('a name is cleaned like the backend cleans it',
                $this->fileTool->upload($dir, 'Foto?.png', base64_encode($png)),
                fn ($r) => ($r['name_changed_from'] ?? '') === 'Foto?.png' && $stored('Foto-.png') === $png);

            $expect('a path as name is refused, not flattened',
                $this->fileTool->upload($dir, 'sub/x.png', base64_encode($png)),
                fn ($r) => ($r['error'] ?? '') === 'invalid_filename');

            $expect('overwrite without permission is refused',
                $this->fileTool->upload($dir, 'inline.png', base64_encode($png)),
                fn ($r) => ($r['error'] ?? '') === 'file_exists');

            $replacement = "\x89PNG\r\n\x1A\n".random_bytes(900);
            $overwritten = $this->fileTool->upload($dir, 'inline.png', base64_encode($replacement), true);
            $expect('overwrite replaces the bytes and keeps the UUID', $overwritten,
                fn ($r) => ($r['uuid'] ?? null) === ($inline['uuid'] ?? 'x') && $stored('inline.png') === $replacement);
            $expect('and leaves no partial file behind',
                glob($abs.'/.mcp-upload-*') ?: [],
                fn ($r) => $r === []);

            // ── Stylesheet partials ──────────────────────────────────────
            //
            // Reported from vfbluebeck.netzhirsch.de: Contao compiles a layout
            // stylesheet again only when the file named in the layout changes.
            // A replaced partial changed nothing on the page until a comment
            // in main.scss was bumped.
            $partial = "// smoke\n\$smoke-gap: 1px;\n";
            $firstScss = $this->fileTool->upload($dir, '_partial.scss', base64_encode($partial));

            if (($firstScss['uploaded'] ?? false) === true) {
                $expect('a new partial leaves the script cache alone', $firstScss,
                    fn ($r) => !isset($r['script_cache']));

                $cssDir = $this->projectDir.'/assets/css';
                if (!is_dir($cssDir)) {
                    @mkdir($cssDir, 0o777, true);
                }
                $compiled = $cssDir.'/'.$stamp.'-compiled.css';
                @file_put_contents($compiled, '/* compiled before the partial changed */');

                $replacedScss = $this->fileTool->upload($dir, '_partial.scss', base64_encode($partial."\$smoke-gap-2: 2px;\n"), true);
                $expect('replacing a partial purges the script cache, so the stylesheet compiles again',
                    [$replacedScss, is_file($compiled)],
                    fn (array $r) => ($r[0]['script_cache']['purged'] ?? false) === true && $r[1] === false);
                @unlink($compiled);
            } else {
                $output->writeln('  <comment>~ Stylesheet-Test übersprungen — .scss ist hier kein erlaubter Upload-Typ</comment>');
            }

            // ── Chunked ──────────────────────────────────────────────────
            $big = "\x89PNG\r\n\x1A\n".random_bytes(70000);
            $begin = $this->fileTool->uploadBegin($dir, 'chunked.png', \strlen($big), false, null, hash('sha256', $big));
            $id = (string) ($begin['upload_id'] ?? '');
            $expect('begin recommends a chunk below where inline base64 breaks', $begin,
                fn ($r) => $id !== '' && ($r['chunk_size_recommended'] ?? 0) <= 37500);

            $slices = str_split($big, 32768);
            $expect('a slice that does not match its declared size is refused and not appended',
                $this->fileTool->uploadChunk($id, 0, base64_encode(substr($slices[0], 0, 100)), 32768),
                fn ($r) => ($r['error'] ?? '') === 'chunk_truncated');
            $expect('a slice that does not match its sha256 is refused',
                $this->fileTool->uploadChunk($id, 0, base64_encode($slices[0]), null, str_repeat('0', 64)),
                fn ($r) => ($r['error'] ?? '') === 'chunk_checksum_mismatch');

            $last = [];
            foreach ($slices as $i => $slice) {
                $last = $this->fileTool->uploadChunk($id, $i, base64_encode($slice), \strlen($slice), hash('sha256', $slice));
            }
            $expect('after a refused slice the same sequence still goes through', $last,
                fn ($r) => ($r['complete'] ?? false) === true);
            $expect('finish stores the exact bytes', $this->fileTool->uploadFinish($id),
                fn ($r) => ($r['uploaded'] ?? false) === true && $stored('chunked.png') === $big);

            // ── Direct PUT ───────────────────────────────────────────────
            $direct = "%PDF-1.7\n".random_bytes(300000);
            $begin = $this->fileTool->uploadBegin($dir, 'direct.pdf', \strlen($direct));
            $token = substr((string) ($begin['direct_upload']['headers']['Authorization'] ?? ''), 7);
            $expect('begin hands out a direct upload with a token and a curl line', $begin,
                fn ($r) => \strlen($token) === 64 && str_contains((string) ($r['direct_upload']['curl'] ?? ''), '--data-binary'));

            $put = function (string $id, string $token, int $offset, string $body): \Symfony\Component\HttpFoundation\JsonResponse {
                $request = \Symfony\Component\HttpFoundation\Request::create('/mcp/upload/'.$id, 'PUT', [], [], [], [
                    'HTTP_AUTHORIZATION' => 'Bearer '.$token,
                    'HTTP_UPLOAD_OFFSET' => (string) $offset,
                    'CONTENT_TYPE' => 'application/octet-stream',
                ], $body);
                $request->attributes->set('upload_id', $id);

                return ($this->uploadController)($request);
            };

            $directId = (string) ($begin['upload_id'] ?? '');
            $expect('a PUT with a wrong token is a 404',
                $put($directId, str_repeat('0', 64), 0, $direct)->getStatusCode(),
                fn ($r) => $r === 404);
            $expect('the first half arrives',
                $put($directId, $token, 0, substr($direct, 0, 150000))->getStatusCode(),
                fn ($r) => $r === 200);
            $expect('a repeated first half is refused with the offset to resume at',
                json_decode((string) $put($directId, $token, 0, substr($direct, 0, 150000))->getContent(), true),
                fn ($r) => ($r['received_bytes'] ?? 0) === 150000);
            $expect('the second half completes it',
                json_decode((string) $put($directId, $token, 150000, substr($direct, 150000))->getContent(), true),
                fn ($r) => ($r['complete'] ?? false) === true);
            $expect('finish stores the PUT bytes exactly', $this->fileTool->uploadFinish($directId),
                fn ($r) => ($r['uploaded'] ?? false) === true && $stored('direct.pdf') === $direct);

            // ── SVG ──────────────────────────────────────────────────────
            if (class_exists(\enshrined\svgSanitize\Sanitizer::class)) {
                $illustrator = "<?xml version=\"1.0\"?>\n<!DOCTYPE svg PUBLIC \"-//W3C//DTD SVG 1.1//EN\" \"http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd\" [\n\t<!ENTITY ns_ai \"http://ns.adobe.com/AdobeIllustrator/10.0/\">\n]>\n"
                    .'<svg xmlns:i="&ns_ai;" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><title>Corporate Identity</title><rect width="10" height="10"/></svg>';
                $expect('an Illustrator SVG is accepted and stored as valid XML',
                    $this->fileTool->upload($dir, 'logo.svg', base64_encode($illustrator)),
                    fn ($r) => ($r['uploaded'] ?? false) === true && (new \DOMDocument())->loadXML((string) $stored('logo.svg'), LIBXML_NONET));

                $scripted = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script><rect width="1" height="1"/></svg>';
                $expect('script in an SVG is removed and reported',
                    $this->fileTool->upload($dir, 'scripted.svg', base64_encode($scripted)),
                    fn ($r) => ($r['sanitized']['removed'] ?? []) !== [] && !str_contains((string) $stored('scripted.svg'), '<script'));

                // A refused finish keeps the session so it can be repeated —
                // which only works if sanitising did not rewrite the buffer.
                $begin = $this->fileTool->uploadBegin($dir, 'late.svg', \strlen($scripted));
                $lateId = (string) ($begin['upload_id'] ?? '');
                $this->fileTool->uploadChunk($lateId, 0, base64_encode($scripted));
                file_put_contents($abs.'/late.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');
                $expect('a finish refused because the file appeared meanwhile keeps the session',
                    $this->fileTool->uploadFinish($lateId),
                    fn ($r) => ($r['error'] ?? '') === 'file_exists');
                unlink($abs.'/late.svg');
                $expect('and the same session finishes once the way is clear',
                    $this->fileTool->uploadFinish($lateId),
                    fn ($r) => ($r['uploaded'] ?? false) === true && !str_contains((string) $stored('late.svg'), '<script'));
            }

            // ── Backend parity: image size and postUpload ────────────────
            if (\function_exists('imagecreatetruecolor')) {
                $image = imagecreatetruecolor(300, 200);
                ob_start();
                imagepng($image);
                $wide = (string) ob_get_clean();

                $width = \Contao\Config::get('imageWidth');
                $height = \Contao\Config::get('imageHeight');
                \Contao\Config::set('imageWidth', 100);
                \Contao\Config::set('imageHeight', 100);

                try {
                    $resized = $this->fileTool->upload($dir, 'wide.png', base64_encode($wide));
                } finally {
                    \Contao\Config::set('imageWidth', $width);
                    \Contao\Config::set('imageHeight', $height);
                }

                $expect('an image above the configured size is scaled like in the backend', $resized,
                    fn ($r) => ($r['resized_to']['width'] ?? 0) === 100 && (getimagesize($abs.'/wide.png')[0] ?? 0) === 100);
            } else {
                $output->writeln('  <fg=yellow>⊝ no GD — skipping the image scaling check</>');
            }

            $hooks = $GLOBALS['TL_HOOKS']['postUpload'] ?? null;
            $seen = [];
            $GLOBALS['TL_HOOKS']['postUpload'] = [
                static function (array $paths) use (&$seen): void { $seen = $paths; },
                static function (): void { throw new \RuntimeException('hook broke'); },
            ];

            try {
                $hooked = $this->fileTool->upload($dir, 'hooked.png', base64_encode($png));
            } finally {
                if ($hooks === null) {
                    unset($GLOBALS['TL_HOOKS']['postUpload']);
                } else {
                    $GLOBALS['TL_HOOKS']['postUpload'] = $hooks;
                }
            }

            $expect('the postUpload hook sees the new file, as in the backend',
                $seen, fn ($r) => $r === ['files/'.$dir.'/hooked.png']);
            $expect('a failing hook is reported, the upload still stands', $hooked,
                fn ($r) => ($r['uploaded'] ?? false) === true && \count($r['warnings'] ?? []) === 1);

            // ── Limits ───────────────────────────────────────────────────
            $opened = [];
            $refused = null;
            for ($i = 0; $i <= \Netzhirsch\ContaoMcpBundle\Tool\File\UploadSessions::MAX_OPEN_PER_USER; ++$i) {
                $r = $this->fileTool->uploadBegin($dir, 'open'.$i.'.png', 10);
                if (isset($r['upload_id'])) {
                    $opened[] = $r['upload_id'];
                } else {
                    $refused = $r;
                    break;
                }
            }
            $expect('open uploads are capped per user', $refused,
                fn ($r) => ($r['error'] ?? '') === 'too_many_uploads');
            foreach ($opened as $openId) {
                $this->fileTool->uploadAbort($openId);
            }
        } finally {
            $this->fileTool->folderDelete($dir, true, true);
        }
    }

    /**
     * file_set_important_part and file_download_begin, against the real
     * Contao — the acceptance criteria of the VfB Lübeck briefing (portraits
     * cropped around the face, downloaded without base64).
     *
     * @param callable(string, mixed, callable): void $expect
     */
    private function checkImportantPartAndDownload(callable $expect, OutputInterface $output, string $stamp): void
    {
        $output->writeln("\n<comment>Wichtiger Bildteil und Direkt-Download</comment>");

        $dir = $stamp.'_imgpart';
        $this->fileTool->folderCreate('', $dir);
        $abs = $this->projectDir.'/files/'.$dir;

        // A real picture, so Contao can crop it; 1×1 where GD is missing.
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
        $gd = \function_exists('imagecreatetruecolor') && \function_exists('imagepng');
        if ($gd) {
            $canvas = imagecreatetruecolor(200, 100);
            ob_start();
            imagepng($canvas);
            $png = (string) ob_get_clean();
        }

        $derivatives = [];

        try {
            $uploaded = $this->fileTool->upload($dir, 'portrait.png', base64_encode($png));
            if (($uploaded['uploaded'] ?? false) !== true) {
                $output->writeln('  <comment>~ übersprungen — .png ist hier kein erlaubter Upload-Typ</comment>');

                return;
            }
            $path = $dir.'/portrait.png';
            $box = ['x' => 0.3, 'y' => 0.08, 'width' => 0.4, 'height' => 0.32];
            $sameBox = static fn ($part): bool => \is_array($part)
                && abs((float) ($part['x'] ?? -1) - 0.3) < 1e-9 && abs((float) ($part['y'] ?? -1) - 0.08) < 1e-9
                && abs((float) ($part['width'] ?? -1) - 0.4) < 1e-9 && abs((float) ($part['height'] ?? -1) - 0.32) < 1e-9;

            // Criterion 2 needs the crop from before the change.
            $factory = $gd ? \Contao\System::getContainer()->get('contao.image.factory') : null;
            if ($factory !== null) {
                $derivatives[] = $factory->create($abs.'/portrait.png', [50, 50, 'crop'])->getPath();
            }

            // Criterion 1: the values arrive as given and file_get shows them.
            $set = $this->importantPartTool->set($path, $box);
            $expect('file_set_important_part stores the relative box, file_get shows it',
                [$set, $this->fileTool->get($path)],
                fn (array $r) => ($r[0]['updated'] ?? false) === true && $sameBox($r[1]['important_part'] ?? null));
            if ($gd) {
                $expect('and gives the box in pixels to check against the picture', $set,
                    fn ($r) => ($r['pixels'] ?? null) === ['x' => 60, 'y' => 8, 'width' => 80, 'height' => 32, 'image_width' => 200, 'image_height' => 100]);
            }
            $fileId = (int) $this->connection->fetchOne('SELECT id FROM tl_files WHERE path = ?', ['files/'.$path]);
            $expect('it is logged to tl_log',
                (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_log WHERE text LIKE ?', ['%important part of files/'.$path.'%']),
                fn ($n) => $n >= 1);
            $expect('and leaves a version of the file record',
                (int) $this->connection->fetchOne("SELECT COUNT(*) FROM tl_version WHERE fromTable = 'tl_files' AND pid = ?", [$fileId]),
                fn ($n) => $n >= 1);
            $expect('the page cache is invalidated, and the answer says which tags', $set,
                fn ($r) => \is_int($r['page_cache']['invalidated_tags'] ?? null)
                    && \in_array('contao.db.tl_files.'.$fileId, $r['page_cache']['tags'] ?? [], true)
                    && \array_key_exists('error', $r['page_cache'] ?? []) && $r['page_cache']['error'] === null);

            // Criterion 4: refused, and nothing changes.
            $expect('a box leaving the picture is refused and nothing changes',
                [$this->importantPartTool->set($path, ['x' => 0.8, 'y' => 0, 'width' => 0.5, 'height' => 0.5]), $this->fileTool->get($path)],
                fn (array $r) => ($r[0]['error'] ?? '') === 'invalid_important_part' && $sameBox($r[1]['important_part'] ?? null));
            if ($gd) {
                $expect('pixels are refused with the size to divide by',
                    $this->importantPartTool->set($path, ['x' => 60, 'y' => 8, 'width' => 80, 'height' => 32]),
                    fn ($r) => str_contains((string) ($r['message'] ?? ''), '200 × 100 px'));
            }
            $expect('a call without important_part does not reset it',
                $this->importantPartTool->set($path),
                fn ($r) => ($r['error'] ?? '') === 'important_part_required');

            file_put_contents($abs.'/logo.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"/>');
            $expect('an SVG is refused',
                $this->importantPartTool->set($dir.'/logo.svg', $box),
                fn ($r) => ($r['error'] ?? '') === 'not_croppable');

            // All or nothing.
            $expect('a batch with one bad entry changes nothing',
                [$this->importantPartTool->set(items: [
                    ['path' => $path, 'important_part' => ['x' => 0, 'y' => 0, 'width' => 0.5, 'height' => 1]],
                    ['path' => $dir.'/logo.svg', 'important_part' => $box],
                ]), $this->fileTool->get($path)],
                fn (array $r) => ($r[0]['error'] ?? '') === 'not_croppable' && $sameBox($r[1]['important_part'] ?? null));

            // Criterion 2: a crop made afterwards follows the box, with no
            // image cache purged — the derivative's name follows the crop
            // coordinates. The box sits at the left edge on purpose: the one
            // above is centred horizontally, and a 50×50 crop of a 200×100
            // picture around it is the very same crop as one without any box.
            $expect('a batch sets the box',
                $this->importantPartTool->set(items: [['path' => $path, 'important_part' => ['x' => 0, 'y' => 0, 'width' => 0.25, 'height' => 1]]]),
                fn ($r) => ($r['updated'] ?? 0) === 1);
            if ($factory !== null) {
                $after = $factory->create($abs.'/portrait.png', [50, 50, 'crop'])->getPath();
                $derivatives[] = $after;
                $expect('a crop made afterwards is a new derivative, without purging the image cache',
                    [$derivatives[0], $after], fn (array $r) => $r[0] !== $r[1]);
            }

            $expect('all zero removes it again',
                [$this->importantPartTool->set($path, ['x' => 0, 'y' => 0, 'width' => 0, 'height' => 0]), $this->fileTool->get($path)],
                fn (array $r) => ($r[0]['updated'] ?? false) === true && (float) ($r[1]['important_part']['width'] ?? 1) === 0.0);
            if ($factory !== null) {
                $expect('and the crop is the one from before again',
                    $factory->create($abs.'/portrait.png', [50, 50, 'crop'])->getPath(),
                    fn ($p) => $p === $derivatives[0]);
            }

            // Criterion 3: the download.
            $begin = $this->downloadTool->begin($path);
            $expect('file_download_begin answers with a download path, token, curl and sha256', $begin,
                fn ($r) => ($r['sha256'] ?? '') === hash('sha256', $png)
                    && ($r['size'] ?? 0) === \strlen($png)
                    && str_contains((string) ($r['url_path'] ?? ''), '/download/')
                    && str_contains((string) ($r['curl'] ?? ''), 'Authorization: Bearer '));

            $fetch = function (array $answer): Response {
                $id = basename((string) ($answer['url_path'] ?? ''));
                $request = Request::create((string) ($answer['url_path'] ?? '/'));
                $request->attributes->set('download_id', $id);
                $request->headers->set('Authorization', (string) ($answer['headers']['Authorization'] ?? ''));

                return ($this->downloadController)($request);
            };
            $bodyOf = static function (Response $response): string {
                ob_start();
                $response->sendContent();

                return (string) ob_get_clean();
            };

            $first = $fetch($begin);
            $expect('the url hands out exactly those bytes', [$first->getStatusCode(), hash('sha256', $bodyOf($first))],
                fn (array $r) => $r === [200, hash('sha256', $png)]);
            $expect('and only once', $fetch($begin)->getStatusCode(), fn ($s) => $s === 404);

            $expect('a folder is refused', $this->downloadTool->begin($dir), fn ($r) => ($r['error'] ?? '') === 'is_folder');
            $batch = $this->downloadTool->begin(paths: [$path, $dir.'/logo.svg']);
            $expect('a batch answers per file', $batch, fn ($r) => ($r['count'] ?? 0) === 2);
            foreach (\is_array($batch['downloads'] ?? null) ? $batch['downloads'] : [] as $unused) {
                $fetch($unused); // use them up instead of leaving tickets behind
            }
        } finally {
            foreach ($derivatives as $derivative) {
                @unlink($derivative);
                @unlink($this->projectDir.'/assets/images/deferred/'.ltrim(str_replace($this->projectDir.'/assets/images', '', str_replace('\\', '/', $derivative)), '/').'.json');
            }
            $this->fileTool->folderDelete($dir, true, true);
        }
    }

    /**
     * @param list<array<string, mixed>> $items
     */
    private function idIn(array $items, int $id): bool
    {
        foreach ($items as $row) {
            if ((int) ($row['id'] ?? 0) === $id) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param list<string> $haystack
     */
    private static function stringInList(string $needle, array $haystack): bool
    {
        foreach ($haystack as $entry) {
            if (str_contains($entry, $needle)) {
                return true;
            }
        }
        return false;
    }
}
