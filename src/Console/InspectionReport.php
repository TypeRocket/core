<?php

namespace TypeRocket\Console;

use ReflectionClass;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Helper;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Terminal;
use Symfony\Component\String\UnicodeString;
use TypeRocket\Register\PostType;
use TypeRocket\Register\Registry;
use TypeRocket\Register\Taxonomy;

class InspectionReport
{
    /**
     * Describe a registered handler without calling it or reading object state.
     *
     * @param mixed $handler The registered handler.
     * @return string|null
     */
    public static function handlerLabel(mixed $handler): ?string
    {
        if (is_array($handler)) {
            [$class, $method] = array_values($handler) + [null, null];
            $class = is_object($class) ? $class::class : $class;
            return is_string($class) && is_string($method) ? $class . '::' . $method : null;
        }

        return is_object($handler) ? $handler::class : (is_string($handler) ? $handler : null);
    }

    /**
     * Locate a bound class without creating an instance or calling it.
     *
     * @param mixed $class The registered class name, if any.
     * @param string $source Where the binding was found.
     * @return array|null
     */
    public static function describeBinding(mixed $class, string $source): ?array
    {
        if (!static::hasClassBinding($class)) {
            return null;
        }

        $reflection = class_exists($class) ? new ReflectionClass($class) : null;

        return [
            'class' => $class,
            'source' => $source,
            'resolved' => $reflection !== null,
            'file' => $reflection?->getFileName() ?: null,
            'line' => $reflection?->getStartLine() ?: null,
        ];
    }

    /**
     * Check whether a class name is recorded without loading the class.
     * @param mixed $class The recorded binding.
     * @return bool
     */
    public static function hasClassBinding(mixed $class): bool
    {
        return is_string($class) && $class !== '';
    }

    /**
     * Find the model used by a registered post type or taxonomy and where it was declared.
     * @param array $resource The TypeRocket registry entry, when available.
     * @return array{mixed, string}
     */
    public static function resourceModel(array $resource): array
    {
        $model = $resource['model'] ?? null;
        $registrar = $resource['object'] ?? null;
        if (static::hasClassBinding($model)) {
            return [$model, 'registry'];
        }

        return match (true) {
            $registrar instanceof PostType => [$registrar->getModelClass(), 'post-type registration'],
            $registrar instanceof Taxonomy => [$registrar->getModelClass(), 'taxonomy registration'],
            default => [null, 'registry'],
        };
    }

    /**
     * Describe TypeRocket's involvement in an active WordPress registration.
     * @param \WP_Post_Type|\WP_Taxonomy $registered The current WordPress registration.
     * @param array $resource The TypeRocket registry entry, when available.
     * @return string
     */
    public static function resourceRegistration(object $registered, array $resource): string
    {
        $registration = Registry::getResourceRegistration($registered);
        if ($registration !== null) {
            return $registration;
        }

        return static::hasClassBinding($resource['model'] ?? null) || static::hasClassBinding($resource['controller'] ?? null)
            ? 'bindings_only'
            : 'none';
    }

    /**
     * Identify the source of the active post type or taxonomy registration.
     * @param \WP_Post_Type|\WP_Taxonomy $registered The current WordPress registration.
     * @return string
     */
    public static function resourceRegistrant(object $registered): string
    {
        if (Registry::getResourceRegistration($registered) === 'registered') {
            return 'typerocket';
        }

        return $registered->_builtin ? 'wordpress_core' : 'other';
    }

    /**
     * Label a registration source for the terminal.
     * @param string $source The source from the inspection report.
     * @return string
     */
    private static function registrantLabel(string $source): string
    {
        return match ($source) {
            'typerocket' => 'TypeRocket',
            'wordpress_core' => 'WordPress core',
            default => 'Other code',
        };
    }

    /**
     * Describe file overrides, configured routing, and routes added by this resource.
     * @param array $resource The TypeRocket registry entry, when available.
     * @return array
     */
    public static function resourceTemplates(array $resource): array
    {
        $registrar = $resource['object'] ?? null;
        $files = [];
        $routing = ['mode' => 'none', 'handlers' => [], 'routes' => []];
        if ($registrar instanceof PostType || $registrar instanceof Taxonomy) {
            $files = array_filter((array) $registrar->getTemplates(), static fn($path): bool => is_string($path) && $path !== '');
            $routing = $registrar->getTemplateRouting();
        }

        $routes = [];
        foreach ($routing['routes'] as $route) {
            $routes[$route->slug()] = static::handlerLabel($route->handler());
        }

        return [
            'files' => $files,
            'routing_mode' => $routing['mode'],
            'configured_handlers' => array_map([static::class, 'handlerLabel'], $routing['handlers']),
            'registered_routes' => $routes,
            'status' => match (true) {
                (bool) $routes => $files ? 'file_and_route' : 'route',
                $routing['mode'] !== 'none' => $files ? 'file_and_route_configured' : 'route_configured',
                (bool) $files => 'file',
                default => 'none',
            },
        ];
    }

