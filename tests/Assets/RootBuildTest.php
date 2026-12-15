<?php

declare(strict_types=1);

namespace TypeRocket\Tests\Assets;

use TypeRocket\Core\Container;
use TypeRocket\Utility\RuntimeCache;

require_once __DIR__ . '/BuildTestCase.php';

final class RootBuildTest extends BuildTestCase
{
    public function testStarterAssetsKeepThePhpManifestContract(): void
    {
        $core = dirname(__DIR__, 2);
        $root = getenv('TYPEROCKET_ROOT') ?: dirname($core, 3);
        if (!is_file($root . '/vite.config.mjs')) {
            $this->markTestSkipped('The Root starter checkout is required for its asset build test.');
        }

        foreach (['development', 'production'] as $mode) {
            $fixture = $this->makeFixture();
            copy($root . '/vite.config.mjs', $fixture . '/vite.config.mjs');
            $this->copyDirectory($core . '/lib/js', $fixture . '/vendor/typerocket/core/lib/js');
            $this->copyDirectory($root . '/resources/assets', $fixture . '/resources/assets');

            $source = $fixture . '/resources/assets/js';
            file_put_contents($source . '/shared.js', 'export const label = name => "TypeRocket " + name;');
            foreach (['theme', 'admin'] as $entry) {
                file_put_contents($source . '/' . $entry . '.js', "import { label } from './shared.js'; globalThis.label = label('$entry');");
            }

            $this->build($fixture, $core, $mode);

            $output = $fixture . '/wordpress/assets/templates';
            $manifestPath = $output . '/mix-manifest.json';
            $manifest = json_decode(file_get_contents($manifestPath), true, flags: JSON_THROW_ON_ERROR);
            $keys = ['/theme/theme.js', '/admin/admin.js', '/admin/admin.css', '/theme/theme.css'];
            $this->assertSame($keys, array_keys($manifest));
            $this->assertSame(
                ['admin/admin.css', 'admin/admin.js', 'mix-manifest.json', 'theme/theme.css', 'theme/theme.js'],
                $this->outputFiles($output),
            );

            foreach ($keys as $key) {
                $expected = $mode === 'production' ? $key . '?id=' . md5_file($output . $key) : $key;
                $this->assertSame($expected, $manifest[$key]);
            }

            foreach (['theme', 'admin'] as $entry) {
                $result = $this->runNode([
                    '-e',
                    'const context = {}; require("node:vm").runInNewContext(require("node:fs").readFileSync(process.argv[1], "utf8"), context); process.stdout.write(context.label);',
                    $output . '/' . $entry . '/' . $entry . '.js',
                ], $fixture);
                $this->assertSame('TypeRocket ' . $entry, $result);
            }

            $this->assertPhpReference($root, $core, $manifestPath, $manifest['/theme/theme.js']);
        }
    }

    private function assertPhpReference(string $root, string $core, string $manifest, string $expected): void
    {
        require_once $root . '/helpers.php';
        foreach (['Core/Container.php', 'Utility/Data.php', 'Utility/RuntimeCache.php', 'Utility/Manifest.php'] as $file) {
            require_once $core . '/src/' . $file;
        }

        Container::singleton(RuntimeCache::class, static fn () => new RuntimeCache(), RuntimeCache::ALIAS);
        $namespace = 'starter-asset-test';
        $cache = RuntimeCache::getFromContainer();
        $previous = $cache->cache;
        try {
            tr_manifest_cache($manifest, $namespace);
            $this->assertSame($expected, tr_manifest($namespace)['/theme/theme.js']);
        } finally {
            $cache->cache = $previous;
        }
    }
}
