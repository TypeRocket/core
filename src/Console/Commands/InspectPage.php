<?php

namespace TypeRocket\Console\Commands;

use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;
use TypeRocket\Console\InspectionReport;
use TypeRocket\Console\WordPressReport;

class InspectPage extends WordPressReport
{
    protected $command = [
        'inspect:page',
        'Show an individual WordPress page and its assigned template.',
        'Use a numeric page ID or a path such as about/team.',
    ];

    protected array $target = ['page', 'The page ID or path.'];

    /** @inheritDoc */
    protected function writeReport(OutputInterface $output, string $format, ?string $target): void
    {
        $target = (string) $target;
        $page = ctype_digit($target)
            ? ((int) $target > 0 ? get_post((int) $target) : null)
            : get_page_by_path($target, OBJECT, ['page']);

        if (!$page || $page->post_type !== 'page') {
            throw new RuntimeException(sprintf('WordPress page "%s" was not found on this site.', $target));
        }

        InspectionReport::write($output, $format, 'WordPress page', [
            'registration' => [
                'id' => $page->ID,
                'title' => $page->post_title,
                'path' => get_page_uri($page),
                'status' => $page->post_status,
                'parent_id' => $page->post_parent ?: null,
                'assigned_template' => get_page_template_slug($page) ?: null,
            ],
        ], ['Page detail', 'Stored information'], sprintf(
            'Page #%d · Status: %s · %s',
            $page->ID,
            $page->post_status,
            $page->post_parent ? 'Child page' : 'Top-level page'
        ));
    }
}
