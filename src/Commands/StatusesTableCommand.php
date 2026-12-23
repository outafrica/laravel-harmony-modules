<?php

namespace Nwidart\Modules\Commands;

use Illuminate\Console\MigrationGeneratorCommand;

class StatusesTableCommand extends MigrationGeneratorCommand
{
    /**
     * The console command name.
     *
     * @var string
     */
    protected $name = 'module:statuses-table';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Create a migration for the table of the database activator, which keeps module statuses for every server of the app.';

    /**
     * The table name from the config of the database activator.
     */
    #[\Override]
    protected function migrationTableName(): string
    {
        $table = $this->laravel['config']['modules.activators.database.table'];

        return is_string($table) && $table !== '' ? $table : 'module_statuses';
    }

    #[\Override]
    protected function migrationStubFile(): string
    {
        return __DIR__.'/stubs/statuses-table.stub';
    }
}
