<?php

namespace Nwidart\Modules\Exceptions;

class CompanionNotConfigured extends \RuntimeException
{
    public static function for(string $module, string $language): self
    {
        return new self("Module [{$module}] is written in {$language}. Set the command that runs it in the config key [modules.companions.{$language}].");
    }
}
