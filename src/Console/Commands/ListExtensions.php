<?php

namespace TypeRocket\Console\Commands;

use Symfony\Component\Console\Output\OutputInterface;
use TypeRocket\Console\InspectionReport;
use TypeRocket\Console\WordPressReport;
use TypeRocket\Core\System;

class ListExtensions extends WordPressReport
{
    protected $command = [
        'extension:list',
        'List the TypeRocket extensions loaded by WordPress.',
        'Shows the extensions recorded by TypeRocket after its configuration filters run.',
    ];

    /** @inheritDoc */
    protected function writeReport(OutputInterface $output, string $format, ?string $target): void
    {
        $extensions = [];
        foreach (System::getFromContainer()?->getLoadedExtensions() ?? [] as $class) {
            $class = ltrim($class, '\\');
            $extensions[] = [
                'class' => $class,
                'file' => InspectionReport::describeBinding($class, 'extension registration')['file'] ?? null,
            ];
        }

        InspectionReport::writeOverview($output, $format, 'Loaded TypeRocket extensions', $extensions, [
            'Extension class', 'Source file',
        ], sprintf('Extensions loaded: %d', count($extensions)));
    }
}
