<?php

namespace Nwidart\Modules\Commands\Actions;

use Illuminate\Support\Sleep;
use Nwidart\Modules\Commands\BaseCommand;
use Nwidart\Modules\Module;
use Nwidart\Modules\Support\ModuleQueue;
use Symfony\Component\Console\Input\InputOption;

class DisableCommand extends BaseCommand
{
    /**
     * The console command name.
     *
     * @var string
     */
    protected $name = 'module:disable';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Disable an array of modules.';

    /**
     * The disabled modules in Rust or Go, for --wait.
     *
     * @var array<int, Module>
     */
    private array $stopped = [];

    #[\Override]
    public function executeAction($name): void
    {
        $module = $this->getModuleModel($name);

        $status = $module->isDisabled()
            ? '<fg=red;options=bold>Disabled</>'
            : '<fg=green;options=bold>Enabled</>';

        $this->components->task("Disabling <fg=cyan;options=bold>{$module->getName()}</> Module, old status: $status", function () use ($module) {
            $module->disable();
        });

        if ($module->isPhp()) {
            return;
        }

        $this->stopped[] = $module;

        // The module is disabled either way: only its waiting jobs would still run.
        if (! ModuleQueue::pause($module, true, $this->output)) {
            $this->components->warn('The queue ['.ModuleQueue::name($module)."] of module [{$module->getName()}] could not be paused, so workers still take its jobs.");
            $this->markAsFailed();
        }
    }

    #[\Override]
    protected function executeModules(): void
    {
        parent::executeModules();

        if ($this->option('wait') && $this->stopped !== []) {
            $this->wait();
        }
    }

    /**
     * Wait until the requests and jobs of the disabled modules have finished.
     */
    private function wait(): void
    {
        // Counted in the seconds slept, so a faked Sleep in tests ends too.
        $left = max(0, (int) $this->option('timeout'));

        // A request forwarded before the module was disabled ends within its companion's timeout.
        $requests = max(array_map(fn (Module $module) => (int) config("modules.companions.{$module->getLanguage()}.timeout", 60), $this->stopped));
        $this->components->info("Waiting {$requests} seconds for requests that were already running.");
        Sleep::for(min($requests, $left))->seconds();
        $left -= min($requests, $left);

        $modules = $this->stopped;

        while (true) {
            $running = [];

            foreach ($modules as $module) {
                $count = ModuleQueue::running($module);

                if ($count === null) {
                    $this->components->warn('The queue connection ['.config('queue.default')."] cannot tell which jobs are running, so this does not wait for the jobs of module [{$module->getName()}].");
                } elseif ($count > 0) {
                    $running[$module->getName()] = $count;
                }
            }

            $modules = array_values(array_filter($modules, fn (Module $module) => isset($running[$module->getName()])));

            if ($running === []) {
                $this->components->info('The disabled modules have finished their work.');

                return;
            }

            if ($left <= 0) {
                foreach ($running as $name => $count) {
                    $this->components->error("Module [{$name}] still runs {$count} ".($count === 1 ? 'job' : 'jobs').' after '.$this->option('timeout').' seconds.');
                }
                $this->markAsFailed();

                return;
            }

            Sleep::for(1)->second();
            $left--;
        }
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    #[\Override]
    protected function getOptions(): array
    {
        return [
            ['wait', null, InputOption::VALUE_NONE, 'Wait until the requests and queued jobs of disabled Rust and Go modules have finished.'],
            ['timeout', null, InputOption::VALUE_REQUIRED, 'The most seconds to wait.', 600],
        ];
    }

    #[\Override]
    public function getInfo(): ?string
    {
        return 'Disabling module ...';
    }
}
