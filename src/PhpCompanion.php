<?php

namespace Nwidart\Modules;

use Composer\Autoload\ClassLoader;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application as ApplicationContract;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\ApplicationBuilder;
use Illuminate\Foundation\Configuration\Middleware;
use Nwidart\Modules\Activators\DatabaseActivator;
use Nwidart\Modules\Activators\FileActivator;
use Nwidart\Modules\Http\OnlyTheMainApp;

/**
 * The PHP companion: a small Laravel app that runs the PHP modules of an app written in Go or Rust.
 * Its bootstrap/app.php returns PhpCompanion::configure(dirname(__DIR__))->create().
 *
 * In it, the package answers only requests that carry the main app's secret, believes forwarding headers
 * only from this machine, and takes the modules, their statuses and the database from the main app.
 */
final class PhpCompanion
{
    /**
     * Marks an application as a PHP companion, for the service provider.
     */
    public const BINDING = 'modules.php-companion';

    /**
     * The companion's application builder: Laravel's own, so an app can still add middleware, exception
     * handling and the rest.
     */
    public static function configure(string $basePath): ApplicationBuilder
    {
        $app = new Application($basePath);
        $app->instance(self::BINDING, true);

        return (new ApplicationBuilder($app))
            ->withKernels()
            ->withEvents()
            ->withCommands()
            ->withProviders()
            ->withExceptions()
            ->withRouting(health: '/up')
            ->withMiddleware(function (Middleware $middleware) {
                // First of all, so nothing else runs for a request from anyone but the main app.
                $middleware->prepend(OnlyTheMainApp::class);
                $middleware->trustProxies(at: ['127.0.0.1', '::1']);
            })
            // The app's own withMiddleware() starts the middleware afresh, without this. The kernel reads its
            // middleware once the app has booted, so put it back first then.
            ->booted(function (Application $app) {
                if ($app->resolved(HttpKernel::class)) {
                    $app->make(HttpKernel::class)->prependMiddleware(OnlyTheMainApp::class);
                }
            });
    }

    public static function isOn(ApplicationContract $app): bool
    {
        return $app->bound(self::BINDING);
    }

    /**
     * What the main app sends with every request: MODULES_COMPANION_SECRET when it is set, otherwise
     * worked out from the app's key, as the main app does. Empty when there is neither.
     */
    public static function secret(): string
    {
        $secret = config('modules.php-companion.secret');
        if (is_string($secret) && $secret !== '') {
            return $secret;
        }

        // Without a key the secret would be the same for everyone, so then nothing gets in.
        return (string) config('app.key') === '' ? '' : Companion::secret();
    }

    /**
     * Point the package at the main app's modules, statuses, cache and database. The service provider
     * calls this before it loads any module.
     */
    public static function adjust(ConfigRepository $config): void
    {
        $path = $config->get('modules.php-companion.path');
        if (is_string($path) && $path !== '') {
            $config->set('modules.paths.modules', $path);
        }

        self::statuses($config, $config->get('modules.php-companion.statuses'));

        // Laravel Go and Rust keep their own cache and session tables, in another shape than PHP's, so
        // the companion keeps its own. A paused queue is read only by PHP's workers, which all share the
        // file store on this machine; Redis is shared across machines.
        if ($config->get('cache.default') !== 'redis') {
            $config->set('cache.default', 'file');
        }
        if (! in_array($config->get('session.driver'), ['harmony', 'harmony-redis', 'redis', 'cookie', 'file', 'array'], true)) {
            $config->set('session.driver', 'file');
        }

        // The Go or Rust app writes to the same SQLite file, so wait for it rather than fail at once.
        $default = 'database.connections.'.$config->get('database.default');
        $url = (string) $config->get("{$default}.url");
        if (str_starts_with($url, 'sqlite:') || $config->get("{$default}.driver") === 'sqlite' && $url === '') {
            $config->set("{$default}.busy_timeout", $config->get("{$default}.busy_timeout") ?? 5000);
            $config->set("{$default}.journal_mode", $config->get("{$default}.journal_mode") ?? 'wal');
        }

        self::autoload((string) $config->get('modules.paths.modules'), (string) $config->get('modules.namespace', 'Modules'));
    }

    /**
     * "file:<path>" or "table:<name>", as the main app gives MODULES_STATUSES. Without it, the package's
     * own config stands.
     */
    private static function statuses(ConfigRepository $config, mixed $statuses): void
    {
        if (! is_string($statuses)) {
            return;
        }

        if (str_starts_with($statuses, 'file:') && strlen($statuses) > 5) {
            $config->set('modules.activator', 'file');
            $config->set('modules.activators.file.class', FileActivator::class);
            $config->set('modules.activators.file.statuses-file', substr($statuses, 5));
        } elseif (str_starts_with($statuses, 'table:') && strlen($statuses) > 6) {
            $config->set('modules.activator', 'database');
            $config->set('modules.activators.database.class', DatabaseActivator::class);
            $config->set('modules.activators.database.table', substr($statuses, 6));
            $config->set('modules.activators.database.connection', null);
        }
    }

    /**
     * Let Composer load each PHP module's classes, from the "psr-4" of the module's own composer.json, so
     * the companion's composer.json doesn't change when a module is added. A module without one is
     * loaded as Modules\<Name>\ from its app folder.
     */
    private static function autoload(string $path, string $namespace): void
    {
        $loaders = ClassLoader::getRegisteredLoaders();
        $loader = reset($loaders);
        if ($loader === false || $path === '' || ! is_dir($path)) {
            return;
        }

        foreach (glob($path.'/*/module.json') ?: [] as $file) {
            $folder = dirname($file);
            $module = json_decode((string) file_get_contents($file), true);
            if (! is_array($module) || strtolower((string) ($module['language'] ?? 'php')) !== 'php') {
                continue;
            }

            $composer = is_file($folder.'/composer.json') ? json_decode((string) file_get_contents($folder.'/composer.json'), true) : null;
            $psr4 = is_array($composer) ? ($composer['autoload']['psr-4'] ?? null) : null;
            if (! is_array($psr4)) {
                $psr4 = [trim($namespace, '\\').'\\'.basename($folder).'\\' => 'app/'];
            }

            foreach ($psr4 as $prefix => $folders) {
                foreach ((array) $folders as $relative) {
                    $loader->addPsr4((string) $prefix, $folder.'/'.ltrim((string) $relative, '/'));
                }
            }
        }
    }
}
