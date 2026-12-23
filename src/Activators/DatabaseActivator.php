<?php

namespace Nwidart\Modules\Activators;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\Filesystem;
use Nwidart\Modules\Contracts\ActivatorInterface;
use Nwidart\Modules\Module;
use RuntimeException;

/**
 * Keeps the status of each module in a database table, so enabling or disabling a module counts
 * on every server of the app at its next request, and the Rust and Go companions can read it.
 *
 * The table is read once per request, job or command. It also writes a copy of the statuses to the
 * statuses file, which the Vite module loader and module:update-phpunit-coverage read. Until the
 * table exists, it reads that file.
 */
class DatabaseActivator implements ActivatorInterface
{
    /**
     * The statuses, by module name in lower case. Null until they are read.
     *
     * @var array<string, array{name: string, enabled: bool}>|null
     */
    private ?array $statuses = null;

    private Config $config;

    private Filesystem $files;

    public function __construct(private Container $app)
    {
        $this->config = $app->make(Config::class);
        $this->files = $app->make(Filesystem::class);

        // A long-running worker or Octane server reads the table again for each job and request.
        foreach (['Laravel\Octane\Events\RequestReceived', 'Illuminate\Queue\Events\JobProcessing'] as $event) {
            $app->make('events')->listen($event, fn () => $this->refresh());
        }
    }

    /**
     * Read the table again at the next status check.
     */
    public function refresh(): void
    {
        $this->statuses = null;
    }

    /**
     * The stored statuses, by module name.
     *
     * @return array<string, bool>
     */
    public function getStatuses(): array
    {
        return array_column($this->statuses(), 'enabled', 'name');
    }

    /**
     * {@inheritDoc}
     */
    #[\Override]
    public function enable(Module $module): void
    {
        $this->setStatus($module->getName(), true);
    }

    /**
     * {@inheritDoc}
     */
    #[\Override]
    public function disable(Module $module): void
    {
        $this->setStatus($module->getName(), false);
    }

    /**
     * {@inheritDoc}
     */
    #[\Override]
    public function hasStatus(Module|string $module, bool $status): bool
    {
        $name = strtolower($module instanceof Module ? $module->getName() : $module);

        return ($this->statuses()[$name]['enabled'] ?? false) === $status;
    }

    /**
     * {@inheritDoc}
     */
    #[\Override]
    public function setActive(Module $module, bool $active): void
    {
        $this->setStatus($module->getName(), $active);
    }

    /**
     * {@inheritDoc}
     */
    #[\Override]
    public function setActiveByName(string $name, bool $active): void
    {
        $this->setStatus($name, $active);
    }

    /**
     * {@inheritDoc}
     */
    #[\Override]
    public function delete(Module $module): void
    {
        $this->write(fn (ConnectionInterface $connection) => $connection->table($this->table())
            ->whereRaw('lower(name) = ?', [strtolower($module->getName())])
            ->delete());
    }

    /**
     * {@inheritDoc}
     */
    #[\Override]
    public function reset(): void
    {
        $this->write(fn (ConnectionInterface $connection) => $connection->table($this->table())->delete());
    }

    /**
     * Store a status under the module's name, replacing a status stored with other letter case.
     */
    private function setStatus(string $name, bool $enabled): void
    {
        $this->write(function (ConnectionInterface $connection) use ($name, $enabled) {
            $connection->transaction(function () use ($connection, $name, $enabled) {
                $connection->table($this->table())->whereRaw('lower(name) = ?', [strtolower($name)])->delete();
                $connection->table($this->table())->insert(['name' => $name, 'enabled' => $enabled, 'updated_at' => now()]);
            });
        });
    }

    /**
     * Change the table, then read it again and copy it to the statuses file.
     *
     * @param  callable(ConnectionInterface): mixed  $change
     */
    private function write(callable $change): void
    {
        try {
            $change($this->connection());
        } catch (QueryException $exception) {
            throw new RuntimeException("The module statuses could not be saved in the table [{$this->table()}]. Run [php artisan module:statuses-table] and [php artisan migrate] to make it. {$exception->getMessage()}", 0, $exception);
        }

        $this->refresh();
        $this->files->put($this->file(), json_encode($this->getStatuses(), JSON_PRETTY_PRINT));
    }

    /**
     * @return array<string, array{name: string, enabled: bool}>
     */
    private function statuses(): array
    {
        if ($this->statuses !== null) {
            return $this->statuses;
        }

        try {
            $rows = $this->connection()->table($this->table())->get(['name', 'enabled'])
                ->map(fn (object $row) => [(string) $row->name, (bool) $row->enabled])->all();
        } catch (QueryException) {
            // The table is not made yet: the app still boots with the statuses it had in the file.
            $rows = [];

            foreach ($this->readFile() as $name => $enabled) {
                $rows[] = [(string) $name, $enabled === true];
            }
        }

        $statuses = [];

        foreach ($rows as [$name, $enabled]) {
            $statuses[strtolower($name)] ??= ['name' => $name, 'enabled' => $enabled];
        }

        return $this->statuses = $statuses;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function readFile(): array
    {
        if (! $this->files->exists($this->file())) {
            return [];
        }

        $statuses = json_decode($this->files->get($this->file()), true);

        return is_array($statuses) ? $statuses : [];
    }

    private function connection(): ConnectionInterface
    {
        $connection = $this->config->get('modules.activators.database.connection');

        return $this->app->make(DatabaseManager::class)->connection(is_string($connection) ? $connection : null);
    }

    /**
     * The table of the statuses.
     */
    public function table(): string
    {
        $table = $this->config->get('modules.activators.database.table');

        return is_string($table) && $table !== '' ? $table : 'module_statuses';
    }

    private function file(): string
    {
        $file = $this->config->get('modules.activators.database.statuses-file');

        return is_string($file) && $file !== '' ? $file : base_path('modules_statuses.json');
    }
}
