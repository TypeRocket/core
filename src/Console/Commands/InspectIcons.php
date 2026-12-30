<?php

namespace TypeRocket\Console\Commands;

use Symfony\Component\Console\Output\OutputInterface;
use TypeRocket\Console\IconKeywords;
use TypeRocket\Console\InspectionReport;
use TypeRocket\Console\WordPressReport;
use TypeRocket\Elements\Dashicons;
use TypeRocket\Elements\RegisteredIcons;
use WP_Icons_Registry;

class InspectIcons extends WordPressReport
{
    protected $command = [
        'inspect:icons',
        'Inspect WordPress icons or search by keyword.',
        'Lists the full Dev Tools catalog for this WordPress request, including Dashicons and SVGs registered by WordPress, plugins, or themes. The Post type picker column marks the choices offered by the TypeRocket post type icon picker. Search by icon name, label, collection, or keywords. Quote a search with multiple words.',
    ];

    protected array $target = ['search', 'An icon name or keywords (such as "library" or "map pin").'];
    protected bool $targetOptional = true;

    /** @inheritDoc */
    protected function writeReport(OutputInterface $output, string $format, ?string $target): void
    {
        $icons = $this->getIcons();
        $search = trim($target ?? '');
        if ($search !== '') {
            $name = strtolower($search);
            if (isset($icons[$name])) {
                $icons = [$name => $icons[$name]];
            } else {
                $terms = preg_split('/[\s\/_-]+/u', $search, -1, PREG_SPLIT_NO_EMPTY) ?: [$search];
                $icons = array_filter($icons, fn (array $icon): bool => $this->matchesSearch($icon, $terms));
            }
        }

        InspectionReport::writeOverview($output, $format, 'WordPress icons', array_values($icons), [
            'Icon name', 'Label', 'Collection', 'Post type picker', 'Keywords',
        ], sprintf('Icons shown: %d', count($icons)));
    }

    /**
     * Combine the Dev Tools catalog with compatibility and search metadata.
     * @return array<string, array{name: string, label: string, collection: string, post_type_picker: bool, keywords: list<string>}>
     */
    protected function getIcons(): array
    {
        $registeredIcons = RegisteredIcons::all();
        $registry = $registeredIcons ? WP_Icons_Registry::get_instance() : null;
        $hasDashiconReplacements = $registry && method_exists($registry, 'get_admin_icon_name_for_dashicon');
        $icons = [];
        foreach (Dashicons::new()->iconNames() as $name) {
            $keywords = IconKeywords::forIcon($name);
            if ($hasDashiconReplacements) {
                $replacement = $registry->get_admin_icon_name_for_dashicon($name);
                if ($replacement !== null) {
                    $keywords = array_merge($keywords, $registry->get_registered_icon($replacement)['keywords'] ?? []);
                }
            }

            $icons[$name] = [
                'name' => $name,
                'label' => ucwords(str_replace('-', ' ', substr($name, strlen('dashicons-')))),
                'collection' => 'Dashicons',
                'post_type_picker' => true,
                'keywords' => array_values(array_unique($keywords)),
            ];
        }

        foreach ($registeredIcons as $name => $icon) {
            $registered = $registry->get_registered_icon($name);
            $icons[$name] = [
                'name' => $name,
                'label' => $icon['label'],
                'collection' => $icon['source'],
                'post_type_picker' => RegisteredIcons::isMenuIcon($name),
                'keywords' => array_values(array_unique(array_merge($registered['keywords'] ?? [], IconKeywords::forIcon($name)))),
            ];
        }

        ksort($icons, SORT_STRING);

        return $icons;
    }

    /**
     * Match every search word across the icon's ID, metadata, and indexed keywords.
     * @param array{name: string, label: string, collection: string, post_type_picker: bool, keywords: list<string>} $icon
     * @param list<string> $terms
     * @return bool
     */
    protected function matchesSearch(array $icon, array $terms): bool
    {
        $text = implode(' ', [$icon['name'], $icon['label'], $icon['collection'], ...$icon['keywords']]);
        foreach ($terms as $term) {
            if (mb_stripos($text, $term, 0, 'UTF-8') === false) {
                return false;
            }
        }

        return true;
    }
}
