<?php

namespace Nwidart\Modules\Commands\Make;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use Nwidart\Modules\Exceptions\ModuleNotFoundException;
use Nwidart\Modules\Generators\CompanionGenerator;
use Nwidart\Modules\Module;
use Nwidart\Modules\Support\Config\GenerateConfigReader;
use Nwidart\Modules\Support\Migrations\NameParser;
use Nwidart\Modules\Support\Migrations\SchemaParser;
use Nwidart\Modules\Support\Stub;
use Nwidart\Modules\Traits\ModuleCommandTrait;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;

class MigrationMakeCommand extends GeneratorCommand
{
    use ModuleCommandTrait;

    protected $argumentName = 'name';

    /**
     * The console command name.
     *
     * @var string
     */
    protected $name = 'module:make-migration';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Create a new migration for the specified module.';

    /**
     * Write the migration. A module in Rust or Go gets one in its own language.
     */
    #[\Override]
    public function handle(): int
    {
        $this->components->info('Creating migration...');
        $module = $this->otherLanguageModule();

        if ($module === null) {
            return parent::handle() === E_ERROR ? E_ERROR : self::SUCCESS;
        }

        if ($this->option('fields') || $this->option('plain')) {
            $this->reportError("Module [{$module->getName()}] is written in {$module->getLanguage()}, which does not support --fields or --plain. Edit the migration after it is written.");

            return E_ERROR;
        }

        try {
            $note = (new CompanionGenerator($module->getLanguage(), $this->laravel->make(Filesystem::class)))
                ->migration($module->getName(), $module->getPath(), (string) $this->argument('name'));
        } catch (\InvalidArgumentException $exception) {
            $this->reportError($exception->getMessage());

            return E_ERROR;
        }

        if ($note !== null) {
            $this->components->warn($note);
        }

        return self::SUCCESS;
    }

    /**
     * The module that the migration is for, when it is written in another language.
     */
    private function otherLanguageModule(): ?Module
    {
        $name = $this->argument('module');

        try {
            $module = is_string($name) && $name !== ''
                ? $this->moduleRepository()->find($name)
                : $this->moduleRepository()->findOrFail($this->moduleRepository()->getUsedNow());
        } catch (ModuleNotFoundException) {
            return null;
        }

        return $module instanceof Module && ! $module->isPhp() ? $module : null;
    }

    /**
     * Get the console command arguments.
     *
     * @return array<int, array<int, mixed>>
     */
    #[\Override]
    protected function getArguments()
    {
        return [
            ['name', InputArgument::REQUIRED, 'The migration name will be created.'],
            ['module', InputArgument::OPTIONAL, 'The name of module will be used.'],
        ];
    }

    /**
     * Get the console command options.
     *
     * @return array<int, array<int, mixed>>
     */
    #[\Override]
    protected function getOptions()
    {
        return [
            ['fields', null, InputOption::VALUE_OPTIONAL, 'The specified fields table.', null],
            ['plain', null, InputOption::VALUE_NONE, 'Create plain migration.'],
        ];
    }

    /**
     * Get schema parser.
     *
     * @return SchemaParser
     */
    public function getSchemaParser()
    {
        return new SchemaParser($this->option('fields'));
    }

    /**
     * @return mixed
     *
     * @throws \InvalidArgumentException
     */
    #[\Override]
    protected function getTemplateContents()
    {
        if ($this->option('plain')) {
            return $this->getPlainStub();
        }

        $parser = new NameParser($this->argument('name'));

        if ($parser->isCreate()) {
            return Stub::create('/migration/create.stub', [
                'class' => $this->getClass(),
                'table' => $parser->getTableName(),
                'fields' => $this->getSchemaParser()->render(),
                'module' => $this->getModuleName(),
                'module_namespace' => $this->moduleRepository()->config('namespace'),
            ]);
        } elseif ($parser->isAdd()) {
            return Stub::create('/migration/add.stub', [
                'class' => $this->getClass(),
                'table' => $parser->getTableName(),
                'fields_up' => $this->getSchemaParser()->up(),
                'fields_down' => $this->getSchemaParser()->down(),
                'module' => $this->getModuleName(),
                'module_namespace' => $this->moduleRepository()->config('namespace'),
            ]);
        } elseif ($parser->isDelete()) {
            return Stub::create('/migration/delete.stub', [
                'class' => $this->getClass(),
                'table' => $parser->getTableName(),
                'fields_down' => $this->getSchemaParser()->up(),
                'fields_up' => $this->getSchemaParser()->down(),
                'module' => $this->getModuleName(),
                'module_namespace' => $this->moduleRepository()->config('namespace'),
            ]);
        } elseif ($parser->isDrop()) {
            return Stub::create('/migration/drop.stub', [
                'class' => $this->getClass(),
                'table' => $parser->getTableName(),
                'fields' => $this->getSchemaParser()->render(),
                'module' => $this->getModuleName(),
                'module_namespace' => $this->moduleRepository()->config('namespace'),
            ]);
        }

        return $this->getPlainStub();
    }

    /**
     * The plain migration: --plain, or a name that matches no create/add/delete/drop pattern.
     */
    private function getPlainStub(): Stub
    {
        return Stub::create('/migration/plain.stub', [
            'class' => $this->getClass(),
        ]);
    }

    /**
     * @return mixed
     */
    #[\Override]
    protected function getDestinationFilePath()
    {
        $path = $this->moduleRepository()->getModulePath($this->getModuleName());

        $generatorPath = GenerateConfigReader::read('migration');

        return $path.$generatorPath->getPath().'/'.$this->getFileName().'.php';
    }

    /**
     * @return string
     */
    private function getFileName()
    {
        return date('Y_m_d_His_').$this->getSchemaName();
    }

    /**
     * @return string
     */
    private function getSchemaName()
    {
        return $this->argument('name');
    }

    /**
     * @return string
     */
    private function getClassName()
    {
        return Str::studly($this->argument('name'));
    }

    #[\Override]
    public function getClass()
    {
        return $this->getClassName();
    }

    /**
     * The file is not a class named by the name argument.
     */
    #[\Override]
    protected function generatesClass(): bool
    {
        return false;
    }
}