    /**
     * Display the registration and class locations in the terminal.
     *
     * @param OutputInterface $output Output stream.
     * @param string $format Table or JSON.
     * @param string $title Table heading.
     * @param array $report The inspection report.
     * @param array $headers Column headings for the registration table.
     * @param string $summary Summary of the registration table.
     * @return void
     */
    public static function write(
        OutputInterface $output,
        string $format,
        string $title,
        array $report,
        array $headers = ['Registration detail', 'Current configuration'],
        string $summary = ''
    ): void {
        if ($format === 'json') {
            $output->writeln(wp_json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), OutputInterface::OUTPUT_RAW);
            return;
        }

        $rows = [];
        foreach ($report['registration'] as $field => $value) {
            $label = ucfirst(str_replace('_', ' ', $field));
            if ($field === 'registered_by') {
                $value = static::registrantLabel($value);
            }
            $rows[] = [strtr($label, ['Rest' => 'REST', ' rest' => ' REST', ' ui' => ' UI']), static::formatCell($value)];
        }
        static::writeTable($output, $title, $headers, $rows, $summary);

        if ($bindings = $report['typerocket'] ?? null) {
            $rows = [];
            if (isset($bindings['registration'])) {
                $description = match ($bindings['registration']) {
                    'registered' => 'Registered by TypeRocket',
                    'extended' => 'Extended an existing registration',
                    'bindings_only' => 'Model or controller binding only',
                    default => 'None recorded',
                };
                $rows[] = ['TypeRocket registration', $description];
                unset($bindings['registration']);
            }
            if (array_key_exists('resource', $bindings)) {
                $rows[] = ['TypeRocket resource', OutputFormatter::escape($bindings['resource'] ?? '—')];
                unset($bindings['resource']);
            }
            $recorded = 0;
            $resolved = 0;
            foreach ($bindings as $name => $binding) {
                $description = 'No binding recorded';
                if ($binding) {
                    $recorded++;
                    $resolved += (int) $binding['resolved'];
                    $description = $binding['class'] . ' (' . ($binding['resolved'] ? $binding['source'] : 'unresolved') . ')';
                }
                $rows[] = [ucfirst($name), OutputFormatter::escape($description)];
                if ($binding['file'] ?? null) {
                    $rows[] = [ucfirst($name) . ' source', OutputFormatter::escape($binding['file'] . ':' . $binding['line'])];
                }
            }

            $summary = $recorded === 0
                ? 'No class bindings recorded.'
                : sprintf('Resolved %d of %d recorded class %s.', $resolved, $recorded, $recorded === 1 ? 'binding' : 'bindings');
            $output->writeln('');
            static::writeTable($output, 'TypeRocket bindings', ['Binding', 'Registered class or source'], $rows, $summary);
        }

        if (isset($report['method_mappings'])) {
            $mapping = $report['method_mappings'];
            $rows = [];
            foreach ($mapping['methods'] as $method => $target) {
                $rows[] = [static::formatCell($method), static::formatCell($target['action']), static::formatCell($target['handler'])];
            }
            $rows[] = ['Unmapped methods', static::formatCell($mapping['default']['action']), static::formatCell($mapping['default']['handler'])];
            $output->writeln('');
            static::writeTable($output, 'Admin page method mappings', ['HTTP method', 'Action', 'Request handler'], $rows, '');
        }

