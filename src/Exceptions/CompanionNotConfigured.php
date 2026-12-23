<?php

namespace Nwidart\Modules\Exceptions;

class CompanionNotConfigured extends \RuntimeException
{
    public static function for(string $language): self
    {
        return new self("There is no companion for modules in {$language}. Set the command that runs it in the config key [modules.companions.{$language}].");
    }

    /**
     * @param  array<int, string>  $lines  What asks for another version than the project's.
     */
    public static function versions(string $language, array $lines): self
    {
        return new self("Every module in {$language} must use this project's versions, which are in the config key [modules.versions]:\n".implode("\n", $lines)
            ."\nChange them back, or change modules.versions and run [php artisan module:companion] to write it into the companion and every module.");
    }

    public static function prefix(string $module, string $problem): self
    {
        return new self("The routes.prefix of module [{$module}] {$problem}. Change it in the module.json of the module.");
    }

    public static function folder(string $path, string $language): self
    {
        return new self("The folder [{$path}] of the {$language} companion does not exist. [module:make <name> --lang={$language}] creates it.");
    }

    public static function database(string $setting, string $language): self
    {
        return new self("The companion in {$language} cannot take over the database setting [{$setting}]. Set its DATABASE_URL in the config key [modules.companions.{$language}.environment].");
    }

    public static function login(string $setting, string $need): self
    {
        return new self("Rust and Go modules can't share the login with the setting [{$setting}] as it is. {$need}.");
    }

    public static function loginNotConnected(string $language): self
    {
        return new self("The {$language} companion doesn't have the shared login yet. Install [outafrica/laravel-harmony], then run [php artisan module:companion].");
    }

    public static function loginLibrary(string $package, string $language): self
    {
        return new self("The installed version of [{$package}] doesn't contain its {$language} code. Update it.");
    }

    public static function list(string $path, string $start, string $end): self
    {
        return new self("[{$path}] has no list of modules. Put these two lines under [dependencies]: \"{$start}\" and \"{$end}\"");
    }
}
