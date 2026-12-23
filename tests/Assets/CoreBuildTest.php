<?php

declare(strict_types=1);

namespace TypeRocket\Tests\Assets;

use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/BuildTestCase.php';

final class CoreBuildTest extends BuildTestCase
{
    private const VERSIONED_FILES = [
        'js/builder.ext.js',
        'js/core.js',
        'js/media-focal-point.js',
        'css/core.css',
        'js/global.js',
    ];

    private const STATIC_FILES = [
        'img/chosen-sprite.png',
        'img/chosen-sprite@2x.png',
        'js/lib/chosen.min.js',
    ];

    #[DataProvider('buildModes')]
    public function testBuildPreservesClassicScriptsAndAssetManifest(string $mode): void
    {
        $package = dirname(__DIR__, 2);
        $fixture = $this->makeFixture();
        foreach (['package.json', 'vite.config.mjs'] as $file) {
            copy($package . '/' . $file, $fixture . '/' . $file);
        }
        foreach (['assets/js', 'assets/sass', 'lib'] as $directory) {
            $this->copyDirectory($package . '/' . $directory, $fixture . '/' . $directory);
        }
        $dist = $fixture . '/assets/dist';
        foreach (self::STATIC_FILES as $file) {
            $path = $dist . '/' . $file;
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            copy($package . '/assets/dist/' . $file, $path);
        }

        // WordPress loads each script independently, even if two entries share a module.
        file_put_contents($fixture . '/assets/js/shared-fixture.js', "window.coreBuildSharedFixture = true;\n");
        foreach (['core.js', 'global.js'] as $file) {
            file_put_contents($fixture . '/assets/js/' . $file, "\nimport './shared-fixture.js';\n", FILE_APPEND);
        }

        $this->build($fixture, $package, $mode);

        $expected = [...self::VERSIONED_FILES, ...self::STATIC_FILES, 'mix-manifest.json'];
        sort($expected);
        $this->assertSame($expected, $this->outputFiles($dist));

        $manifest = [];
        foreach (self::VERSIONED_FILES as $file) {
            $path = $dist . '/' . $file;
            $hash = substr(md5_file($path), 0, 20);
            $manifest['/' . $file] = '/' . $file . '?id=' . $hash;

            if (str_ends_with($file, '.js')) {
                $this->assertClassicScript($path);
            }
            if ($file === 'js/core.js' || $file === 'js/global.js') {
                $this->assertStringContainsString('coreBuildSharedFixture', file_get_contents($path));
            }
        }

        $this->assertSame(
            json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
            file_get_contents($dist . '/mix-manifest.json')
        );
        foreach (self::STATIC_FILES as $file) {
            $this->assertFileEquals($package . '/assets/dist/' . $file, $dist . '/' . $file);
        }
    }

    public static function buildModes(): array
    {
        return [
            'development' => ['development'],
            'production' => ['production'],
        ];
    }
}
