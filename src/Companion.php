<?php

namespace Nwidart\Modules;

use Nwidart\Modules\Exceptions\CompanionNotConfigured;
use Nwidart\Modules\Support\DatabaseUrl;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

/**
 * The app that runs the modules written in one other language.
 */
class Companion
{
    /**
     * The only variables a companion takes over from this app. Rust and Go reject values that a PHP
     * app may have, such as LOG_CHANNEL=stack, so everything else comes from of().
     */
    private const KEEP = ['PATH', 'HOME', 'TMPDIR'];

    /**
     * @param  array<int, string>  $command
     * @param  array<string, scalar|null>  $environment
     */
    private function __construct(private array $command, private ?string $path, private array $environment) {}

    /**
     * Get the companion that runs a module.
     */
    public static function of(Module $module): self
    {
        $language = $module->getLanguage();
        $config = config("modules.companions.{$language}");

        if (! is_array($config) || empty($config['command'])) {
            throw CompanionNotConfigured::for($module->getName(), $language);
        }

        $path = $config['path'] ?? null;

        if ($path !== null && ! is_dir($path)) {
            throw CompanionNotConfigured::folder($path, $language);
        }

        $environment = ($config['environment'] ?? []) + [
            'APP_ENV' => app()->environment(),
            'APP_KEY' => config('app.key'),
            'APP_NAME' => config('app.name'),
        ];

        if (! array_key_exists('DATABASE_URL', $environment)) {
            $environment['DATABASE_URL'] = DatabaseUrl::from(config('database.connections.'.config('database.default')) ?? [], $language);
        }

        return new self(array_values((array) $config['command']), $path, $environment);
    }

    /**
     * Run a command in the companion and return its exit code. In a terminal, it can ask questions itself.
     *
     * @param  array<int, string>  $arguments
     */
    public function run(array $arguments, InputInterface $input, OutputInterface $output): int
    {
        if (! $input->isInteractive()) {
            $arguments[] = '--no-interaction';
        }

        $process = new Process([...$this->command, ...$arguments], $this->path, $this->environment(), timeout: null);

        if ($input->isInteractive() && Process::isTtySupported() && stream_isatty(STDIN) && stream_isatty(STDOUT)) {
            $process->setTty(true);
        }

        return $process->run(fn (string $type, string $text) => $output->write($text, options: OutputInterface::OUTPUT_RAW));
    }

    /**
     * @return array<string, string|false>
     */
    private function environment(): array
    {
        // False takes a variable away. Symfony passes on both the real environment and $_ENV.
        $environment = array_fill_keys(array_map(strval(...), array_keys(getenv() + $_ENV)), false);

        foreach (self::KEEP as $name) {
            if (($value = getenv($name)) !== false) {
                $environment[$name] = $value;
            }
        }

        foreach ($this->environment as $name => $value) {
            if ($value !== null) {
                $environment[$name] = is_bool($value) ? var_export($value, true) : (string) $value;
            }
        }

        return $environment;
    }
}
