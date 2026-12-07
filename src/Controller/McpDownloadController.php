<?php

declare(strict_types=1);

namespace Netzhirsch\ContaoMcpBundle\Controller;

use Netzhirsch\ContaoMcpBundle\Tool\File\DownloadTickets;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * Hands out one file for a ticket opened with `file_download_begin` — the
 * counterpart of {@see McpUploadController}, so a client with a shell can
 * fetch a file without it passing through the model as base64.
 *
 * Every rights decision was taken when the ticket was issued, through the
 * normal MCP authentication and permission gate (file mounts, protected
 * folders included as far as the user may open them in the backend). This
 * endpoint only needs proof that the caller holds that ticket:
 *
 *   - `Authorization: Bearer <token>` — 256 random bits handed out once, in
 *     the answer to `file_download_begin`. A wrong token, an unknown, expired
 *     or already used ticket all get the same 404.
 *   - A ticket is good for ONE download: it is deleted before the first byte
 *     goes out.
 *   - The file must still be the one the ticket was issued for: same place
 *     inside the upload directory, same size, same mtime. Otherwise 409 — the
 *     sha256 in the tool's answer would not match what arrives.
 *
 * The body is always `application/octet-stream` with `attachment`, whatever
 * the file is: an SVG or HTML file served inline from the site's own origin
 * would run its scripts there.
 *
 * Route: GET /<path>/download/<id> (/mcp/download/<id> by default), matched by
 * {@see \Netzhirsch\ContaoMcpBundle\EventListener\McpEndpointRouteListener}.
 * Sites behind HTTP basic auth already exempt the endpoint path for the MCP
 * client, and that exemption covers this route too.
 */
final class McpDownloadController
{
    public function __construct(
        private readonly string $projectDir,
        private readonly string $uploadPath,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $id = (string) $request->attributes->get('download_id', '');
        $ticket = (new DownloadTickets($this->projectDir))->claim($id, self::bearerToken($request));

        if ($ticket === null) {
            return self::json([
                'error' => 'download_not_found',
                'message' => 'No download with that id and token. It was never issued, already used, expired, or the token is wrong. Call file_download_begin again.',
            ], 404);
        }

        $absolute = $this->locate($ticket['path']);

        if ($absolute === null) {
            return self::json([
                'error' => 'file_gone',
                'message' => sprintf('%s is no longer there.', $ticket['path']),
            ], 404);
        }

        clearstatcache(true, $absolute);

        if ((int) @filesize($absolute) !== $ticket['size'] || (int) @filemtime($absolute) !== $ticket['mtime']) {
            return self::json([
                'error' => 'file_changed',
                'message' => sprintf('%s changed after file_download_begin, so the sha256 from that answer would not match. Call file_download_begin again.', $ticket['path']),
            ], 409);
        }

        try {
            $response = new BinaryFileResponse($absolute, 200, [], false, null, false, false);
        } catch (\Throwable $e) {
            $this->logger->error('MCP direct download failed.', ['path' => $ticket['path'], 'exception' => $e]);

            return self::json(['error' => 'download_failed', 'message' => 'The file could not be read.'], 500);
        }

        $response->headers->set('Content-Type', 'application/octet-stream');
        $response->setContentDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            basename($absolute),
            self::asciiFallback(basename($absolute)),
        );
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        if ($ticket['sha256'] !== '' && preg_match('/^[0-9a-f]{64}$/', $ticket['sha256']) === 1) {
            // RFC 9530: lets a client check the body without trusting the
            // tool answer it came with.
            $response->headers->set('Repr-Digest', 'sha-256=:'.base64_encode((string) hex2bin($ticket['sha256'])).':');
        }

        return $response;
    }

    /**
     * The file's absolute path, or null when it is gone or — after a symlink
     * was swapped in since the ticket was issued — no longer inside the upload
     * directory.
     */
    private function locate(string $projectPath): ?string
    {
        $base = realpath($this->projectDir.\DIRECTORY_SEPARATOR.$this->uploadPath);
        $real = realpath($this->projectDir.\DIRECTORY_SEPARATOR.str_replace('/', \DIRECTORY_SEPARATOR, $projectPath));

        if ($base === false || $real === false || !is_file($real)) {
            return null;
        }

        $base = rtrim($base, \DIRECTORY_SEPARATOR).\DIRECTORY_SEPARATOR;
        $inside = \PHP_OS_FAMILY === 'Windows'
            ? str_starts_with(strtolower($real), strtolower($base))
            : str_starts_with($real, $base);

        return $inside ? $real : null;
    }

    /**
     * Content-Disposition needs an ASCII fallback; umlauts and the like go to
     * `_`, the real name travels in `filename*`.
     */
    private static function asciiFallback(string $name): string
    {
        $fallback = (string) preg_replace('/[^\x20-\x7e]|[%\/\\\\"]/', '_', $name);

        return $fallback !== '' ? $fallback : 'download';
    }

    private static function bearerToken(Request $request): string
    {
        $header = (string) $request->headers->get('Authorization', '');

        return preg_match('/^Bearer\s+([0-9a-f]{64})$/i', trim($header), $m) === 1 ? strtolower($m[1]) : '';
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function json(array $body, int $status): JsonResponse
    {
        return new JsonResponse($body, $status, [
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
