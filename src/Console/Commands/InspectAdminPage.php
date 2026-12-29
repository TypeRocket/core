<?php

namespace TypeRocket\Console\Commands;

use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;
use TypeRocket\Console\InspectionReport;
use TypeRocket\Console\WordPressReport;
use TypeRocket\Register\Page;
use TypeRocket\Register\Registry;

class InspectAdminPage extends WordPressReport
{
    protected $command = [
        'inspect:admin-page',
        'List TypeRocket admin pages or inspect a single page.',
        'Omit the menu slug for an overview. Pass a slug to inspect its registry entry without opening the page.',
    ];

    protected array $target = ['slug', 'The TypeRocket admin page menu slug.'];
    protected bool $targetOptional = true;

    /** @inheritDoc */
    protected function writeReport(OutputInterface $output, string $format, ?string $target): void
    {
        $pages = array_filter(Registry::$collection, static fn($item): bool => $item instanceof Page);
        if ($target === null) {
            $this->writeOverview($output, $format, $pages);
            return;
        }

        $pages = array_filter($pages, static fn(Page $page): bool => $page->getSlug() === $target);
        if (count($pages) !== 1) {
            throw new RuntimeException($pages
                ? sprintf('Multiple TypeRocket admin pages use the slug "%s".', $target)
                : sprintf('TypeRocket admin page "%s" was not found in the registry.', $target));
        }

        $page = reset($pages);
        $handler = $page->getHandler();

        InspectionReport::write($output, $format, 'TypeRocket admin page', [
            'registration' => [
                'slug' => $page->getSlug(),
                'title' => $page->getTitle(),
                'capability' => $page->getCapability(),
                'parent_slug' => $page->getParent()?->getSlug(),
                'action' => $page->getAction(),
                'handler' => InspectionReport::handlerLabel($handler),
            ],
            'typerocket' => [
                'controller' => InspectionReport::describeBinding($this->getControllerClass($handler), 'admin page registration'),
            ],
            'method_mappings' => $this->getMethodMappings($page),
        ], ['Admin page setting', 'Registered configuration'], sprintf(
            '%s · Required capability: %s',
            $page->getTitle(),
            $page->getCapability()
        ));
    }

    /**
     * List the admin pages declared in the TypeRocket registry.
     * @param OutputInterface $output Output stream.
     * @param string $format Table or JSON.
     * @param Page[] $pages Registered TypeRocket pages.
     * @return void
     */
    protected function writeOverview(OutputInterface $output, string $format, array $pages): void
    {
        $registrations = [];
        foreach ($pages as $page) {
            $handler = $page->getHandler();
            $registrations[] = [
                'slug' => $page->getSlug(),
                'title' => $page->getTitle(),
                'capability' => $page->getCapability(),
                'parent_slug' => $page->getParent()?->getSlug(),
                'has_model' => $handler && $page->getResourceModelClass() !== null,
                'has_controller' => InspectionReport::hasClassBinding($this->getControllerClass($handler))
                    && (!is_string($handler) || !function_exists($handler)),
                'mapped_methods' => array_keys($page->getActionMap()),
            ];
        }
        usort($registrations, static fn(array $first, array $second): int => strcmp($first['slug'], $second['slug']));

        InspectionReport::writeOverview($output, $format, 'Registered TypeRocket admin pages', $registrations, [
            'Menu slug', 'Title', 'Capability', 'Parent slug', 'Model', 'Controller', 'Mapped methods',
        ]);
    }

    /**
     * Describe the configured actions and the handlers the page selects for each method.
     * @param Page $page The registered admin page.
     * @return array
     */
    protected function getMethodMappings(Page $page): array
    {
        $handler = $page->getHandler();
        $fixedHandler = is_array($handler) || is_callable($handler);
        $default = $page->getAction();
        $target = static fn($action): ?string => InspectionReport::handlerLabel($fixedHandler ? $handler : [$handler, $action]);
        $methods = [];
        foreach ($page->getActionMap() as $method => $action) {
            $methods[$method] = ['action' => is_string($action) ? $action : null, 'handler' => $target($action ?? $default)];
        }

        return [
            'methods' => $methods,
            'default' => ['action' => $default, 'handler' => $target($default)],
        ];
    }

    /**
     * Read the class from a page handler without invoking it.
     * @param mixed $handler The registered page handler.
     * @return string|null
     */
    protected function getControllerClass(mixed $handler): ?string
    {
        $controller = is_array($handler) ? ($handler[0] ?? null) : $handler;
        if (is_object($controller) && !($controller instanceof \Closure)) {
            return $controller::class;
        }

        return is_string($controller) ? $controller : null;
    }
}
