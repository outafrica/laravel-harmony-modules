<?php

namespace Nwidart\Modules\Tests;

use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Route;
use Nwidart\Modules\Activators\DatabaseActivator;
use Nwidart\Modules\Activators\FileActivator;
use Nwidart\Modules\Companion;
use Nwidart\Modules\Contracts\ActivatorInterface;
use Nwidart\Modules\Http\OnlyTheMainApp;
use Nwidart\Modules\PhpCompanion;
use PHPUnit\Framework\Attributes\Test;

class PhpCompanionTest extends BaseTestCase
{
    private const KEY = 'base64:a2tra2tra2tra2tra2tra2tra2tra2tra2tra2tra2s=';

    /** The main app's Modules folder, as MODULES_PATH names it. */
    private string $modules;

    /** @var array<string, string> */
    private array $environment = [];

    protected function setUp(): void
    {
        $this->modules = sys_get_temp_dir().'/php-companion-'.bin2hex(random_bytes(4));
        $this->module('Shop', 'php', ['Modules\\Shop\\' => 'app/']);
        $this->module('Payments', 'rust');
        file_put_contents($this->modules.'/Shop/app/Greeting.php', "<?php\n\nnamespace Modules\\Shop;\n\nclass Greeting\n{\n}\n");
        $this->setEnvironment(['MODULES_PATH' => $this->modules, 'MODULES_STATUSES' => 'file:'.$this->modules.'/statuses.json', 'CACHE_STORE' => 'memory']);

        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach (array_keys($this->environment) as $name) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        }
        (new Filesystem)->deleteDirectory($this->modules);
    }

    #[\Override]
    protected function resolveApplicationConfiguration($app)
    {
        parent::resolveApplicationConfiguration($app);
        $app->instance(PhpCompanion::BINDING, true);
        $app['config']->set('app.key', self::KEY);
        $app['config']->set('cache.default', env('CACHE_STORE'));
        $app['config']->set('session.driver', 'database');
    }

    /**
     * @param  array<string, string>  $psr4
     */
    private function module(string $name, string $language, array $psr4 = []): void
    {
        mkdir("{$this->modules}/{$name}/app", 0777, true);
        file_put_contents("{$this->modules}/{$name}/module.json", json_encode(['name' => $name, 'language' => $language, 'routes' => ['prefix' => strtolower($name)], 'providers' => []]));
        if ($psr4 !== []) {
            file_put_contents("{$this->modules}/{$name}/composer.json", json_encode(['autoload' => ['psr-4' => $psr4]]));
        }
    }

    /**
     * @param  array<string, string>  $variables
     */
    private function setEnvironment(array $variables): void
    {
        foreach ($variables as $name => $value) {
            putenv("{$name}={$value}");
            $_ENV[$name] = $_SERVER[$name] = $value;
            $this->environment[$name] = $value;
        }
    }

    private function routeThatShowsHeaders(): void
    {
        $this->app->make(Kernel::class)->prependMiddleware(OnlyTheMainApp::class);
        Route::get('/shop', fn (Request $request) => response()->json([
            'secret' => $request->headers->get('X-Module-Secret'),
            'server' => $request->server('HTTP_X_MODULE_SECRET'),
        ]));
    }

    #[Test]
    public function a_request_without_the_secret_is_refused_as_the_other_companions_refuse_it(): void
    {
        $this->routeThatShowsHeaders();

        $this->get('/shop')->assertStatus(421);
        $this->get('/shop', ['X-Module-Secret' => 'wrong'])->assertStatus(421);
        $this->get('/shop', ['X-Module-Secret' => ''])->assertStatus(421);
    }

    #[Test]
    public function the_main_apps_secret_gets_in_and_never_reaches_the_module(): void
    {
        $this->routeThatShowsHeaders();

        $this->get('/shop', ['X-Module-Secret' => Companion::secret()])
            ->assertOk()
            ->assertExactJson(['secret' => null, 'server' => null]);
    }

    #[Test]
    public function modules_companion_secret_wins_over_the_key(): void
    {
        config(['modules.php-companion.secret' => 'given-by-module-serve']);
        $this->routeThatShowsHeaders();

        $this->get('/shop', ['X-Module-Secret' => 'given-by-module-serve'])->assertOk();
        $this->get('/shop', ['X-Module-Secret' => Companion::secret()])->assertStatus(421);
    }

    #[Test]
    public function without_a_key_nothing_gets_in(): void
    {
        config(['app.key' => '']);
        $this->routeThatShowsHeaders();

        $this->assertSame('', PhpCompanion::secret());
        $this->get('/shop', ['X-Module-Secret' => hash_hmac('sha256', 'laravel-harmony-modules companion', '')])->assertStatus(421);
    }

    #[Test]
    public function the_modules_and_their_statuses_are_the_main_apps(): void
    {
        $this->assertSame($this->modules, config('modules.paths.modules'));
        $activator = $this->app->make(ActivatorInterface::class);
        $this->assertInstanceOf(FileActivator::class, $activator);
        $this->assertSame($this->modules.'/statuses.json', $activator->getStatusesFilePath());
    }

    #[Test]
    public function statuses_in_a_table_use_the_database_activator_on_the_default_connection(): void
    {
        $config = $this->app['config'];
        $config->set('modules.php-companion.statuses', 'table:module_statuses');
        PhpCompanion::adjust($config);

        $this->assertSame('database', $config->get('modules.activator'));
        $this->assertSame(DatabaseActivator::class, $config->get('modules.activators.database.class'));
        $this->assertSame('module_statuses', $config->get('modules.activators.database.table'));
        $this->assertNull($config->get('modules.activators.database.connection'));
    }

    #[Test]
    public function the_cache_and_sessions_stay_out_of_the_go_or_rust_apps_tables(): void
    {
        $this->assertSame('file', config('cache.default'));
        $this->assertSame('file', config('session.driver'));

        config(['cache.default' => 'redis', 'session.driver' => 'harmony']);
        PhpCompanion::adjust($this->app['config']);
        $this->assertSame('redis', config('cache.default'));
        $this->assertSame('harmony', config('session.driver'));

        config(['cache.default' => 'database', 'session.driver' => 'database']);
        PhpCompanion::adjust($this->app['config']);
        $this->assertSame('file', config('cache.default'));
        $this->assertSame('file', config('session.driver'));
    }

    #[Test]
    public function an_sqlite_database_waits_for_the_other_app_rather_than_failing(): void
    {
        // The base test case sets its SQLite connection after the providers register.
        config(['database.connections.sqlite' => ['driver' => 'sqlite', 'url' => 'sqlite:///tmp/app.sqlite', 'database' => '']]);
        PhpCompanion::adjust($this->app['config']);

        $this->assertSame(5000, config('database.connections.sqlite.busy_timeout'));
        $this->assertSame('wal', config('database.connections.sqlite.journal_mode'));
    }

    #[Test]
    public function a_php_modules_classes_load_from_its_own_composer_json(): void
    {
        $this->assertTrue(class_exists('Modules\\Shop\\Greeting'));
    }

    #[Test]
    public function module_migrate_checks_only_the_php_modules_it_runs(): void
    {
        // Payments, in Rust, is the main app's to run: there is no Rust companion beside this one.
        $status = $this->artisan('module:migrate', ['module' => ['Shop'], '--force' => true]);

        $this->assertSame(0, $status, Artisan::output());
    }

    #[Test]
    public function modules_in_other_languages_get_no_forwarding_routes_here(): void
    {
        $this->assertFalse(collect(Route::getRoutes()->getRoutes())->contains(fn ($route) => str_starts_with($route->uri(), 'payments')));
    }

    #[Test]
    public function the_companions_app_refuses_strangers_first_and_trusts_only_this_machine(): void
    {
        $app = PhpCompanion::configure(base_path())->create();
        Container::setInstance($this->app);

        $this->assertTrue(PhpCompanion::isOn($app));
        // Without one, any error is a blank 500, as the skeleton binds it in bootstrap/app.php.
        $this->assertTrue($app->bound(ExceptionHandler::class));
        $kernel = $app->make(Kernel::class);
        $this->assertSame(OnlyTheMainApp::class, $kernel->getGlobalMiddleware()[0]);
        $this->assertSame(['127.0.0.1', '::1'], (fn () => static::$alwaysTrustProxies ?? null)->call(new TrustProxies));
        TrustProxies::flushState();
    }

    #[Test]
    public function more_middleware_from_the_app_keeps_strangers_out(): void
    {
        // The guide says the app can add middleware. Laravel's withMiddleware() starts the middleware afresh.
        $app = PhpCompanion::configure(base_path())
            ->withMiddleware(fn (Middleware $middleware) => $middleware->statefulApi())
            ->create();

        try {
            $response = $app->make(Kernel::class)->handle(Request::create('/up'));
        } finally {
            Container::setInstance($this->app);
            Facade::setFacadeApplication($this->app);
            Facade::clearResolvedInstances();
            TrustProxies::flushState();
        }

        $this->assertSame(421, $response->getStatusCode());
    }
}
