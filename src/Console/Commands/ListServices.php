<?php

namespace TypeRocket\Console\Commands;

use Symfony\Component\Console\Output\OutputInterface;
use TypeRocket\Console\InspectionReport;
use TypeRocket\Console\WordPressReport;
use TypeRocket\Core\System;

class ListServices extends WordPressReport
{
    protected $command = [
        'service:list',
        'List the TypeRocket services loaded by WordPress.',
        'Shows the services recorded by TypeRocket after its configuration filters run.',
    ];

    /** @inheritDoc */
    protected function writeReport(OutputInterface $output, string $format, ?string $target): void
    {
        $services = [];
        foreach (System::getFromContainer()?->getLoadedServices() ?? [] as $class) {
            $services[] = [
                'class' => $class,
                'alias' => $class::ALIAS,
                'file' => InspectionReport::describeBinding($class, 'service registration')['file'] ?? null,
            ];
        }

        InspectionReport::writeOverview($output, $format, 'Loaded TypeRocket services', $services, [
            'Service class', 'Container alias', 'Source file',
        ], sprintf('Services loaded: %d', count($services)));
    }
}
