<?php

namespace Nwidart\Modules\Commands;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Nwidart\Modules\Contracts\RepositoryInterface;
use Nwidart\Modules\Exceptions\CompanionNotConfigured;
use Nwidart\Modules\Generators\CompanionGenerator;
use Nwidart\Modules\Support\SharedLogin;

class CompanionCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'module:companion';

    /**
     * The console command description.
     */
    protected $description = 'Connect the Rust and Go companions to your modules and to the shared login of laravel-harmony.';

    /**
     * Execute the console command.
     */
    public function handle(RepositoryInterface $repository, Filesystem $files): int
    {
        try {
            foreach (CompanionGenerator::LANGUAGES as $language) {
                $login = SharedLogin::library($language) !== null;
                $generator = new CompanionGenerator($language, $files);
                $modules = $generator->modules($repository);

                if ($modules === []) {
                    continue;
                }

                $generator->check();
                $generator->versions($modules);
                $generator->companion($modules);
                $this->components->info("The {$language} companion runs ".implode(', ', array_keys($modules)).($login ? ', with the shared login.' : '.'));

                if (! $generator->sharesPublic()) {
                    $this->components->warn("The public folder of the {$language} companion is not the app's, so its modules' pages can't find the app's Vite build. Make it a link to [".public_path().'].');
                }
            }
        } catch (CompanionNotConfigured $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
