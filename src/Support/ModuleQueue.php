<?php

namespace Nwidart\Modules\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Nwidart\Modules\Companion;
use Nwidart\Modules\Exceptions\CompanionNotConfigured;
use Nwidart\Modules\Module;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The queue of a module in Rust or Go, named after it in lower case. Disabling the module pauses
 * the queue in its companion, so workers finish the jobs they run and leave the rest waiting, and
 * enabling it continues the queue.
 */
final class ModuleQueue
{
    /**
     * The name of the module's queue.
     */
    public static function name(Module $module): string
    {
        return strtolower($module->getName());
    }

    /**
     * Pause or continue the module's queue in its companion. False, with the reason written, when
     * the companion could not.
     */
    public static function pause(Module $module, bool $paused, OutputInterface $output): bool
    {
        $input = new ArrayInput([]);
        $input->setInteractive(false);

        try {
            return Companion::for($module->getLanguage())->run([$paused ? 'queue:pause' : 'queue:continue', self::name($module)], $input, $output) === 0;
        } catch (CompanionNotConfigured $exception) {
            $output->writeln("<error>{$exception->getMessage()}</error>");

            return false;
        }
    }

    /**
     * How many jobs of the module's queue workers are running now, read from the app's default queue
     * connection. Null when its driver cannot tell.
     */
    public static function running(Module $module): ?int
    {
        $config = config('queue.connections.'.config('queue.default'));
        $config = is_array($config) ? $config : [];

        return match ($config['driver'] ?? null) {
            'database' => DB::connection($config['connection'] ?? null)->table($config['table'] ?? 'jobs')
                ->where('queue', self::name($module))->whereNotNull('reserved_at')->count(),
            'redis' => (int) Redis::connection($config['connection'] ?? null)->command('zcard', ['queues:'.self::name($module).':reserved']),
            'sync', 'null' => 0,
            default => null,
        };
    }
}
