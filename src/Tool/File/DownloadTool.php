<?php

declare(strict_types=1);

namespace Netzhirsch\ContaoMcpBundle\Tool\File;

use Contao\CoreBundle\Framework\ContaoFramework;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Netzhirsch\ContaoMcpBundle\Backend\McpServerConfigStorage;
use Netzhirsch\ContaoMcpBundle\Routing\EndpointPath;
use Netzhirsch\ContaoMcpBundle\Security\McpPermissionGuard;
use Netzhirsch\ContaoMcpBundle\Service\McpCallContext;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * `file_download_begin` — the counterpart of `file_upload_begin`.
 *
 * `file_get(include_content)` puts the file into the tool result as base64,
 * so the model carries every byte: workable for an icon, not for a batch of
 * photos (VfB Lübeck: 41 portraits of 0.6–0.9 MB each, to run face detection
 * on locally). This tool checks the rights once and answers with a URL, a
 * token and a ready curl line per file; the client fetches the bytes itself,
 * {@see \Netzhirsch\ContaoMcpBundle\Controller\McpDownloadController} serves
 * them, and nothing passes through the model but the answer.
 *
 * Rights are those of `file_get`: the permission guard checks every named path
 * against the user's file mounts before the call gets here, and this tool
 * checks again per file, because a file has to lie INSIDE a mount — leading
 * to one is enough for a folder listing, not for its bytes. Protected folders
 * are no different from the backend: a user who may open the file there may
 * download it here.
 */
final class DownloadTool
{
    /** Files per call — a batch is one ticket each. */
    private const MAX_PATHS = 100;

    public function __construct(
        private readonly ContaoFramework $framework,
        private readonly PathResolver $paths,
        private readonly McpCallContext $callContext,
        private readonly McpPermissionGuard $permissionGuard,
        private readonly RequestStack $requestStack,
        private readonly McpServerConfigStorage $configStorage,
        private readonly string $projectDir,
    ) {
    }

