<?php

namespace TypeRocket\Console\Commands;

use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;
use TypeRocket\Console\InspectionReport;
use TypeRocket\Console\WordPressReport;
use TypeRocket\Register\Registry;
use WP_Post_Type;

class InspectPostType extends WordPressReport
{
    protected $command = [
        'inspect:post-type',
        'List registered WordPress post types or inspect a single post type.',
        'Omit the post type key for an overview. Pass a key to see its registration and TypeRocket bindings.',
    ];

    protected array $target = ['post-type', 'The registered post type key.'];
    protected bool $targetOptional = true;

    /**
     * @inheritDoc
     */
    protected function writeReport(OutputInterface $output, string $format, ?string $target): void
    {
        if ($target === null) {
            $this->writeOverview($output, $format);
            return;
        }

        $postType = get_post_type_object($target);
        if (!$postType) {
            throw new RuntimeException(sprintf('Post type "%s" is not registered on this site.', $target));
        }

        $report = $this->getReport($postType);
        $summary = sprintf(
            '%s (%s) · Editor features: %d · Taxonomies: %d',
            $postType->label,
            $postType->name,
            count($report['registration']['supports']),
            count($report['registration']['taxonomies'])
        );
        InspectionReport::write($output, $format, 'Post type registration', $report, ['Post type setting', 'Registered configuration'], $summary);
    }

    /**
     * List all post types registered in the current WordPress request.
     * @param OutputInterface $output Output stream.
     * @param string $format Table or JSON.
     * @return void
     */
    protected function writeOverview(OutputInterface $output, string $format): void
    {
        $postTypes = get_post_types([], 'objects');
        ksort($postTypes, SORT_STRING);
        $registrations = [];
        foreach ($postTypes as $postType) {
            $resource = Registry::getPostTypeResource($postType->name) ?? [];
            [$model] = InspectionReport::resourceModel($resource);
            $registrations[] = [
                'post_type' => $postType->name,
                'label' => $postType->label,
                'registered_by' => InspectionReport::resourceRegistrant($postType),
                'built_in' => (bool) $postType->_builtin,
                'public' => (bool) $postType->public,
                'show_in_rest' => (bool) $postType->show_in_rest,
                'has_model' => InspectionReport::hasClassBinding($model),
                'has_controller' => InspectionReport::hasClassBinding($resource['controller'] ?? null),
                'typerocket_registration' => InspectionReport::resourceRegistration($postType, $resource),
                'template_overrides' => InspectionReport::resourceTemplates($resource)['status'],
            ];
        }

        InspectionReport::writeOverview($output, $format, 'Registered WordPress post types', $registrations, [
            'Post type key', 'Label', 'Registered by', 'Built-in', 'Public', 'REST', 'Model', 'Controller', 'TypeRocket', 'Templates',
        ]);
    }

    /**
     * Read the active WordPress registration and any bindings recorded by TypeRocket.
     *
     * @param WP_Post_Type $postType The registered post type.
     * @return array
     */
    protected function getReport(WP_Post_Type $postType): array
    {
        $slug = $postType->name;
        $resource = Registry::getPostTypeResource($slug) ?? [];
        [$model, $modelSource] = InspectionReport::resourceModel($resource);

        return [
            'registration' => [
                'post_type' => $slug,
                'label' => $postType->label,
                'registered_by' => InspectionReport::resourceRegistrant($postType),
                'built_in' => (bool) $postType->_builtin,
                'public' => (bool) $postType->public,
                'publicly_queryable' => (bool) $postType->publicly_queryable,
                'show_ui' => (bool) $postType->show_ui,
                'hierarchical' => (bool) $postType->hierarchical,
                'has_archive' => $postType->has_archive,
                'rewrite_slug' => $postType->rewrite['slug'] ?? null,
                'supports' => array_keys(get_all_post_type_supports($slug)),
                'taxonomies' => get_object_taxonomies($slug),
                'show_in_rest' => (bool) $postType->show_in_rest,
                'rest_namespace' => $postType->show_in_rest ? ($postType->rest_namespace ?: 'wp/v2') : null,
                'rest_base' => $postType->show_in_rest ? ($postType->rest_base ?: $slug) : null,
            ],
            'typerocket' => [
                'registration' => InspectionReport::resourceRegistration($postType, $resource),
                'resource' => $resource['singular'] ?? null,
                'model' => InspectionReport::describeBinding($model, $modelSource),
                'controller' => InspectionReport::describeBinding($resource['controller'] ?? null, 'registry'),
            ],
            'template_overrides' => InspectionReport::resourceTemplates($resource),
        ];
    }
}
