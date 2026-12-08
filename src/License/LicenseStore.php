<?php

declare(strict_types=1);

namespace Netzhirsch\ContaoMcpBundle\License;

use Netzhirsch\ContaoMcpBundle\Service\AtomicFile;

/**
 * Persists the license token + runtime bookkeeping in `var/mcp/license.json`
 * (separate from the operator-editable config.json — this file rotates and is
 * managed by the activate/trial/renew commands, not hand-edited).
 *
 *   token           string  the current signed license token ('' = none)
 *   instance_secret string  proves to the server that THIS install owns the
 *                           license (issued once, on the claim that binds it)
 *   hwm             int     forward-only "highest time ever seen" (clock-rollback guard)
 *   last_renew_at   int     unix ts of the last successful renewal (renew throttle)
 *
 * Plus the release announcement from the last successful call — informational
 * only, never consulted by the license gate:
 *
 *   latest_version    string  announced release ('' = nothing announced)
 *   release_notes_url string  https URL for that release ('' = no link)
 *   security_release  bool    whether that release closes a security issue
 */
final class LicenseStore
{
    /** Minimum high-water-mark advance before it is written back (seconds). */
    private const HWM_WRITE_GRANULARITY = 3600;

    public function __construct(
        private readonly string $projectDir,
    ) {
    }

    public function getToken(): string
    {
        return (string) ($this->load()['token'] ?? '');
    }

    public function setToken(string $token): bool
    {
        $data = $this->load();
        $data['token'] = trim($token);

        return $this->write($data);
    }

    /**
     * Secret that proves this installation owns the license. Issued by the
     * server on the claim that binds the license; sent with every later
     * trial/renew call. Empty until the first successful claim.
     */
    public function getInstanceSecret(): string
    {
        return (string) ($this->load()['instance_secret'] ?? '');
    }

    public function setInstanceSecret(string $secret): bool
    {
        $secret = trim($secret);
        if ($secret === '') {
            return false;
        }

        $data = $this->load();
        $data['instance_secret'] = $secret;

        return $this->write($data);
    }

    /**
     * Billing plan reported by the server on the last successful call
     * ('monthly' | 'annual' | 'internal' | 'staging' | '' when unknown).
     * Purely informational — the gate decides on the signed token alone.
     */
    public function getPlan(): string
    {
        return (string) ($this->load()['plan'] ?? '');
    }

    public function setPlan(string $plan): bool
    {
        $data = $this->load();
        $data['plan'] = trim($plan);

        return $this->write($data);
    }

    /**
     * The release the server announced on the last successful call, '' when
     * nothing is announced. Purely informational — {@see UpdateNotice} decides
     * whether it is worth showing, and nothing here touches the license gate.
     */
    public function getLatestVersion(): string
    {
        return (string) ($this->load()['latest_version'] ?? '');
    }

    public function getReleaseNotesUrl(): string
    {
        return (string) ($this->load()['release_notes_url'] ?? '');
    }

    public function isSecurityRelease(): bool
    {
        return (bool) ($this->load()['security_release'] ?? false);
    }

    /**
     * Stores the announcement from the last successful server call.
     *
     * All three values are written together, empty ones included: an
     * announcement can be WITHDRAWN at the server, and the withdrawal arrives
     * as `null`. Writing only non-empty values would leave the retracted
     * version standing in the backend forever.
     *
     * Skips the write when nothing changed. The cron renews every few hours and
     * the normal case is "nothing announced" — no reason to rewrite
     * license.json each time, and every read-modify-write is a window in which
     * a concurrently renewed token could be clobbered.
     */
    public function setUpdateNotice(string $latestVersion, string $releaseNotesUrl, bool $securityRelease): bool
    {
        $data = $this->load();

        $unchanged = $latestVersion === (string) ($data['latest_version'] ?? '')
            && $releaseNotesUrl === (string) ($data['release_notes_url'] ?? '')
            && $securityRelease === (bool) ($data['security_release'] ?? false);

        if ($unchanged) {
            return true;
        }

        $data['latest_version'] = $latestVersion;
        $data['release_notes_url'] = $releaseNotesUrl;
        $data['security_release'] = $securityRelease;

        return $this->write($data);
    }

    public function getHwm(): int
    {
        return (int) ($this->load()['hwm'] ?? 0);
    }

    /**
     * Advance the high-water mark. Only ever moves forward, so rewinding the
     * system clock cannot un-expire a token. Best-effort: the file is local
     * and therefore deletable — this raises the bar, it is not a hard guard.
     */
    public function bumpHwm(int $ts): void
    {
        $data = $this->load();
        $current = (int) ($data['hwm'] ?? 0);
        // Only persist a MEANINGFUL jump. The gate calls this on every tool
        // call, so writing on each passing second would rewrite license.json
        // constantly — pointless I/O, and every read-modify-write is a window
        // in which a concurrently renewed token could be clobbered. An hour of
        // granularity is ample for a clock-rollback guard.
        if ($ts > $current + self::HWM_WRITE_GRANULARITY) {
            $data['hwm'] = $ts;
            $this->write($data);
        }
    }

    public function getLastRenewAt(): int
    {
        return (int) ($this->load()['last_renew_at'] ?? 0);
    }

    public function setLastRenewAt(int $ts): void
    {
        $data = $this->load();
        $data['last_renew_at'] = $ts;
        $this->write($data);
    }

    /**
     * What the license server answered the last time it refused a renewal —
     * the error code (`subscription_inactive`, `unknown_license`, …) and, for
     * an inactive subscription, its status (`canceled`, `past_due`,
     * `trial_over`). Both '' after a successful renewal.
     *
     * The token alone cannot tell the status page WHY there is no licence: a
     * token for another domain looks the same whether the subscription merely
     * waits to be moved or ran out a week ago (sonoxo.com). Display only —
     * nothing here decides whether the tools are unlocked.
     *
     * @return array{error: string, status: string}
     */
    public function getLastRenewRefusal(): array
    {
        $data = $this->load();

        return [
            'error' => \is_string($data['last_renew_error'] ?? null) ? $data['last_renew_error'] : '',
            'status' => \is_string($data['last_renew_status'] ?? null) ? $data['last_renew_status'] : '',
        ];
    }

    public function setLastRenewRefusal(string $error, string $status = ''): void
    {
        $data = $this->load();

        // Codes only — they come from a response body and end up in a page.
        $data['last_renew_error'] = preg_match('/^[a-z_]{1,40}$/', $error) === 1 ? $error : '';
        $data['last_renew_status'] = preg_match('/^[a-z_]{1,40}$/', $status) === 1 ? $status : '';
        $this->write($data);
    }

    /**
     * @return array<string, mixed>
     */
    public function load(): array
    {
        $path = $this->filePath();
        if (!is_file($path)) {
            return [];
        }
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return [];
        }
        $decoded = json_decode($raw, true);

        return \is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function write(array $data): bool
    {
        $dir = \dirname($this->filePath());
        if (!is_dir($dir) && !mkdir($dir, 0o700, true) && !is_dir($dir)) {
            return false;
        }

        // 0600: this file holds `instance_secret`, the proof that THIS
        // installation owns the licence. The OAuth keys next to it are written
        // 0600 already; leaving the licence at the umask default meant every
        // other account on a shared host could read the one value that lets
        // them pull this customer's token.
        return AtomicFile::write(
            $this->filePath(),
            json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}',
            0o600,
        );
    }

    private function filePath(): string
    {
        return $this->projectDir.\DIRECTORY_SEPARATOR.'var'.\DIRECTORY_SEPARATOR.'mcp'.\DIRECTORY_SEPARATOR.'license.json';
    }
}