    /**
     * @param list<string>|null $paths
     *
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'file_download_begin',
        description: <<<'DESC'
            Lets a client with a shell download files WITHOUT the bytes passing through the
            model. For each file the answer has a GET url, an Authorization header, a ready
            curl line, size and sha256. Run the curl line; the file lands on disk as-is.

            Pass `path` for one file or `paths` for up to 100 (relative to the upload folder,
            like file_get). Each url is valid for ONE download within 5 minutes; call again if
            it ran out. Rights are those of file_get: your file mounts, protected folders
            included where the backend would let you open them. Folders are refused.

            Without a shell use file_get(include_content=true), which returns small files as
            base64. In Windows PowerShell call curl.exe, not curl.
        DESC,
    )]
    public function begin(
        ?string $path = null,
        #[Schema(type: 'array', items: ['type' => 'string'], maxItems: self::MAX_PATHS, description: 'Several files at once, instead of `path`.')] ?array $paths = null,
    ): array {
        $requested = $this->requestedPaths($path, $paths);

        if (isset($requested['error'])) {
            return $requested;
        }

        $this->framework->initialize();

        $scope = $this->permissionGuard->fileScope();
        $files = [];

        // Every file is checked before the first ticket is issued, so a batch
        // with one bad path hands out nothing.
        foreach ($requested as $relative) {
            try {
                $absolute = $this->paths->resolveAbsolute($relative);
            } catch (\InvalidArgumentException $e) {
                return ['error' => 'invalid_path', 'message' => $e->getMessage(), 'path' => $relative];
            }

            if (is_dir($absolute)) {
                return ['error' => 'is_folder', 'message' => sprintf('%s is a folder. Name the files in it — files_list shows them.', $relative), 'path' => $relative];
            }

            if (!is_file($absolute)) {
                return ['error' => 'not_found', 'message' => "File not found: {$relative}", 'path' => $relative];
            }

            $dbafsPath = $this->paths->toDbafsPath($relative);

            if ($scope !== null && !$scope->allows($dbafsPath)) {
                return ['error' => 'permission_denied', 'message' => sprintf('"%s" is outside your file mounts.', $dbafsPath), 'path' => $relative];
            }

            $files[] = ['relative' => $this->paths->fromDbafsPath($dbafsPath), 'dbafs' => $dbafsPath, 'absolute' => $absolute];
        }

        $tickets = new DownloadTickets($this->projectDir);
        $tickets->sweep();

        $userId = $this->callContext->getUserId();
        $open = $tickets->openFor($userId);

        if ($open + \count($files) > DownloadTickets::MAX_OPEN_PER_USER) {
            return [
                'error' => 'too_many_open_downloads',
                'message' => sprintf('You hold %d unused download URLs; at most %d may be open at once. Fetch those first, or wait %d minutes until they run out.', $open, DownloadTickets::MAX_OPEN_PER_USER, (int) ceil(DownloadTickets::TTL_SECONDS / 60)),
            ];
        }

        $downloads = [];

        foreach ($files as $file) {
            clearstatcache(true, $file['absolute']);
            $size = (int) filesize($file['absolute']);
            $mtime = (int) filemtime($file['absolute']);
            $sha256 = (string) hash_file('sha256', $file['absolute']);
            $ticket = $tickets->issue($file['dbafs'], $size, $mtime, $sha256, $userId);

            $downloads[] = [
                'path' => $file['relative'],
                'size' => $size,
                'sha256' => $sha256,
            ] + $this->transfer($ticket['id'], $ticket['token'], basename($file['absolute'])) + [
                'expires_at' => date(\DATE_ATOM, $ticket['expires_at']),
            ];
        }

        $note = 'Each url works for ONE GET within 5 minutes. Check the sha256 after the download. If the file changed in between, the url answers 409 — call file_download_begin again.';

        return $path !== null
            ? $downloads[0] + ['note' => $note]
            : ['downloads' => $downloads, 'count' => \count($downloads), 'note' => $note.' Files with the same name from different folders overwrite each other with -o <name>; pick your own target names then.'];
    }

    /**
     * @param list<string>|null $paths
     *
     * @return list<string>|array{error: string, message: string}
     */
    private function requestedPaths(?string $path, ?array $paths): array
    {
        if (($path === null) === ($paths === null)) {
            return ['error' => 'invalid_input', 'message' => 'Pass either `path` (one file) or `paths` (several), not both and not neither.'];
        }

        if ($path !== null) {
            return [$path];
        }

        if ($paths === [] || \count($paths) > self::MAX_PATHS) {
            return ['error' => 'invalid_input', 'message' => sprintf('`paths` takes 1 to %d entries.', self::MAX_PATHS)];
        }

        $list = [];

        foreach ($paths as $entry) {
            if (!\is_string($entry) || trim($entry) === '') {
                return ['error' => 'invalid_input', 'message' => 'Every entry of `paths` must be a non-empty path string.'];
            }

            $list[] = $entry;
        }

        return array_values(array_unique($list));
    }

    /**
     * Where and how to GET the file. The URL needs the host the request came
     * in on; without a request (CLI, smoke test) only the path is known.
     *
     * @return array<string, mixed>
     */
    private function transfer(string $id, string $token, string $name): array
    {
        $endpoint = EndpointPath::normalise((string) ($this->configStorage->load()['path'] ?? ''));
        $path = '/'.($endpoint !== '' ? $endpoint : EndpointPath::DEFAULT).'/download/'.$id;
        $request = $this->requestStack->getMainRequest();
        $url = $request !== null ? $request->getSchemeAndHttpHost().$request->getBasePath().$path : null;

        return [
            'url' => $url,
            'url_path' => $path,
            'method' => 'GET',
            'headers' => ['Authorization' => 'Bearer '.$token],
            // Double quotes read the same in bash, zsh, PowerShell and cmd;
            // the three characters a shell would still act on inside them do
            // not survive Contao's file-name rules anyway.
            'curl' => sprintf(
                'curl -fsS -H "Authorization: Bearer %s" -o "%s" %s',
                $token,
                str_replace(['"', '$', '`'], '_', $name),
                $url ?? '<SITE>'.$path,
            ),
        ];
    }
}