        if (isset($report['template_overrides'])) {
            $templates = $report['template_overrides'];
            $rows = [['Routing mode', '—', ucfirst($templates['routing_mode'])]];
            foreach ($templates['files'] as $context => $file) {
                $rows[] = ['Template file', static::formatCell($context), static::formatCell($file)];
            }
            foreach ($templates['configured_handlers'] as $action => $handler) {
                $rows[] = ['Configured handler', static::formatCell($action), static::formatCell($handler ?? 'Use WordPress template selection')];
            }
            foreach ($templates['registered_routes'] as $template => $handler) {
                $rows[] = ['Registered route', static::formatCell($template), static::formatCell($handler)];
            }
            $summary = match ($templates['status']) {
                'none' => 'No TypeRocket template overrides recorded.',
                'route_configured', 'file_and_route_configured' => 'Routing is configured. This resource has no registered template routes in this request.',
                default => '',
            };
            $output->writeln('');
            static::writeTable($output, 'TypeRocket template overrides', ['Type', 'Template or action', 'File or handler'], $rows, $summary);
        }
    }

    /**
     * Display a registration overview without resolving individual bindings.
     * @param OutputInterface $output Output stream.
     * @param string $format Table or JSON.
     * @param string $title Table heading.
     * @param array $registrations Registration records in display order.
     * @param list<string>|array<string, int> $columns Column headings.
     * @param string|null $summary Summary shown below the table.
     * @return void
     */
    public static function writeOverview(OutputInterface $output, string $format, string $title, array $registrations, array $columns, ?string $summary = null): void
    {
        if ($format === 'json') {
            $output->writeln(wp_json_encode($registrations, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), OutputInterface::OUTPUT_RAW);
            return;
        }

        $headers = array_is_list($columns) ? $columns : array_keys($columns);
        $values = array_map(static function (array $registration): array {
            if (isset($registration['registered_by'])) {
                $registration['registered_by'] = static::registrantLabel($registration['registered_by']);
            }
            if (isset($registration['typerocket_registration'])) {
                $registration['typerocket_registration'] = ucfirst(str_replace('_', ' ', $registration['typerocket_registration']));
            }
            if (isset($registration['template_overrides'])) {
                $registration['template_overrides'] = match ($registration['template_overrides']) {
                    'file_and_route' => 'File + route',
                    'file_and_route_configured' => 'File + configured route',
                    default => ucfirst(str_replace('_', ' ', $registration['template_overrides'])),
                };
            }
            $row = array_values($registration);
            if (is_string($row[1])) {
                $row[1] = trim(preg_replace('/\s+/', ' ', $row[1]));
            }
            return $row;
        }, $registrations);
        $rows = array_map(static fn(array $row): array => array_map(
            static fn(mixed $value): string => $value === true ? '<fg=green>Yes</>' : static::formatCell($value),
            $row
        ), $values);
        $widths = static::tableWidths($output, $headers, $rows);

        if ($widths) {
            foreach ($values as $index => $row) {
                if (is_string($row[1])) {
                    $rows[$index][1] = static::formatCell(static::singleLineLabel($row[1], $widths[1]));
                }
            }
        }
        $summary ??= sprintf('Registrations shown: %d', count($registrations));
        static::writeTable($output, $title, $headers, $rows, $summary, $widths);
    }

    /**
     * Size columns to their contents, keeping the first column intact on narrow terminals.
     * @param OutputInterface $output Output stream.
     * @param string[] $headers Column headings.
     * @param array $rows Formatted table rows.
     * @return int[] Maximum column widths, or an empty array for Symfony's natural widths.
     */
    private static function tableWidths(OutputInterface $output, array $headers, array $rows): array
    {
        // Piped output, such as docker compose exec -T, cannot see the caller's terminal width.
        if (!WordPressReport::hasTerminalWidth()) {
            return [];
        }

        $headingWidths = array_map([Helper::class, 'width'], $headers);
        $widths = $headingWidths;
        foreach ($rows as $row) {
            foreach ($row as $column => $cell) {
                $widths[$column] = max($widths[$column], Helper::width(Helper::removeDecoration($output->getFormatter(), $cell)));
            }
        }

        $overflow = max(0, array_sum($widths) + count($widths) * 3 + 1 - (new Terminal())->getWidth());
        // Save the second column until last and leave keys or field names intact.
        $flexibleColumns = [...array_slice(array_keys($widths), 2), 1];
        foreach ([$headingWidths, array_fill(0, count($widths), 3)] as $minimums) {
            foreach ($flexibleColumns as $column) {
                $reduction = min($overflow, max(0, $widths[$column] - $minimums[$column]));
                $widths[$column] -= $reduction;
                $overflow -= $reduction;
            }
        }

        return $widths;
    }

    /**
     * Fit a display label to one terminal line without splitting a grapheme.
     * @param string $label The registered label or title.
     * @param int $width The available terminal columns.
     * @return string
     */
    private static function singleLineLabel(string $label, int $width): string
    {
        $text = new UnicodeString(mb_scrub($label, 'UTF-8'));
        if ($text->width() > $width) {
            $text = $text->truncate($width, '…');
            while ($text->width() > $width) {
                $text = $text->truncate($text->length() - 1, '…');
            }
        }

        return (string) $text;
    }

    /**
     * Format a registration value for a terminal table.
     * @param mixed $value The stored registration value.
     * @return string
     */
    private static function formatCell(mixed $value): string
    {
        $display = match (true) {
            is_bool($value) => $value ? 'Yes' : 'No',
            is_array($value) => $value ? implode(', ', $value) : '—',
            default => $value ?? '—',
        };

        return OutputFormatter::escape((string) $display);
    }

    /**
     * Render one inspection table and its summary.
     * @param OutputInterface $output Output stream.
     * @param string $title Table heading.
     * @param array $headers Column headings.
     * @param array $rows Formatted rows.
     * @param string $summary Summary shown below the table.
     * @param int[]|null $widths Maximum widths for each column.
     * @return void
     */
    private static function writeTable(OutputInterface $output, string $title, array $headers, array $rows, string $summary, ?array $widths = null): void
    {
        $widths ??= static::tableWidths($output, $headers, $rows);
        $output->writeln('<info>' . OutputFormatter::escape($title) . '</info>');
        $table = (new Table($output))
            ->setStyle('box')
            ->setHeaders($headers)
            ->setRows($rows);
        foreach ($widths as $column => $width) {
            $table->setColumnMaxWidth($column, $width);
        }
        $table->render();

        if ($summary !== '') {
            $width = WordPressReport::hasTerminalWidth() ? (new Terminal())->getWidth() : 0;
            $output->writeln($width > 0 ? wordwrap($summary, $width) : $summary, OutputInterface::OUTPUT_RAW);
        }
    }
}
