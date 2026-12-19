<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Regression coverage for the batched PHP lint entry points: the tracked-file
 * script and the API composer lint command. Uses temporary repositories only.
 */
final class LintScriptsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-lint-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0770, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->root)) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($iterator as $item) {
                if ($item->isDir()) {
                    rmdir($item->getPathname());
                } else {
                    unlink($item->getPathname());
                }
            }
            rmdir($this->root);
        }
    }

    public function testPhpLintScriptPassesAllowlistAndOddPaths(): void
    {
        $repo = $this->initLintRepo();
        $valid = [
            'good.php',
            'dir with space/odd name.php',
            '-dash.php',
            'weird[1] $name.php',
        ];
        foreach ($valid as $path) {
            $this->writeFile($repo . '/' . $path, "<?php echo 1;\n");
        }
        $allowlisted = 'allowlisted bad.php';
        $this->writeFile($repo . '/' . $allowlisted, "<?php echo ;\n");
        $this->git($repo, ['add', '-A']);
        // Untracked PHP files are outside the lint scope.
        $this->writeFile($repo . '/untracked bad.php', "<?php echo ;\n");

        $result = $this->runCommand(['bash', $repo . '/scripts/php-lint.sh'], $repo);

        self::assertSame(0, $result['rc'], $result['stderr']);
        self::assertSame(
            "PHP lint OK (4 files checked, allowlisted baseline failures excluded)\n",
            $result['stdout'],
        );
        self::assertSame('', $result['stderr']);
    }

    public function testPhpLintScriptReportsEveryFailureAndExitNonZero(): void
    {
        $repo = $this->initLintRepo();
        $this->writeFile($repo . '/ok.php', "<?php echo 1;\n");
        $this->writeFile($repo . '/bad one.php', "<?php echo ;\n");
        $this->writeFile($repo . '/bad two.php', "<?php echo ;\n");
        $this->git($repo, ['add', '-A']);

        $result = $this->runCommand(['bash', $repo . '/scripts/php-lint.sh'], $repo);

        self::assertSame(1, $result['rc']);
        self::assertSame('', $result['stdout']);
        self::assertStringContainsString('bad one.php', $result['stderr']);
        self::assertStringContainsString('bad two.php', $result['stderr']);
        self::assertSame(2, substr_count($result['stderr'], 'PHP Parse error'));
        self::assertStringNotContainsString('No syntax errors detected', $result['stderr']);
        self::assertStringContainsString('PHP lint failed', $result['stderr']);
    }

    public function testPhpLintScriptHandlesEmptyTrackedList(): void
    {
        $repo = $this->initLintRepo();
        $this->git($repo, ['add', '-A']);

        $result = $this->runCommand(['bash', $repo . '/scripts/php-lint.sh'], $repo);

        self::assertSame(0, $result['rc'], $result['stderr']);
        self::assertSame(
            "PHP lint OK (0 files checked, allowlisted baseline failures excluded)\n",
            $result['stdout'],
        );
        self::assertSame('', $result['stderr']);
    }

    public function testPhpLintScriptBatchesBoundedAndPrefixesPaths(): void
    {
        $repo = $this->initLintRepo();
        for ($index = 1; $index <= 130; $index++) {
            $this->writeFile(sprintf('%s/src/file%03d.php', $repo, $index), "<?php echo 1;\n");
        }
        $this->writeFile($repo . '/-dash.php', "<?php echo 1;\n");
        $this->git($repo, ['add', '-A']);

        $bin = $this->root . '/fake-bin';
        $log = $this->root . '/php-calls.log';
        mkdir($bin, 0770, true);
        $script = "#!/usr/bin/env bash\n"
            . "{\n"
            . "\tprintf 'CALL'\n"
            . "\tfor arg in \"\$@\"; do printf '\\t%s' \"\$arg\"; done\n"
            . "\tprintf '\\n'\n"
            . "} >>'$log'\n"
            . "exit 0\n";
        $this->writeFile($bin . '/php', $script);
        chmod($bin . '/php', 0755);

        $env = getenv();
        $env['PATH'] = $bin . ':' . ($env['PATH'] ?? '/usr/bin:/bin');
        $result = $this->runCommand(
            ['bash', $repo . '/scripts/php-lint.sh'],
            $repo,
            $env,
        );

        self::assertSame(0, $result['rc'], $result['stderr']);
        self::assertStringContainsString('PHP lint OK (131 files checked', $result['stdout']);
        $lines = file($log, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines);
        self::assertCount(2, $lines);
        $counts = [];
        $sawDash = false;
        $totalFiles = 0;
        foreach ($lines as $line) {
            $fields = explode("\t", $line);
            self::assertSame('CALL', $fields[0]);
            $args = array_slice($fields, 1);
            self::assertSame('-l', $args[0]);
            self::assertNotContains('--', $args);
            $files = array_slice($args, 1);
            self::assertLessThanOrEqual(128, count($files));
            foreach ($files as $file) {
                self::assertStringStartsWith('./', $file);
                if ($file === './-dash.php') {
                    $sawDash = true;
                }
            }
            $counts[] = count($files);
            $totalFiles += count($files);
        }
        self::assertSame([128, 3], $counts);
        self::assertSame(131, $totalFiles);
        self::assertTrue($sawDash, 'the dash-prefixed path must be passed with ./');
    }

    public function testComposerLintScriptBatchesAndReportsFailures(): void
    {
        $command = $this->composerLintCommand();
        $dir = $this->root . '/composer-lint';
        foreach (['src', 'public', 'tests'] as $subdir) {
            mkdir($dir . '/' . $subdir, 0770, true);
        }
        for ($index = 1; $index <= 104; $index++) {
            $this->writeFile(sprintf('%s/src/f%03d.php', $dir, $index), "<?php echo 1;\n");
        }
        $this->writeFile($dir . '/public/bad.php', "<?php echo ;\n");
        $this->writeFile($dir . '/tests/z-bad.php', "<?php echo ;\n");

        $bin = $this->root . '/composer-fake-bin';
        $log = $this->root . '/composer-php-calls.log';
        mkdir($bin, 0770, true);
        $script = "#!/usr/bin/env bash\n"
            . "printf 'CALL\\t%s\\n' \"\$*\" >>'$log'\n"
            . "for arg in \"\$@\"; do\n"
            . "\tcase \"\$arg\" in\n"
            . "\t\t*bad.php)\n"
            . "\t\t\tprintf 'PHP Parse error: syntax error in %s on line 1\\n' \"\$arg\" >&2\n"
            . "\t\t\texit 255\n"
            . "\t\t\t;;\n"
            . "\tesac\n"
            . "done\n"
            . "exit 0\n";
        $this->writeFile($bin . '/php', $script);
        chmod($bin . '/php', 0755);
        $env = getenv();
        $env['PATH'] = $bin . ':' . ($env['PATH'] ?? '/usr/bin:/bin');

        $result = $this->runCommand(['sh', '-c', $command], $dir, $env);

        self::assertNotSame(0, $result['rc']);
        self::assertStringContainsString('public/bad.php', $result['stderr']);
        self::assertStringContainsString('tests/z-bad.php', $result['stderr']);
        $lines = file($log, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines);
        self::assertCount(2, $lines);
        self::assertStringStartsWith("CALL\t-l public/bad.php ", $lines[0]);
        self::assertStringContainsString('tests/z-bad.php', $lines[1]);
        foreach ($lines as $line) {
            self::assertStringNotContainsString("\t--", $line);
        }
    }

    public function testComposerLintScriptEmptyDirectoriesDoesNotInvokePhp(): void
    {
        $command = $this->composerLintCommand();
        $dir = $this->root . '/composer-empty';
        foreach (['src', 'public', 'tests'] as $subdir) {
            mkdir($dir . '/' . $subdir, 0770, true);
        }
        $bin = $this->root . '/composer-empty-bin';
        $log = $this->root . '/composer-empty.log';
        mkdir($bin, 0770, true);
        $this->writeFile(
            $bin . '/php',
            "#!/usr/bin/env bash\nprintf 'INVOKED\\n' >>'$log'\nexit 1\n",
        );
        chmod($bin . '/php', 0755);
        $env = getenv();
        $env['PATH'] = $bin . ':' . ($env['PATH'] ?? '/usr/bin:/bin');

        $result = $this->runCommand(['sh', '-c', $command], $dir, $env);

        self::assertSame(0, $result['rc'], $result['stderr']);
        self::assertSame('', $result['stdout']);
        self::assertFileDoesNotExist($log);
    }

    public function testComposerLintScriptWithRealPhpHandlesSpacesAndMultipleFailures(): void
    {
        $command = $this->composerLintCommand();
        $dir = $this->root . '/composer-real';
        foreach (['src', 'public', 'tests'] as $subdir) {
            mkdir($dir . '/' . $subdir, 0770, true);
        }
        $this->writeFile($dir . '/src/odd name.php', "<?php echo 1;\n");
        $this->writeFile($dir . '/tests/bad one.php', "<?php echo ;\n");
        $this->writeFile($dir . '/tests/bad two.php', "<?php echo ;\n");
        $env = getenv();
        $env['PATH'] = dirname(PHP_BINARY) . ':' . ($env['PATH'] ?? '/usr/bin:/bin');

        $result = $this->runCommand(['sh', '-c', $command], $dir, $env);
        $combined = $result['stdout'] . $result['stderr'];

        self::assertNotSame(0, $result['rc']);
        self::assertStringContainsString('src/odd name.php', $combined);
        self::assertStringContainsString('tests/bad one.php', $combined);
        self::assertStringContainsString('tests/bad two.php', $combined);
        self::assertSame(2, substr_count($combined, 'PHP Parse error'));
    }

    private function initLintRepo(): string
    {
        $repo = $this->root . '/repo';
        mkdir($repo . '/scripts', 0770, true);
        mkdir($repo . '/tests/ci', 0770, true);
        copy(
            dirname(__DIR__, 2) . '/scripts/php-lint.sh',
            $repo . '/scripts/php-lint.sh',
        );
        $this->writeFile(
            $repo . '/tests/ci/php-lint-allowlist.txt',
            "# test allowlist\nallowlisted bad.php\n",
        );
        $result = $this->runCommand(['git', 'init', '-q', $repo], $this->root);
        self::assertSame(0, $result['rc'], $result['stderr']);
        return $repo;
    }

    /**
     * @param list<string> $args
     */
    private function git(string $repo, array $args): void
    {
        $result = $this->runCommand(array_merge(['git', '-C', $repo], $args), $repo);
        self::assertSame(0, $result['rc'], $result['stderr']);
    }

    private function composerLintCommand(): string
    {
        $raw = file_get_contents(dirname(__DIR__, 2) . '/api/composer.json');
        self::assertIsString($raw);
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        $scripts = $data['scripts'] ?? null;
        self::assertIsArray($scripts);
        $lint = $scripts['lint'] ?? null;
        self::assertIsString($lint);
        return $lint;
    }

    private function writeFile(string $path, string $content): void
    {
        $directory = dirname($path);
        if (!is_dir($directory)) {
            mkdir($directory, 0770, true);
        }
        file_put_contents($path, $content);
    }

    /**
     * @param list<string> $command
     * @param array<string, string>|null $env
     * @return array{rc: int, stdout: string, stderr: string}
     */
    private function runCommand(array $command, string $cwd, ?array $env = null): array
    {
        $process = proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $cwd,
            $env,
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [
            'rc' => proc_close($process),
            'stdout' => $stdout,
            'stderr' => $stderr,
        ];
    }
}
