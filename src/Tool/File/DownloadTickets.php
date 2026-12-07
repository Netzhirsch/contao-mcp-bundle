<?php

declare(strict_types=1);

namespace Netzhirsch\ContaoMcpBundle\Tool\File;

/**
 * One-shot permissions to fetch a single file with a plain GET.
 *
 * `file_get` returns a file as base64 inside the tool result, so every byte
 * passes through the model's context — fine for a logo, not for forty
 * portraits. A client with a shell can fetch the file itself instead, the way
 * `file_upload_begin` lets it PUT one: `file_download_begin` checks the
 * caller's rights once, and the answer carries a URL and a token that are good
 * for exactly that file, once, for a few minutes.
 *
 * A ticket is a small JSON file in `var/mcp/downloads/` (0700/0600, outside
 * the web root). It holds the path relative to the project, size, mtime and
 * sha256 as they were when the ticket was issued, the id of the user it was
 * issued to, and only the HASH of the token — the file on disk is not a key.
 *
 * Claiming a ticket deletes it before a single byte is sent. `unlink()` is the
 * atomic step: of two requests racing for the same ticket only one gets
 * `true` back, so a token is never good for a second download.
 */
final class DownloadTickets
{
    /** A ticket id is used to build a path, so it may only ever be hex. */
    private const ID_PATTERN = '/^[0-9a-f]{32}$/';

    /**
     * How long a ticket stays valid. Long enough for a client to work through
     * a batch with one shell loop, short enough that a token copied from a
     * transcript later is worthless.
     */
    public const TTL_SECONDS = 300;

    /**
     * Open tickets one user may hold. A batch asks for up to 100 at once; the
     * cap only stops a loop from filling var/ with tickets nobody fetches.
     */
    public const MAX_OPEN_PER_USER = 200;

    public function __construct(private readonly string $projectDir)
    {
    }

    /**
     * @param string $projectPath path relative to the project dir, e.g. files/a/b.jpg
     *
     * @return array{id: string, token: string, expires_at: int}
     */
    public function issue(string $projectPath, int $size, int $mtime, string $sha256, ?int $userId): array
    {
        $root = $this->root();

        if (!is_dir($root) && !mkdir($root, 0o700, true) && !is_dir($root)) {
            throw new \RuntimeException(sprintf('Could not create download directory %s', $root));
        }

        @chmod($root, 0o700);

        $id = bin2hex(random_bytes(16));
        $token = bin2hex(random_bytes(32));
        $expiresAt = time() + self::TTL_SECONDS;

        $json = json_encode([
            'id' => $id,
            'path' => $projectPath,
            'size' => $size,
            'mtime' => $mtime,
            'sha256' => $sha256,
            'user_id' => $userId,
            'token_sha256' => hash('sha256', $token),
            'created_at' => time(),
            'expires_at' => $expiresAt,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        $file = $this->file($id);

        if (!\is_string($json) || false === @file_put_contents($file, $json)) {
            throw new \RuntimeException(sprintf('Could not write %s', $file));
        }

        @chmod($file, 0o600);

        return ['id' => $id, 'token' => $token, 'expires_at' => $expiresAt];
    }

    /**
     * Takes the ticket if the token fits and it has not expired, and removes
     * it in the same step. Null for an unknown, expired or already used
     * ticket and for a wrong token — the caller answers all of them alike.
     *
     * @return array{path: string, size: int, mtime: int, sha256: string}|null
     */
    public function claim(string $id, string $token): ?array
    {
        if (preg_match(self::ID_PATTERN, $id) !== 1 || $token === '') {
            return null;
        }

        $ticket = $this->read($id);

        if ($ticket === null) {
            return null;
        }

        $expected = $ticket['token_sha256'] ?? null;

        if (!\is_string($expected) || !hash_equals($expected, hash('sha256', $token))) {
            return null;
        }

        // Whoever deletes the file owns the download. A second request with
        // the same token finds nothing to delete and nothing to serve.
        if (!@unlink($this->file($id))) {
            return null;
        }

        if ((int) ($ticket['expires_at'] ?? 0) < time()) {
            return null;
        }

        return [
            'path' => (string) ($ticket['path'] ?? ''),
            'size' => (int) ($ticket['size'] ?? -1),
            'mtime' => (int) ($ticket['mtime'] ?? -1),
            'sha256' => (string) ($ticket['sha256'] ?? ''),
        ];
    }

    /**
     * Removes expired tickets. Called whenever new ones are issued, so there
     * is no cron to forget.
     *
     * @return int how many were removed
     */
    public function sweep(): int
    {
        $removed = 0;

        foreach ($this->ids() as $id) {
            $ticket = $this->read($id);

            if (($ticket === null || (int) ($ticket['expires_at'] ?? 0) < time()) && @unlink($this->file($id))) {
                ++$removed;
            }
        }

        return $removed;
    }

    /**
     * Live tickets issued to this user. Trusted mode (no user) counts the
     * tickets without one.
     */
    public function openFor(?int $userId): int
    {
        $open = 0;

        foreach ($this->ids() as $id) {
            $ticket = $this->read($id);

            if ($ticket === null || (int) ($ticket['expires_at'] ?? 0) < time()) {
                continue;
            }

            $owner = $ticket['user_id'] ?? null;

            if (($owner === null ? null : (int) $owner) === $userId) {
                ++$open;
            }
        }

        return $open;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function read(string $id): ?array
    {
        $raw = @file_get_contents($this->file($id));
        $ticket = \is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;

        return \is_array($ticket) ? $ticket : null;
    }

    /**
     * @return list<string>
     */
    private function ids(): array
    {
        $root = $this->root();

        if (!is_dir($root)) {
            return [];
        }

        $ids = [];

        foreach ((array) @scandir($root) as $entry) {
            if (\is_string($entry) && preg_match('/^([0-9a-f]{32})\.json$/', $entry, $m) === 1) {
                $ids[] = $m[1];
            }
        }

        return $ids;
    }

    private function root(): string
    {
        return $this->projectDir.\DIRECTORY_SEPARATOR.'var'.\DIRECTORY_SEPARATOR.'mcp'.\DIRECTORY_SEPARATOR.'downloads';
    }

    private function file(string $id): string
    {
        return $this->root().\DIRECTORY_SEPARATOR.$id.'.json';
    }
}
