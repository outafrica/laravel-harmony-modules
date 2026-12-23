<?php

namespace Nwidart\Modules\Commands\Actions;

use Nwidart\Modules\Commands\BaseCommand;
use Nwidart\Modules\Support\ModuleQueue;

class EnableCommand extends BaseCommand
{
    /**
     * The console command name.
     *
     * @var string
     */
    protected $name = 'module:enable';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Enable the specified module.';

    /**
     * @param  string  $name
     */
    #[\Override]
    public function executeAction($name): void
    {
        $module = $this->getModuleModel($name);

        $status = $module->isDisabled()
            ? '<fg=red;options=bold>Disabled</>'
            : '<fg=green;options=bold>Enabled</>';

        $this->components->task("Enabling <fg=cyan;options=bold>{$module->getName()}</> Module, old status: $status", function () use ($module) {
            $module->enable();
        });

        if (! $module->isPhp() && ! ModuleQueue::pause($module, false, $this->output)) {
            $this->components->warn('The queue ['.ModuleQueue::name($module)."] of module [{$module->getName()}] could not be continued, so its waiting jobs stay until [php artisan module:exec {$module->getLanguage()} queue:continue ".ModuleQueue::name($module).'] runs.');
            $this->markAsFailed();
        }
    }

    #[\Override]
    public function getInfo(): ?string
    {
        return 'Enabling module ...';
    }
}
