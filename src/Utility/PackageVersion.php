<?php

namespace TypeRocket\Utility;

use Composer\Autoload\ClassLoader;
use ReflectionClass;
use TypeRocket\Core\Config;

class PackageVersion
{
    /**
     * Find Composer's version metadata for the loaded copy of a TypeRocket package.
     *
     * @param string $package The Composer package name.
     * @param string $class A loaded class under the package's src/Core directory.
     * @return array{version: string, version_normalized: string}|null
     */
    public static function find(string $package, string $class): ?array
    {
        if (!$path = static::getLoadedPath($class)) {
            return null;
        }

        foreach (static::readInstalled([$package => $path]) as [$installedPath, $metadata]) {
            if ($installedPath === $path) {
                return $metadata;
            }
        }

        return null;
    }

    /**
     * Find distinct package copies and match them to the classes already in use.
     * @param array<string, string> $classes Composer package names and their runtime classes.
     * @param string[] $vendors Additional Composer vendor directories to inspect.
     * @return list<array{package: string, version: ?string, path: string, loaded: bool}>
     */
    public static function inventory(array $classes, array $vendors = []): array
    {
        $loaded = array_map([static::class, 'getLoadedPath'], $classes);
        $installed = [];
        foreach (static::readInstalled($loaded, $vendors) as $package => [$path, $metadata]) {
            $installed[$package][$path] ??= $metadata;
        }
        $copies = [];

        foreach ($loaded as $package => $loadedPath) {
            $paths = $installed[$package] ?? [];
            if ($loadedPath !== null && !isset($paths[$loadedPath])) {
                $paths[$loadedPath] = ['version' => null];
            }
            ksort($paths);

            foreach ($paths as $path => $metadata) {
                $copies[] = ['package' => $package, 'version' => $metadata['version'], 'path' => $path, 'loaded' => $path === $loadedPath];
            }
        }

        return $copies;
    }

    /**
     * Get the package directory for an already loaded class under src/Core.
     * @param string $class The runtime class.
     * @return string|null
     */
    protected static function getLoadedPath(string $class): ?string
    {
        if (!class_exists($class, false) || !($file = (new ReflectionClass($class))->getFileName())) {
            return null;
        }

        return realpath(dirname($file, 3)) ?: null;
    }

    /**
     * Read Composer metadata without loading PHP files from other installations.
     * @param array<string, ?string> $loaded The package names to find and any loaded package paths.
     * @param string[] $vendors Additional Composer vendor directories to inspect.
     * @return iterable<string, array{string, array{version: string, version_normalized: string}}>
     */
    protected static function readInstalled(array $loaded, array $vendors = []): iterable
    {
        $knownVendors = [Config::get('paths.vendor', TYPEROCKET_PATH . '/vendor')];
        foreach (array_filter($loaded) as $path) {
            $knownVendors[] = dirname($path, 2);
        }
        if (is_callable([ClassLoader::class, 'getRegisteredLoaders'])) {
            $knownVendors = array_merge($knownVendors, array_keys(ClassLoader::getRegisteredLoaders()));
        }

        foreach (array_unique(array_merge($knownVendors, $vendors)) as $vendor) {
            $directory = $vendor . '/composer';
            $manifest = $directory . '/installed.json';
            if (!is_file($manifest) || !is_readable($manifest)) {
                continue;
            }

            $metadata = json_decode((string) file_get_contents($manifest), true);
            $packages = $metadata['packages'] ?? null;
            if (!is_array($packages)) {
                continue;
            }

            foreach ($packages as $entry) {
                $name = $entry['name'] ?? null;
                $path = $entry['install-path'] ?? null;
                if (!is_string($name) || !array_key_exists($name, $loaded) || !is_string($entry['version'] ?? null)
                    || !is_string($path) || $path === '' || !($path = realpath(path_join($directory, $path))) || !is_dir($path)) {
                    continue;
                }

                yield $name => [$path, [
                    'version' => $entry['version'],
                    'version_normalized' => $entry['version_normalized'] ?? $entry['version'],
                ]];
            }
        }
    }
}
