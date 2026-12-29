<?php

namespace TypeRocket\Console\Commands;

use Symfony\Component\Console\Output\OutputInterface;
use TypeRocket\Console\InstallationInfo;
use TypeRocket\Console\WordPressReport;

class Info extends WordPressReport
{
    protected $command = [
        'inspect:site',
        'Show the TypeRocket installation loaded by WordPress.',
        'Use --format=json for a machine-readable report.',
    ];

    /**
     * @inheritDoc
     */
    protected function writeReport(OutputInterface $output, string $format, ?string $target): void
    {
        (new InstallationInfo())->write($output, $format);
    }
}
