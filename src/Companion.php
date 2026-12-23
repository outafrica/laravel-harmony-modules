<?php

namespace Nwidart\Modules;

use Illuminate\Support\Str;
use Nwidart\Modules\Activators\DatabaseActivator;
use Nwidart\Modules\Activators\FileActivator;
use Nwidart\Modules\Contracts\ActivatorInterface;
use Nwidart\Modules\Exceptions\CompanionNotConfigured;
use Nwidart\Modules\Generators\CompanionGenerator;
use Nwidart\Modules\Support\DatabaseUrl;
use Nwidart\Modules\Support\SharedLogin;
use Nwidart\Modules\Support\Versions;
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
     * app may have, such as LOG_CHANNEL=stack, so everything else comes from for().
     */
    private const KEEP = ['PATH', 'HOME', 'TMPDIR'];

    /**
     * @param  array<int, string>  $command
     * @param  array<int, string>  $build
     * @param  array<string, scalar|null>  $environment
     */
    private function __construct(private array $command, private array $build, private ?string $path, private array $environment) {}

    /**
     * Get the companion that runs the modules in a language.
     */
    public static function for(string $language): self
    {
        $config = config("modules.companions.{$language}");

        if (! is_array($config) || empty($config['command'])) {
            throw CompanionNotConfigured::for($language);
        }

        $path = $config['path'] ?? null;

        if ($path !== null && ! is_dir($path)) {
            throw CompanionNotConfigured::folder($path, $language);
        }

        if ($path !== null && ($lines = Versions::check($language, $path, app('modules'))) !== []) {
            throw CompanionNotConfigured::versions($language, $lines);
        }

        $environment = ($config['environment'] ?? []) + [
            'APP_ENV' => app()->environment(),
            'APP_DEBUG' => (bool) config('app.debug'),
            'APP_KEY' => config('app.key'),
            'APP_NAME' => config('app.name'),
            'APP_URL' => config('app.url'),
            'APP_PREVIOUS_KEYS' => implode(',', (array) config('app.previous_keys')) ?: null,
            'SERVER_HOST' => '127.0.0.1',
            'SERVER_PORT' => self::port($language),
            'MODULES_COMPANION_SECRET' => self::secret(),
        ];

        if (SharedLogin::isUsed()) {
            $manifest = $path.($language === 'rust' ? '/Cargo.toml' : '/go.mod');

            if ($path !== null && is_file($manifest) && preg_match(CompanionGenerator::LOGIN_LINE, (string) file_get_contents($manifest)) !== 1) {
                throw CompanionNotConfigured::loginNotConnected($language);
            }

            $environment += SharedLogin::environment($environment);
        } else {
            // Each language can only read its own session, so they must not share a cookie.
            $environment += ['SESSION_COOKIE' => Str::slug((string) config('app.name'), '_')."_{$language}_session"];
        }

        if (($statuses = self::statuses()) !== null) {
            $environment += ['MODULES_STATUSES' => $statuses];
        }

        if (! array_key_exists('DATABASE_URL', $environment)) {
            $environment['DATABASE_URL'] = DatabaseUrl::from(config('database.connections.'.config('database.default')) ?? [], $language);
        }

        return new self(array_values((array) $config['command']), array_values((array) ($config['build'] ?? [])), $path, $environment);
    }

    /**
     * Where the app keeps module statuses, for the modules.Enabled check of the Go and Rust packages:
     * "table:<name>" for the database activator on the default connection, "file:<path>" for the file
     * activator. Null for another activator, which a companion cannot read.
     */
    private static function statuses(): ?string
    {
        $activator = app(ActivatorInterface::class);

        if ($activator instanceof DatabaseActivator) {
            $connection = config('modules.activators.database.connection');

            return $connection === null || $connection === config('database.default') ? 'table:'.$activator->table() : null;
        }

        return $activator instanceof FileActivator ? 'file:'.$activator->getStatusesFilePath() : null;
    }

    /**
     * The port that a companion listens on, on this machine only.
     */
    public static function port(string $language): int
    {
        return (int) (config("modules.companions.{$language}.port") ?? ['rust' => 8701, 'go' => 8702][$language] ?? throw CompanionNotConfigured::for($language));
    }

    /**
     * What this app sends with every request, so that a companion answers nobody else. It follows from
     * the app's key, but does not give it away.
     */
    public static function secret(): string
    {
        return hash_hmac('sha256', 'laravel-harmony-modules companion', (string) config('app.key'));
    }

    /**
     * Run a command in the companion and return its exit code. In a terminal, it can ask questions itself.
     *
     * @param  array<int, string>  $arguments
     */
    public function run(array $arguments, InputInterface $input, OutputInterface $output): int
    {
        if (($status = $this->build($output)) !== 0) {
            return $status;
        }

        if (! $input->isInteractive()) {
            $arguments[] = '--no-interaction';
        }

        $process = $this->process($arguments);

        if ($input->isInteractive() && Process::isTtySupported() && stream_isatty(STDIN) && stream_isatty(STDOUT)) {
            $process->setTty(true);
        }

        return $process->run(fn (string $type, string $text) => $output->write($text, options: OutputInterface::OUTPUT_RAW));
    }

    /**
     * Compile the companion, when the config has a separate command for that.
     */
    public function build(OutputInterface $output): int
    {
        return $this->build === [] ? 0 : $this->start($this->build)
            ->run(fn (string $type, string $text) => $output->write($text, options: OutputInterface::OUTPUT_RAW));
    }

    /**
     * The process that runs a command in the companion.
     *
     * @param  array<int, string>  $arguments
     */
    public function process(array $arguments): Process
    {
        return $this->start([...$this->command, ...$arguments]);
    }

    /**
     * @param  array<int, string>  $command
     */
    private function start(array $command): Process
    {
        // On macOS, PHP reports an error for a path like ./companion although the program did start, and
        // Process then starts it again. A migration must not run twice, so always give the full path.
        if ($this->path !== null && str_contains($command[0], '/') && is_file($program = $this->path.'/'.$command[0])) {
            $command[0] = (string) realpath($program);
        }

        return new Process($command, $this->path, $this->environment(), timeout: null);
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
