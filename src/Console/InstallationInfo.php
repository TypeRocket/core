<?php

namespace TypeRocket\Console;

use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Helper\TableSeparator;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Terminal;
use TypeRocket\Core\Config;
use TypeRocket\Core\System;
use TypeRocket\Utility\PackageVersion;

class InstallationInfo
{
    /**
     * Display the same installation report in Galaxy and WP-CLI.
     *
     * @param OutputInterface $output The console output.
     * @param string $format The table or JSON output format.
     * @return void
     */
    public function write(OutputInterface $output, string $format): void
    {
        $info = $this->getInfo();

        if ($format === 'json') {
            $output->writeln(wp_json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), OutputInterface::OUTPUT_RAW);
            return;
        }

        $overrides = $info['overrides'];
        $composer = $info['composer'];
        unset($info['overrides'], $info['composer']);

        $wordpress = array_intersect_key($info, array_flip([
            'site_url', 'wordpress_version', 'php_version', 'wordpress_path', 'pretty_permalinks', 'permalink_structure',
        ]));
        $tables = [
            'WordPress site' => [
                $wordpress,
                ['WordPress setting', 'Site configuration'],
                sprintf('WordPress %s · PHP %s · Pretty permalinks %s', $info['wordpress_version'], $info['php_version'], $info['pretty_permalinks'] ? 'enabled' : 'disabled'),
            ],
            'TypeRocket installation' => [
                array_diff_key($info, $wordpress),
                ['Installation detail', 'Detected setting or path'],
                sprintf('TypeRocket %s · %s · %d of %d override folders active', ucfirst($info['edition']), $info['installation'], $overrides['active_count'], $overrides['folder_count']),
            ],
        ];
        $tableWidth = min(110, max(24, (new Terminal())->getWidth()));
        $labelWidth = min(23, intdiv($tableWidth, 3));
        // Allow two padding spaces per column and one border at each column boundary.
        $detailWidths = [$labelWidth, $tableWidth - $labelWidth - 7];

        foreach ($tables as $title => [$fields, $headers, $summary]) {
            $rows = [];
            foreach ($fields as $field => $value) {
                $label = ucfirst(str_replace('_', ' ', $field));
                $label = strtr($label, ['Wordpress' => 'WordPress', 'Php' => 'PHP', 'url' => 'URL']);
                $display = is_bool($value) ? ($value ? 'Enabled' : 'Disabled') : ($value ?? '—');
                $rows[] = [$label, OutputFormatter::escape((string) $display)];
            }

            if ($title === 'TypeRocket installation') {
                $output->writeln('');
                $rows[] = new TableSeparator();
                foreach ($overrides['folders'] as $name => $folder) {
                    $status = ucfirst($folder['status']);
                    $rows[] = [ucfirst($name) . ' folder', OutputFormatter::escape($folder['path'] ? "$status · {$folder['path']}" : $status)];
                }
            }

            $this->writeTable($output, $title, $headers, $rows, $detailWidths);
            $output->writeln(wordwrap($summary, $tableWidth), OutputInterface::OUTPUT_RAW);
        }

        $output->writeln('');
        $compact = $tableWidth < 76;
        $headers = $compact ? ['Composer package', 'Version, status and path'] : ['Composer package', 'Version', 'Status', 'Package path'];
        $widths = $detailWidths;
        if (!$compact) {
            $widths = [$labelWidth, 12, 8];
            $widths[] = $tableWidth - array_sum($widths) - 13;
        }
        $rows = [];
        foreach ($composer['packages'] as $copy) {
            $version = $copy['version'] ?? 'Unknown';
            $status = $copy['loaded'] ? 'Loaded' : 'Detected';
            $row = $compact
                ? [$copy['package'], "$version · $status\n{$copy['path']}"]
                : [$copy['package'], $version, $status, $copy['path']];
            $rows[] = array_map([OutputFormatter::class, 'escape'], $row);
        }

