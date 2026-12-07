<?php

declare(strict_types=1);

namespace Netzhirsch\ContaoMcpBundle\Tests\Unit\Tool\File;

use Netzhirsch\ContaoMcpBundle\Controller\McpDownloadController;
use Netzhirsch\ContaoMcpBundle\Tool\File\DownloadTickets;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * The ticket behind a direct download, and the endpoint that honours it.
 *
 * The properties that matter: a token is good for one file, once; a wrong
 * token looks exactly like no ticket at all; and what arrives is the file the
 * sha256 in the tool answer describes — or nothing.
 */
#[CoversClass(DownloadTickets::class)]
#[CoversClass(McpDownloadController::class)]
final class DownloadTicketsTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir().\DIRECTORY_SEPARATOR.'mcp-download-test-'.bin2hex(random_bytes(6));
        mkdir($this->projectDir.'/files/team', 0o700, true);
        file_put_contents($this->projectDir.'/files/team/13-marvin-thiel.jpg', 'JPEGBYTES');
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->projectDir);
    }

    public function testATicketIsGoodForExactlyOneDownload(): void
    {
        [$id, $token] = $this->issue();

        $first = $this->get($id, $token);
        self::assertInstanceOf(BinaryFileResponse::class, $first);
        self::assertSame(200, $first->getStatusCode());
        self::assertSame('JPEGBYTES', $this->body($first));
        self::assertSame('application/octet-stream', $first->headers->get('Content-Type'));
        self::assertStringStartsWith('attachment', (string) $first->headers->get('Content-Disposition'));
        self::assertSame('sha-256=:'.base64_encode(hash('sha256', 'JPEGBYTES', true)).':', $first->headers->get('Repr-Digest'));

        self::assertSame(404, $this->get($id, $token)->getStatusCode(), 'the second GET finds nothing');
    }

    public function testAWrongTokenLooksLikeNoTicketAndDoesNotUseItUp(): void
    {
        [$id, $token] = $this->issue();

        self::assertSame(404, $this->get($id, str_repeat('ab', 32))->getStatusCode());
        self::assertSame(404, $this->get($id, '')->getStatusCode());
        self::assertSame(200, $this->get($id, $token)->getStatusCode(), 'the owner can still fetch it');
    }

    public function testAChangedFileIsNotServed(): void
    {
        [$id, $token] = $this->issue();
        file_put_contents($this->projectDir.'/files/team/13-marvin-thiel.jpg', 'OTHER BYTES, LONGER');

        self::assertSame(409, $this->get($id, $token)->getStatusCode());
    }

    public function testAFileOutsideTheUploadDirectoryIsNeverServed(): void
    {
        file_put_contents($this->projectDir.'/.env.local', 'APP_SECRET=x');
        $path = $this->projectDir.'/.env.local';
        $ticket = (new DownloadTickets($this->projectDir))->issue('.env.local', (int) filesize($path), (int) filemtime($path), hash_file('sha256', $path), null);

        self::assertSame(404, $this->get($ticket['id'], $ticket['token'])->getStatusCode());
    }

    public function testAnExpiredTicketIsGoneAndSweptAway(): void
    {
        [$id, $token] = $this->issue();
        $file = $this->projectDir.'/var/mcp/downloads/'.$id.'.json';
        $ticket = json_decode((string) file_get_contents($file), true);
        $ticket['expires_at'] = time() - 1;
        file_put_contents($file, json_encode($ticket));

        self::assertSame(1, (new DownloadTickets($this->projectDir))->sweep());
        self::assertSame(404, $this->get($id, $token)->getStatusCode());
    }

    public function testOnlyTheHashOfTheTokenIsStored(): void
    {
        [$id, $token] = $this->issue();
        $stored = (string) file_get_contents($this->projectDir.'/var/mcp/downloads/'.$id.'.json');

        self::assertStringNotContainsString($token, $stored);
        self::assertStringContainsString(hash('sha256', $token), $stored);
    }

    public function testOpenTicketsAreCountedPerUser(): void
    {
        $tickets = new DownloadTickets($this->projectDir);
        $tickets->issue('files/team/13-marvin-thiel.jpg', 9, 1, '', 7);
        $tickets->issue('files/team/13-marvin-thiel.jpg', 9, 1, '', 7);
        $tickets->issue('files/team/13-marvin-thiel.jpg', 9, 1, '', 8);

        self::assertSame(2, $tickets->openFor(7));
        self::assertSame(1, $tickets->openFor(8));
        self::assertSame(0, $tickets->openFor(null));
    }

    public function testAnIdThatIsNotHexIsNeverAPath(): void
    {
        self::assertNull((new DownloadTickets($this->projectDir))->claim('../../files/team/13-marvin-thiel', str_repeat('ab', 32)));
    }

    /**
     * @return array{string, string}
     */
    private function issue(): array
    {
        $path = $this->projectDir.'/files/team/13-marvin-thiel.jpg';
        clearstatcache();
        $ticket = (new DownloadTickets($this->projectDir))->issue('files/team/13-marvin-thiel.jpg', (int) filesize($path), (int) filemtime($path), hash_file('sha256', $path), null);

        return [$ticket['id'], $ticket['token']];
    }

    private function get(string $id, string $token): \Symfony\Component\HttpFoundation\Response
    {
        $request = Request::create('/mcp/download/'.$id);
        $request->attributes->set('download_id', $id);
        if ($token !== '') {
            $request->headers->set('Authorization', 'Bearer '.$token);
        }

        return (new McpDownloadController($this->projectDir, 'files', new NullLogger()))($request);
    }

    private function body(BinaryFileResponse $response): string
    {
        ob_start();
        $response->sendContent();

        return (string) ob_get_clean();
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach ((array) scandir($dir) as $entry) {
            if (!\is_string($entry) || $entry === '.' || $entry === '..') {
                continue;
            }

            $path = $dir.\DIRECTORY_SEPARATOR.$entry;
            is_dir($path) ? $this->removeTree($path) : @unlink($path);
        }

        @rmdir($dir);
    }
}
