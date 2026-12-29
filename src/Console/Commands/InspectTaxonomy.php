<?php

namespace TypeRocket\Console\Commands;

use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;
use TypeRocket\Console\InspectionReport;
use TypeRocket\Console\WordPressReport;
use TypeRocket\Register\Registry;

class InspectTaxonomy extends WordPressReport
{
    protected $command = [
        'inspect:taxonomy',
        'List registered WordPress taxonomies or inspect a single taxonomy.',
        'Omit the taxonomy key for an overview. Pass a key to see its registration and TypeRocket bindings.',
    ];

    protected array $target = ['taxonomy', 'The registered taxonomy key.'];
    protected bool $targetOptional = true;

    /** @inheritDoc */
    protected function writeReport(OutputInterface $output, string $format, ?string $target): void
    {
        if ($target === null) {
            $this->writeOverview($output, $format);
            return;
        }

        $taxonomy = get_taxonomy($target);
        if (!$taxonomy) {
            throw new RuntimeException(sprintf('Taxonomy "%s" is not registered on this site.', $target));
        }

        $resource = Registry::getTaxonomyResource($taxonomy->name) ?? [];
        [$model, $modelSource] = InspectionReport::resourceModel($resource);

        InspectionReport::write($output, $format, 'Taxonomy registration', [
            'registration' => [
                'taxonomy' => $taxonomy->name,
                'label' => $taxonomy->label,
                'registered_by' => InspectionReport::resourceRegistrant($taxonomy),
                'built_in' => (bool) $taxonomy->_builtin,
                'public' => (bool) $taxonomy->public,
                'publicly_queryable' => (bool) $taxonomy->publicly_queryable,
                'show_ui' => (bool) $taxonomy->show_ui,
                'hierarchical' => (bool) $taxonomy->hierarchical,
                'post_types' => $taxonomy->object_type,
                'rewrite_slug' => $taxonomy->rewrite['slug'] ?? null,
                'show_in_rest' => (bool) $taxonomy->show_in_rest,
                'rest_namespace' => $taxonomy->show_in_rest ? ($taxonomy->rest_namespace ?: 'wp/v2') : null,
                'rest_base' => $taxonomy->show_in_rest ? ($taxonomy->rest_base ?: $taxonomy->name) : null,
            ],
            'typerocket' => [
                'registration' => InspectionReport::resourceRegistration($taxonomy, $resource),
                'resource' => $resource['singular'] ?? null,
                'model' => InspectionReport::describeBinding($model, $modelSource),
                'controller' => InspectionReport::describeBinding($resource['controller'] ?? null, 'registry'),
            ],
            'template_overrides' => InspectionReport::resourceTemplates($resource),
        ], ['Taxonomy setting', 'Registered configuration'], sprintf(
            '%s (%s) · Attached post types: %d',
            $taxonomy->label,
            $taxonomy->name,
            count($taxonomy->object_type)
        ));
    }

    /**
     * List all taxonomies registered in the current WordPress request.
     * @param OutputInterface $output Output stream.
     * @param string $format Table or JSON.
     * @return void
     */
    protected function writeOverview(OutputInterface $output, string $format): void
    {
        $taxonomies = get_taxonomies([], 'objects');
        ksort($taxonomies, SORT_STRING);
        $registrations = [];
        foreach ($taxonomies as $taxonomy) {
            $resource = Registry::getTaxonomyResource($taxonomy->name) ?? [];
            [$model] = InspectionReport::resourceModel($resource);
            $registrations[] = [
                'taxonomy' => $taxonomy->name,
                'label' => $taxonomy->label,
                'registered_by' => InspectionReport::resourceRegistrant($taxonomy),
                'post_types' => $taxonomy->object_type,
                'show_in_rest' => (bool) $taxonomy->show_in_rest,
                'has_model' => InspectionReport::hasClassBinding($model),
                'has_controller' => InspectionReport::hasClassBinding($resource['controller'] ?? null),
                'typerocket_registration' => InspectionReport::resourceRegistration($taxonomy, $resource),
                'template_overrides' => InspectionReport::resourceTemplates($resource)['status'],
            ];
        }

        InspectionReport::writeOverview($output, $format, 'Registered WordPress taxonomies', $registrations, [
            'Taxonomy key', 'Label', 'Registered by', 'Attached post types', 'REST', 'Model', 'Controller', 'TypeRocket', 'Templates',
        ]);
    }
}
