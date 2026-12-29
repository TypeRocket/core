<?php

namespace TypeRocket\Console\Commands;

use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Terminal;
use TypeRocket\Console\InspectionReport;
use TypeRocket\Console\WordPressReport;
use TypeRocket\Http\RouteCollection;

class ListRoutes extends WordPressReport
{
    protected $command = [
        'route:list',
        'List the registered TypeRocket HTTP routes.',
        'Lists the HTTP route collection loaded in this CLI request with registered handlers.',
    ];

    /** @inheritDoc */
    protected function writeReport(OutputInterface $output, string $format, ?string $target): void
    {
        $routes = [];
        foreach (RouteCollection::getFromContainer()?->routes ?? [] as $route) {
            $routes[] = [
                'name' => $route->registeredNamedRoute ? $route->name : null,
                'methods' => $route->methods ?? [],
                'match' => $route->match['regex'] ?? null,
                'pattern' => $route->pattern,
                'parameters' => $route->match['args'] ?? [],
                'handler' => InspectionReport::handlerLabel($route->do),
            ];
        }

        if ($format === 'json') {
            $output->writeln(wp_json_encode($routes, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), OutputInterface::OUTPUT_RAW);
            return;
        }

        if (!$routes) {
            $output->writeln('No TypeRocket HTTP routes are registered in this CLI request.');
            return;
        }

        $rows = [];
        foreach ($routes as $route) {
            $rows[] = array_map([OutputFormatter::class, 'escape'], [
                implode(', ', $route['methods']), $route['match'] ?? '—', $route['name'] ?? '—', $route['handler'] ?? '—',
            ]);
        }

        $width = max(20, intdiv((new Terminal())->getWidth(), 4));
        (new Table($output))
            ->setStyle('box')
            ->setHeaderTitle('TypeRocket HTTP routes')
            ->setHeaders(['HTTP methods', 'URL match pattern', 'Route name', 'Registered handler'])
            ->setColumnMaxWidth(1, $width)
            ->setColumnMaxWidth(2, $width)
            ->setColumnMaxWidth(3, $width)
            ->setRows($rows)
            ->render();
        $named = count(array_filter($routes, static fn(array $route): bool => $route['name'] !== null));
        $output->writeln(sprintf('Routes loaded in this CLI request: %d · Named routes: %d', count($routes), $named));
    }
}
