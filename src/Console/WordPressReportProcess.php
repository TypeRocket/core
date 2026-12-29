<?php

namespace TypeRocket\Console;

use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Console\Output\StreamOutput;

class WordPressReportProcess
{
    /**
     * Build the child command without loading Galaxy's application in that process.
     *
     * @param string $root The WordPress root directory.
     * @param string $report A registered Galaxy report name.
     * @param string $format The output format.
     * @param string $target The report argument, if any.
     * @param bool|null $decorated Whether to render ANSI styles, or detect them from the stream.
     * @return string[]
     */
    public static function command(string $root, string $report, string $format, string $target, ?bool $decorated = null): array
    {
        // Keep wp-load.php in global scope, just as WordPress's entry points do.
        $bootstrap = <<<'PHP'
require $argv[1];
require $argv[2];
exit(\TypeRocket\Console\WordPressReportProcess::run($argv[3], $argv[4], $argv[5], isset($argv[6]) ? $argv[6] === '1' : null));
PHP;

        $command = [PHP_BINARY, '-r', $bootstrap, '--', __FILE__, $root . '/wp-load.php', $report, $format, $target];
        if ($decorated !== null) {
            $command[] = $decorated ? '1' : '0';
        }

        return $command;
    }

    /**
     * Dispatch a report using the TypeRocket installation WordPress loaded.
     *
     * @param string $report A registered Galaxy report name.
     * @param string $format The output format.
     * @param string $target The report argument, if any.
     * @param bool|null $decorated Whether to render ANSI styles, or detect them from the stream.
     * @return int The child process exit code.
     */
    public static function run(string $report, string $format, string $target, ?bool $decorated = null): int
    {
        $command = defined('TYPEROCKET_PATH') && class_exists(WordPressReport::class)
            ? WordPressReport::COMMANDS[$report] ?? null
            : null;

        if (!$command) {
            fwrite(STDERR, 'The configured WordPress site did not load a TypeRocket version with this report.' . PHP_EOL);
            return 1;
        }

        try {
            $output = new StreamOutput(STDOUT, StreamOutput::VERBOSITY_NORMAL, $decorated);
            (new $command())->write($output, $format, $target);
            return 0;
        } catch (InvalidArgumentException | RuntimeException $exception) {
            fwrite(STDERR, $exception->getMessage() . PHP_EOL);
            return 1;
        }
    }
}
