<?php

namespace Nwidart\Modules\Commands;

use Illuminate\Console\Command;
use Nwidart\Modules\Companion;
use Nwidart\Modules\Contracts\RepositoryInterface;
use Nwidart\Modules\Exceptions\CompanionNotConfigured;
use Nwidart\Modules\Module;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

/**
 * Runs the companions until one of them stops. A process manager can then start the command again.
 */
class ServeCommand extends Command
{
    protected $name = 'module:serve';

    protected $description = 'Run the companions that answer web requests for modules in Rust and Go.';

    private bool $stopping = false;

    public function handle(RepositoryInterface $modules): int
    {
        $languages = $this->argument('language') ?: collect($modules->all())
            ->map(fn (Module $module) => $module->getLanguage())
            ->reject(fn (string $language) => $language === 'php')
            ->unique()->sort()->values()->all();

        if ($languages === []) {
            $this->components->error('There are no modules in another language. [php artisan module:make <name> --lang=rust] makes one.');

            return self::FAILURE;
        }

        $this->trap(fn () => [SIGINT, SIGTERM], function () {
            $this->stopping = true;
        });

        $processes = [];

        try {
            foreach ($languages as $language) {
                $companion = Companion::for($language);

                if ($companion->build($this->output) !== self::SUCCESS) {
                    $this->components->error("The {$language} companion could not be built.");

                    return self::FAILURE;
                }

                $processes[$language] = $companion->process(['serve']);
            }

            foreach ($processes as $language => $process) {
                $this->components->info("Starting the {$language} companion on port ".Companion::port($language).'.');
                $process->start(fn (string $type, string $text) => $this->output->write($text, options: OutputInterface::OUTPUT_RAW));
            }

            return $this->wait($processes);
        } catch (CompanionNotConfigured $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        } finally {
            $this->stop($processes);
        }
    }

    /**
     * @param  array<string, Process>  $processes
     */
    private function wait(array $processes): int
    {
        while (! $this->stopping) {
            foreach ($processes as $language => $process) {
                if (! $process->isRunning()) {
                    $this->components->error("The {$language} companion stopped with exit code {$process->getExitCode()}.");

                    return self::FAILURE;
                }
            }

            usleep(100_000);
        }

        return self::SUCCESS;
    }

    /**
     * Ask every companion to stop before waiting for any, so that they finish their requests at the same time.
     *
     * @param  array<string, Process>  $processes
     */
    private function stop(array $processes): void
    {
        $running = array_filter($processes, fn (Process $process) => $process->isRunning());

        foreach ($running as $process) {
            $process->signal(SIGTERM);
        }

        $deadline = microtime(true) + 35; // Rust and Go give a request 30 seconds.

        foreach ($running as $process) {
            while ($process->isRunning() && microtime(true) < $deadline) {
                usleep(20_000);
            }

            $process->stop(0);
        }
    }

    #[\Override]
    protected function getArguments(): array
    {
        return [
            ['language', InputArgument::IS_ARRAY, 'The companions to run: rust, go or both (default: those that have modules).'],
        ];
    }
}