        $this->writeTable($output, 'TypeRocket Composer packages', $headers, $rows, $widths);
        $output->writeln(sprintf(
            'Package copies: %d · Loaded: %d',
            count($composer['packages']),
            count(array_filter($composer['packages'], static fn(array $copy): bool => $copy['loaded']))
        ));
        if ($composer['warning'] !== null) {
            $warning = wordwrap('Warning: ' . $composer['warning'], $tableWidth);
            $output->writeln('<comment>' . $warning . '</comment>');
        }
    }

    /**
     * Render a titled table with fixed column widths, wrapping long cell values.
     * @param OutputInterface $output The console output.
     * @param string $title The label above the table.
     * @param string[] $headers Column headings.
     * @param array $rows Formatted table rows.
     * @param int[] $widths Column widths excluding padding and borders.
     * @return void
     */
    private function writeTable(OutputInterface $output, string $title, array $headers, array $rows, array $widths): void
    {
        $output->writeln('<info>' . $title . '</info>');
        $table = (new Table($output))
            ->setStyle('box')
            ->setHeaders($headers)
            ->setColumnWidths($widths)
            ->setRows($rows);
        foreach ($widths as $column => $width) {
            $table->setColumnMaxWidth($column, $width);
        }
        $table->render();
    }

    /**
     * Collect runtime information and locate Galaxy files without running Galaxy.
     *
     * @return array
     */
    public function getInfo(): array
    {
        $config = Config::getFromContainer();
        $wordpress = untrailingslashit(ABSPATH);
        $permalinkStructure = (string) get_option('permalink_structure', '');
        $siteLauncher = $wordpress . '/galaxy';
        $runtimeLauncher = TYPEROCKET_PATH . '/galaxy';
        $app = $config->locate('paths.app');
        $autoload = defined('TYPEROCKET_AUTOLOAD_APP') ? TYPEROCKET_AUTOLOAD_APP['folder'] ?? null : null;
        $routes = $config->locate('paths.routes');

        $folders = [
            'app' => $this->getFolder($app, 'app'),
            'config' => $this->getFolder($config->getRoot(), 'config'),
            'resources' => $this->getFolder($config->locate('paths.resources'), 'resources'),
            'routes' => $this->getFolder($routes, 'routes'),
            'storage' => $this->getFolder($config->locate('paths.storage'), 'storage'),
        ];

        // A plugin can redirect the app autoloader separately from the Galaxy generator path.
        $autoloadFolder = $this->getFolder($autoload, 'app');
        if ($autoloadFolder['status'] === 'override') {
            $folders['app'] = $autoloadFolder;
        }

        $active = count(array_filter($folders, static fn(array $folder): bool => $folder['status'] === 'override'));
        $copies = PackageVersion::inventory([
            'typerocket/core' => System::class,
            'typerocket/professional' => System::ADVANCED,
        ], $this->getSiteVendorDirectories());
        $versions = array_column(array_filter($copies, static fn(array $copy): bool => $copy['loaded']), 'version', 'package');
        $multiple = count(array_unique(array_column($copies, 'package'))) < count($copies);
        $warning = $multiple
            ? 'Multiple TypeRocket copies detected. If more than one copy tries to load, load order can determine which version runs and whether another plugin skips setup. Mixing versions can cause missing features or PHP errors. Check the loaded paths to see which copies this request uses.'
            : null;

        return [
            'site_url' => home_url('/'),
            'wordpress_version' => get_bloginfo('version'),
            'php_version' => PHP_VERSION,
            'installation' => $this->getInstallation(),
            'edition' => class_exists(System::ADVANCED, false) ? 'pro' : 'open',
            'core_version' => $versions['typerocket/core'] ?? null,
            'pro_version' => $versions['typerocket/professional'] ?? null,
            'plugin_version' => defined('TYPEROCKET_PLUGIN_VERSION') ? TYPEROCKET_PLUGIN_VERSION : null,
            'wordpress_path' => $wordpress,
            'pretty_permalinks' => $permalinkStructure !== '',
            'permalink_structure' => $permalinkStructure === '' ? null : $permalinkStructure,
            'runtime_path' => TYPEROCKET_PATH,
            'app_path' => $app,
            'app_autoload_path' => $autoload,
            'config_path' => $config->getRoot(),
            'routes_path' => $routes,
            'assets_path' => $config->locate('paths.assets'),
            'galaxy_site_launcher' => is_file($siteLauncher) ? $siteLauncher : null,
            'galaxy_runtime_launcher' => is_file($runtimeLauncher) ? $runtimeLauncher : null,
            'overrides' => [
                'active' => $active > 0,
                'active_count' => $active,
                'folder_count' => count($folders),
                'folders' => $folders,
            ],
            'composer' => [
                'packages' => $copies,
                'multiple_installations' => $multiple,
                'warning' => $warning,
            ],
        ];
    }

    /**
     * Include standard Composer locations for themes and plugins that may have skipped their bootstrap.
     * @return string[]
     */
    protected function getSiteVendorDirectories(): array
    {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $roots = [untrailingslashit(ABSPATH), get_stylesheet_directory(), get_template_directory(), WPMU_PLUGIN_DIR];
        foreach (array_keys(get_plugins()) as $plugin) {
            $roots[] = dirname(WP_PLUGIN_DIR . '/' . $plugin);
        }

        $vendors = [];
        foreach (array_unique($roots) as $root) {
            $vendors[] = $root . '/vendor';
            $vendors[] = $root . '/typerocket/vendor';
        }

        return $vendors;
    }

    /**
     * Compare a resolved directory to the runtime default, following symlinks.
     *
     * @param string|null $path The effective directory.
     * @param string $folder The directory relative to the TypeRocket runtime.
     * @return array{path: string|null, status: string}
     */
    protected function getFolder(?string $path, string $folder): array
    {
        $default = rtrim(TYPEROCKET_PATH, '/\\') . '/' . $folder;
        $resolved = $path ? realpath($path) : false;

        $status = match (true) {
            !$path => 'unconfigured',
            $resolved === false || !is_dir($resolved) => 'missing',
            $resolved === realpath($default) => 'runtime',
            default => 'override',
        };

        return ['path' => $path, 'status' => $status];
    }

    /**
     * Identify the installation from the active TypeRocket bootstrap.
     *
     * @return string
     */
    protected function getInstallation(): string
    {
        if (defined('TYPEROCKET_PLUGIN_INSTALL')) {
            return 'plugin';
        }

        if (defined('TYPEROCKET_ROOT_INSTALL') && TYPEROCKET_ROOT_INSTALL) {
            return 'composer-root';
        }

        if (defined('TYPEROCKET_MU_INSTALL')) {
            return 'composer-mu';
        }

        $runtime = realpath(TYPEROCKET_PATH);
        foreach ([get_stylesheet_directory(), get_template_directory()] as $directory) {
            $theme = realpath($directory);
            if ($theme !== false && ($runtime === $theme || str_starts_with((string) $runtime, $theme . DIRECTORY_SEPARATOR))) {
                return 'theme';
            }
        }

        return 'custom';
    }
}
