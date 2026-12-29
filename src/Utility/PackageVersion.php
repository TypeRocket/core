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
        if (!class_exists($class, false) || !($file = (new ReflectionClass($class))->getFileName())) {
            return null;
        }

        $packagePath = realpath(dirname($file, 3));
        if ($packagePath === false) {
            return null;
        }

        $vendors = [Config::get('paths.vendor', TYPEROCKET_PATH . '/vendor'), dirname($file, 5)];
        if (is_callable([ClassLoader::class, 'getRegisteredLoaders'])) {
            $vendors = array_merge($vendors, array_keys(ClassLoader::getRegisteredLoaders()));
        }

        foreach (array_unique($vendors) as $vendor) {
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
                if (($entry['name'] ?? null) === $package
                    && is_string($entry['version'] ?? null)
                    && is_string($entry['install-path'] ?? null) && $entry['install-path'] !== ''
                    && realpath(path_join($directory, $entry['install-path'])) === $packagePath) {
                    return [
                        'version' => $entry['version'],
                        'version_normalized' => $entry['version_normalized'] ?? $entry['version'],
                    ];
                }
            }
        }

        return null;
    }
}
