<?php

declare(strict_types=1);

namespace TypeRocket\Tests\Assets;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

abstract class BuildTestCase extends TestCase
{
    private array $fixtures = [];
    private ?string $nodePath = null;

    protected function makeFixture(): string
    {
        $this->requireNode();
        $fixture = sys_get_temp_dir() . '/typerocket-build-' . bin2hex(random_bytes(8));
        $this->assertTrue(mkdir($fixture));
        $this->fixtures[] = $fixture;

        return $fixture;
    }

    protected function copyDirectory(string $source, string $destination): void
    {
        $this->assertTrue(mkdir($destination, 0777, true));

        foreach (new FilesystemIterator($source) as $entry) {
            $target = $destination . '/' . $entry->getFilename();
            if ($entry->isDir()) {
                $this->copyDirectory($entry->getPathname(), $target);
            } else {
                $this->assertTrue(copy($entry->getPathname(), $target));
            }
        }
    }

    protected function build(string $fixture, string $package, string $mode): void
    {
        $vite = $package . '/node_modules/vite/bin/vite.js';
        if (!is_file($vite)) {
            $this->markTestSkipped('Install the package’s npm dependencies to run its asset build tests.');
        }

        if (!is_link($fixture . '/node_modules')) {
            $this->assertTrue(symlink($package . '/node_modules', $fixture . '/node_modules'));
        }

        $this->runNode([$vite, 'build', '--mode', $mode], $fixture);
    }

    protected function assertClassicScript(string $path): void
    {
        $this->runNode([
            '-e',
            'new (require("node:vm").Script)(require("node:fs").readFileSync(process.argv[1], "utf8"));',
            $path,
        ], dirname($path));
    }

    protected function runNode(array $arguments, string $directory): string
    {
        $this->requireNode();
        [$status, $output] = $this->node($arguments, $directory);
        $this->assertSame(0, $status, $output);

        return $output;
    }

    private function requireNode(): void
    {
        if ($this->nodePath !== null) {
            return;
        }

        $executable = PHP_OS_FAMILY === 'Windows' ? 'node.exe' : 'node';
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
            $candidate = $directory . DIRECTORY_SEPARATOR . $executable;
            if (is_file($candidate) && is_executable($candidate)) {
                $this->nodePath = $candidate;
                return;
            }
        }

        $this->markTestSkipped('Node.js is required for asset build tests.');
    }

    private function node(array $arguments, string $directory): array
    {
        $log = tmpfile();
        $process = proc_open([$this->nodePath, ...$arguments], [0 => ['pipe', 'r'], 1 => $log, 2 => $log], $pipes, $directory);
        if (!is_resource($process)) {
            fclose($log);
            return [1, 'Unable to start Node.js.'];
        }

        fclose($pipes[0]);
        $status = proc_close($process);
        rewind($log);
        $output = stream_get_contents($log);
        fclose($log);

        return [$status, $output];
    }

    protected function outputFiles(string $dir): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $entry) {
            $files[] = str_replace(DIRECTORY_SEPARATOR, '/', substr($entry->getPathname(), strlen($dir) + 1));
        }
        sort($files);

        return $files;
    }

    protected function tearDown(): void
    {
        foreach ($this->fixtures as $fixture) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($fixture, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($iterator as $entry) {
                if ($entry->isDir() && !$entry->isLink()) {
                    rmdir($entry->getPathname());
                } else {
                    unlink($entry->getPathname());
                }
            }
            rmdir($fixture);
        }
    }
}
