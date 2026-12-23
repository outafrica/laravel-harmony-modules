<?php

namespace Nwidart\Modules\Commands;

use Illuminate\Console\Command;
use Nwidart\Modules\Companion;
use Nwidart\Modules\Exceptions\CompanionNotConfigured;
use Nwidart\Modules\Generators\CompanionGenerator;
use Symfony\Component\Console\Input\InputArgument;

/**
 * Runs any command in a companion, such as Laravel's own queue:work, with the companion's settings.
 */
class ExecCommand extends Command
{
    protected $name = 'module:exec';

    protected $description = 'Run a command in the companion of the modules in Rust or Go, such as: module:exec rust -- queue:work';

    public function handle(): int
    {
        $language = (string) $this->argument('language');

        if (! in_array($language, CompanionGenerator::LANGUAGES, true)) {
            $this->components->error("There is no companion for [{$language}]. The languages are: ".implode(', ', CompanionGenerator::LANGUAGES).'.');

            return self::FAILURE;
        }

        try {
            return Companion::for($language)->run(array_values((array) $this->argument('arguments')), $this->input, $this->output);
        } catch (CompanionNotConfigured $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    #[\Override]
    protected function getArguments(): array
    {
        return [
            ['language', InputArgument::REQUIRED, 'The language of the companion: rust or go.'],
            ['arguments', InputArgument::IS_ARRAY | InputArgument::REQUIRED, 'The command and its arguments. Put -- before them, so that their options go to the companion.'],
        ];
    }
}
