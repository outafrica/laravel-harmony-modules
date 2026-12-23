<?php

namespace Nwidart\Modules\Support\Migrations;

use Illuminate\Contracts\Foundation\Application;
use Nwidart\Modules\Companion;
use Nwidart\Modules\Contracts\RepositoryInterface;
use Nwidart\Modules\Exceptions\CompanionNotConfigured;
use Nwidart\Modules\Migrations\Migrator;
use Nwidart\Modules\Module;
use Nwidart\Modules\PhpCompanion;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The name of every migration in the project, and what it belongs to: the app or a module, in any
 * language. PHP, Rust and Go record migrations in one table, where a second migration with a name
 * that is already there is taken as run, and its tables are never made.
 */
final class MigrationNames
{
    /**
     * @param  array<string, array<int, string>>  $modules  The names of each module's migrations, by module name.
     * @param  array<int, string>  $app  The names of the app's own migrations, and those of its packages.
     */
    private function __construct(private array $modules, private array $app) {}

    /**
     * Read the names: the files of the app and of each PHP module, and what the companion of each
     * other language lists for its modules. It builds the companions as module:migrate does. In a PHP
     * companion, only the PHP modules count.
     *
     * @throws CompanionNotConfigured When a language has modules but no companion.
     * @throws \RuntimeException When a companion can't list its modules' migrations.
     */
    public static function collect(RepositoryInterface $repository, Application $laravel, OutputInterface $errors): self
    {
        /** @var \Illuminate\Database\Migrations\Migrator $laravelMigrator */
        $laravelMigrator = $laravel->make('migrator');
        $modules = [];
        $modulePaths = [];
        $languages = [];

        /** @var Module $module */
        foreach ($repository->all() as $module) {
            if (! $module->isPhp()) {
                $languages[$module->getLanguage()] = true;

                continue;
            }

            $paths = (new Migrator($module, $laravel))->getPaths();
            $modulePaths = [...$modulePaths, ...$paths];
            $modules[$module->getName()] = array_keys($laravelMigrator->getMigrationFiles($paths));
        }

        // A PHP companion runs only the PHP modules: those in other languages are its main app's, which
        // runs their companions itself.
        foreach (PhpCompanion::isOn($laravel) ? [] : array_keys($languages) as $language) {
            $modules += self::fromCompanion($language, $errors);
        }

        $appPaths = array_diff(
            array_unique([$laravel->databasePath('migrations'), ...array_filter($laravelMigrator->paths(), is_string(...))]),
            $modulePaths,
        );

        return new self($modules, array_keys($laravelMigrator->getMigrationFiles(array_values($appPaths))));
    }

    /**
     * What else has a migration with the name of one of the module's: one line for each.
     *
     * @return array<int, string>
     */
    public function clashes(string $module): array
    {
        $clashes = [];

        foreach ($this->modules[$module] ?? [] as $name) {
            foreach ($this->modules as $other => $names) {
                if ($other !== $module && in_array($name, $names, true)) {
                    $clashes[] = "Module [{$module}] and module [{$other}] both have a migration named [{$name}].";
                }
            }

            if (in_array($name, $this->app, true)) {
                $clashes[] = "Module [{$module}] and the app both have a migration named [{$name}].";
            }
        }

        return $clashes;
    }

    /**
     * The names of the migrations of each module that a companion runs.
     *
     * @return array<string, array<int, string>>
     */
    private static function fromCompanion(string $language, OutputInterface $errors): array
    {
        $companion = Companion::for($language);
        $process = $companion->build($errors) === 0
            ? $companion->process(['module:migration-names', '--no-interaction'])
            : null;
        $process?->run();
        $lines = $process?->isSuccessful() ? preg_split('/\R/', trim($process->getOutput())) : [];
        $names = json_decode((string) end($lines), true);

        if (! is_array($names)) {
            $reason = trim((string) $process?->getErrorOutput());

            throw new \RuntimeException("The {$language} companion could not list the migrations of its modules.".($reason === '' ? '' : " {$reason}"));
        }

        return array_map(
            fn ($list) => array_values(array_filter((array) $list, is_string(...))),
            array_filter($names, is_array(...)),
        );
    }
}
