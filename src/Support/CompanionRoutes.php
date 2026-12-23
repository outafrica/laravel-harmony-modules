<?php

namespace Nwidart\Modules\Support;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Nwidart\Modules\Contracts\RepositoryInterface;
use Nwidart\Modules\Exceptions\CompanionNotConfigured;
use Nwidart\Modules\Http\ForwardToCompanion;
use Nwidart\Modules\Module;

/**
 * Gives every module in another language the addresses below its prefix, and below the same name in /api.
 *
 * A disabled module has its routes too, and ForwardToCompanion answers 404 while it is disabled, so
 * enabling or disabling a module counts at once, also with cached routes and on every server.
 */
class CompanionRoutes
{
    public static function register(Application $app): void
    {
        // The module gets an upload as the visitor sent it, so leave its fields alone. PHP has the original
        // of any other body.
        $upload = fn (Request $request) => str_starts_with(strtolower((string) $request->headers->get('content-type')), 'multipart/form-data')
            && self::owner($app, $request) !== null;
        TrimStrings::skipWhen($upload);
        ConvertEmptyStringsToNull::skipWhen($upload);

        if ($app instanceof CachesRoutes && $app->routesAreCached()) {
            return;
        }

        $owners = [];

        $repository = $app->make(RepositoryInterface::class);

        // Enabled modules first: a disabled module must not stop the app, or take an enabled module's prefix.
        foreach ([...$repository->allEnabled(), ...$repository->allDisabled()] as $module) {
            /** @var Module $module */
            if ($module->isPhp()) {
                continue;
            }

            $prefix = $module->get('routes')['prefix'] ?? null;
            $problem = match (true) {
                ! self::isValid($prefix) => 'is missing or not valid. Use letters, digits, "-" and "_", and not "api"',
                isset($owners[$prefix]) => "[{$prefix}] also belongs to module [{$owners[$prefix]}]",
                default => null,
            };

            if ($problem !== null && $module->isDisabled()) {
                continue;
            }

            if ($problem !== null) {
                throw CompanionNotConfigured::prefix($module->getName(), $problem);
            }

            $owners[$prefix] = $module->getName();

            foreach ([$prefix, "api/{$prefix}"] as $uri) {
                $app->make(Router::class)->any("{$uri}/{path?}", ForwardToCompanion::class)
                    ->where('path', '.*')
                    ->defaults('module', $module->getName());
            }
        }
    }

    /**
     * The module in another language that an address belongs to.
     */
    private static function owner(Application $app, Request $request): ?Module
    {
        return collect($app->make(RepositoryInterface::class)->allEnabled())->first(function (Module $module) use ($request) {
            $prefix = $module->isPhp() ? null : ($module->get('routes')['prefix'] ?? null);

            return self::isValid($prefix) && $request->is($prefix, "{$prefix}/*", "api/{$prefix}", "api/{$prefix}/*");
        });
    }

    /**
     * Whether a module can have this prefix. "api" would take the whole app's API.
     */
    public static function isValid(mixed $prefix): bool
    {
        return is_string($prefix) && preg_match('/^[A-Za-z0-9_-]+$/D', $prefix) === 1 && strtolower($prefix) !== 'api';
    }
}
