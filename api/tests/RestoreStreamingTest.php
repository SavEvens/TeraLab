<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PHPUnit\Framework\TestCase;
use TeraLab\Api\Config;
use TeraLab\Api\Tests\Support\RestoreFixture;
use ZipArchive;

final class RestoreStreamingTest extends TestCase
{
    use RestoreFixture;

    private const ARCHIVE_BYTES = 20971520;

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-stream-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
    }

    private function writeLargeFile(string $path, int $bytes): void
    {
        $handle = fopen($path, 'wb');
        self::assertIsResource($handle);
        $remaining = $bytes;
        while ($remaining > 0) {
            $chunk = random_bytes(min(65536, $remaining));
            $written = fwrite($handle, $chunk);
            self::assertSame(strlen($chunk), $written);
            $remaining -= strlen($chunk);
        }
        self::assertTrue(fclose($handle));
        chmod($path, 0600);
    }

    public function testRestoreStreamsArchiveBytesUnderLowMemoryLimit(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is required for the low-memory restore test');
        }
        $large = $this->root . '/labs/Large.unl';
        $this->writeLargeFile($large, self::ARCHIVE_BYTES);
        $expectedHash = hash_file('sha256', $large);
        $archive = $this->root . '/large-backup.zip';
        $zip = new ZipArchive();
        self::assertTrue($zip->open($archive, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        self::assertTrue($zip->addFile($large, 'labs/Restored.unl'));
        self::assertTrue($zip->close());
        @unlink($large);
        self::assertGreaterThan(16 * 1024 * 1024, filesize($archive) ?: 0);
        clearstatcache();

        $autoload = dirname(__DIR__) . '/vendor/autoload.php';
        $code = <<<'CHILD'
require getenv('TERALAB_AUTOLOAD');
$root = getenv('TERALAB_ROOT');
$archive = getenv('TERALAB_ARCHIVE');
$config = TeraLab\Api\Config::forTests($root, $root . '/data');
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT NOT NULL, updated_at INTEGER NOT NULL)');
$settings = new TeraLab\Api\System\SettingsService($pdo);
$backup = new TeraLab\Api\System\BackupService($config, $pdo, $settings);
$upload = new Slim\Psr7\UploadedFile(
    (new Slim\Psr7\Factory\StreamFactory())->createStreamFromFile($archive, 'rb'),
    'backup.zip',
    'application/zip',
    filesize($archive) ?: 0,
    UPLOAD_ERR_OK,
);
$result = $backup->restore($upload);
$target = $config->labsDir . '/Restored.unl';
if (($result['labs'] ?? 0) !== 1 || !is_file($target)) {
    fwrite(STDERR, 'restore did not publish the lab');
    exit(2);
}
echo 'ok:' . filesize($target) . ':' . hash_file('sha256', $target);
CHILD;
        $env = getenv();
        $env['TERALAB_AUTOLOAD'] = $autoload;
        $env['TERALAB_ROOT'] = $this->root;
        $env['TERALAB_ARCHIVE'] = $archive;
        $process = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=16M', '-d', 'display_errors=0', '-r', $code],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env,
        );
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $status = proc_close($process);
        self::assertSame(0, $status, 'low-memory restore failed: ' . (string) $stderr);
        self::assertSame('ok:' . self::ARCHIVE_BYTES . ':' . $expectedHash, trim((string) $stdout));
    }

    public function testBackupDownloadStreamsUnderLowMemoryLimit(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is required for the low-memory download test');
        }
        $large = $this->root . '/labs/Large.unl';
        $this->writeLargeFile($large, self::ARCHIVE_BYTES);
        mkdir($this->root . '/html/templates', 0770, true);
        file_put_contents($this->root . '/html/templates/linux.php', "<?php\n");
        mkdir($this->root . '/api/templates/builtin', 0770, true);
        file_put_contents(
            $this->root . '/api/templates/builtin/linux.yaml',
            "schema: 1\nid: linux\nname: Linux\nkind: qemu\ndefaults:\n  cpu: 1\n  ram: 512\n  ethernet: 4\noptions:\n  qemu_arch: x86_64\n"
        );

        $autoload = dirname(__DIR__) . '/vendor/autoload.php';
        $code = <<<'CHILD'
require getenv('TERALAB_AUTOLOAD');
$root = getenv('TERALAB_ROOT');
$config = TeraLab\Api\Config::forTests($root, $root . '/data');
$token = 'test-setup-token-0123456789abcdef';
file_put_contents($config->dataDir . '/setup.token', $token);
$app = (new TeraLab\Api\App($config))->create();
$request = (new Slim\Psr7\Factory\ServerRequestFactory())
    ->createServerRequest('POST', '/api/v2/setup', ['REMOTE_ADDR' => '127.0.0.1'])
    ->withHeader('Content-Type', 'application/json')
    ->withBody((new Slim\Psr7\Factory\StreamFactory())->createStream(json_encode([
        'username' => 'admin',
        'password' => 'Teralab-Admin-2026!',
        'setup_token' => $token,
    ], JSON_THROW_ON_ERROR)));
$setup = $app->handle($request);
if ($setup->getStatusCode() !== 201) {
    fwrite(STDERR, 'setup failed: ' . $setup->getStatusCode());
    exit(2);
}
if (preg_match('/' . preg_quote(TeraLab\Api\Config::COOKIE_NAME, '/') . '=([^;]+)/', $setup->getHeaderLine('Set-Cookie'), $m) !== 1) {
    fwrite(STDERR, 'missing session cookie');
    exit(3);
}
$download = $app->handle(
    (new Slim\Psr7\Factory\ServerRequestFactory())
        ->createServerRequest('GET', '/api/v2/system/backup', ['REMOTE_ADDR' => '127.0.0.1'])
        ->withCookieParams([TeraLab\Api\Config::COOKIE_NAME => $m[1]])
);
$body = $download->getBody();
if ($body->isSeekable()) {
    $body->rewind();
}
$hash = hash_init('sha256');
$bytes = 0;
while (!$body->eof()) {
    $chunk = $body->read(65536);
    if ($chunk === '') {
        break;
    }
    $bytes += strlen($chunk);
    hash_update($hash, $chunk);
}
echo json_encode([
    'status' => $download->getStatusCode(),
    'type' => $download->getHeaderLine('Content-Type'),
    'cache' => $download->getHeaderLine('Cache-Control'),
    'bytes' => $bytes,
    'sha256' => hash_final($hash),
], JSON_THROW_ON_ERROR);
CHILD;
        $env = getenv();
        $env['TERALAB_AUTOLOAD'] = $autoload;
        $env['TERALAB_ROOT'] = $this->root;
        $process = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=16M', '-d', 'display_errors=0', '-r', $code],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env,
        );
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $status = proc_close($process);
        self::assertSame(0, $status, 'low-memory download failed: ' . (string) $stderr);
        $result = json_decode((string) $stdout, true, 32, JSON_THROW_ON_ERROR);
        self::assertSame(200, $result['status']);
        self::assertSame('application/zip', $result['type']);
        self::assertSame('no-store', $result['cache']);
        self::assertGreaterThan(16 * 1024 * 1024, $result['bytes']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $result['sha256']);
    }
}
