<?php

namespace TypeRocket\Console;

use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;
use TypeRocket\Core\Config;

abstract class WordPressReport extends Command
{
    public const COMMANDS = [
        'inspect:site' => Commands\Info::class,
        'inspect:post-type' => Commands\InspectPostType::class,
        'inspect:taxonomy' => Commands\InspectTaxonomy::class,
        'inspect:page' => Commands\InspectPage::class,
        'inspect:admin-page' => Commands\InspectAdminPage::class,
        'inspect:icons' => Commands\InspectIcons::class,
        'route:list' => Commands\ListRoutes::class,
        'service:list' => Commands\ListServices::class,
        'extension:list' => Commands\ListExtensions::class,
    ];

    /** @var array{0: string, 1: string}|array{} */
    protected array $target = [];

    /** @var bool Whether omitting the target displays an overview. */
    protected bool $targetOptional = false;

    /** @var bool Whether Galaxy knows the terminal width before Symfony sets a fallback. */
    private bool $preserveTerminalWidth;

    /**
     * Record the caller's terminal context before Symfony starts the command.
     * @param string|null $name The command name.
     * @param callable|null $code An optional execution callback.
     */
    public function __construct(?string $name = null, ?callable $code = null)
    {
        $this->preserveTerminalWidth = static::hasTerminalWidth();
        parent::__construct($name, $code);
    }

    /**
     * Check whether the caller provided a width or attached a terminal.
     * @return bool
     */
    public static function hasTerminalWidth(): bool
    {
        return (int) getenv('COLUMNS') > 0
            || (defined('STDOUT') && stream_isatty(STDOUT))
            || (defined('STDIN') && stream_isatty(STDIN));
    }

    /** Register the Galaxy reports with WP-CLI when WordPress is loaded through it. */
    public static function registerWpCli(): void
    {
        if (!defined('WP_CLI') || !WP_CLI || !class_exists('WP_CLI', false)) {
            return;
        }

        foreach (static::COMMANDS as $name => $class) {
            $command = new $class();
            $verb = match ($name) {
                'route:list' => 'inspect routes',
                'service:list' => 'inspect services',
                'extension:list' => 'inspect extensions',
                default => str_replace(':', ' ', $name),
            };
            $target = '';
            if ($command->target) {
                $argument = '<' . $command->target[0] . '>';
                $target = ($command->targetOptional ? '[' . $argument . ']' : $argument) . ' ';
            }
            \WP_CLI::add_command('typerocket ' . $verb, static function (array $args, array $options) use ($command): void {
                try {
                    $color = \WP_CLI::get_config('color');
                    $output = new StreamOutput(STDOUT, OutputInterface::VERBOSITY_NORMAL, is_bool($color) ? $color : null);
                    $command->write($output, $options['format'] ?? 'table', $args[0] ?? null);
                } catch (InvalidArgumentException | RuntimeException $exception) {
                    \WP_CLI::error($exception->getMessage());
                }
            }, [
                'shortdesc' => $command->getDescription(),
                'longdesc' => $command->getHelp(),
                'synopsis' => $target . '[--format=<format>]',
            ]);
        }
    }

    /** Configure the shared format option and report target. */
    protected function config(): void
    {
        if ($this->target) {
            $this->addArgument($this->target[0], $this->targetOptional ? self::OPTIONAL : self::REQUIRED, $this->target[1]);
        }

        $this->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format (table or json)', 'table', ['table', 'json']);
    }

    /** Start a separate WordPress bootstrap so the active install applies its usual configuration. */
    protected function exec(): void
    {
        $root = Config::get('galaxy.wordpress');
        if (Config::get('galaxy.wordpress_load') === 'no' || !$root || !is_file($root . '/wp-load.php')) {
            throw new RuntimeException('This report requires WordPress. Check the WordPress path and loading settings in the Galaxy configuration.');
        }

        $target = $this->target ? ($this->getArgument($this->target[0]) ?? '') : '';
        $command = WordPressReportProcess::command($root, $this->getName(), $this->getOption('format'), $target, $this->output->isDecorated());
        $environment = null;
        if (!$this->preserveTerminalWidth) {
            // Do not pass Symfony's 80-column fallback off as the caller's terminal width.
            $environment = getenv();
            unset($environment['COLUMNS']);
        }
        $process = function_exists('proc_open') ? proc_open($command, [STDIN, ['pipe', 'w'], STDERR], $pipes, null, $environment) : false;

        if (!is_resource($process)) {
            throw new RuntimeException('Galaxy could not start the WordPress report process. Use WP-CLI if process creation is unavailable.');
        }

        $this->output->write(stream_get_contents($pipes[1]), false, OutputInterface::OUTPUT_RAW);
        fclose($pipes[1]);
        $this->success = proc_close($process);
    }

    /**
     * Run the Galaxy report against the WordPress site in the current process.
     *
     * @param OutputInterface $output Output stream.
     * @param string $format Requested output format.
     * @param string|null $target The requested slug, path, or ID.
     * @return void
     */
    public function write(OutputInterface $output, string $format, ?string $target = null): void
    {
        if (!in_array($format, ['table', 'json'], true)) {
            throw new InvalidArgumentException('Use table or json for --format.');
        }

        $this->writeReport($output, $format, $target === '' ? null : $target);
    }

    /**
     * Write the requested report using the currently loaded site.
     *
     * @param OutputInterface $output Output stream.
     * @param string $format Requested output format.
     * @param string|null $target The requested slug, path, or ID.
     * @return void
     */
    abstract protected function writeReport(OutputInterface $output, string $format, ?string $target): void;
}
