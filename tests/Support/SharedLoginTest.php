<?php

namespace Nwidart\Modules\Tests\Support;

use Composer\InstalledVersions;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Auth\User;
use Nwidart\Modules\Companion;
use Nwidart\Modules\Exceptions\CompanionNotConfigured;
use Nwidart\Modules\Support\CompanionRoutes;
use Nwidart\Modules\Tests\BaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class SharedLoginTest extends BaseTestCase
{
    private string $harmony;

    /** @var array<array-key, mixed> */
    private array $installed;

    protected function setUp(): void
    {
        parent::setUp();
        $this->harmony = sys_get_temp_dir().'/laravel-harmony-'.getmypid();
        $this->installed = InstalledVersions::getRawData();
        config([
            'app.key' => 'key',
            'app.previous_keys' => ['old', 'older'],
            'app.timezone' => 'UTC',
            'hashing' => ['driver' => 'bcrypt', 'bcrypt' => ['rounds' => 10]],
            'database.default' => 'testing',
            'auth.guards.web' => ['driver' => 'harmony', 'provider' => 'users'],
            'auth.providers.users' => ['driver' => 'eloquent', 'model' => User::class],
            'harmony' => ['user_ids' => 'uuid', 'allowed_users' => 'may_log_in', 'timezone' => 'Africa/Nairobi', 'database_timezone' => null],
            'sanctum.expiration' => 600,
            'session' => ['driver' => 'harmony', 'cookie' => 'my-session', 'lifetime' => 30, 'encrypt' => true, 'expire_on_close' => false,
                'path' => '/', 'domain' => null, 'secure' => null, 'http_only' => true, 'same_site' => 'lax', 'connection' => null, 'partitioned' => false] + config('session'),
        ]);

        foreach (['rust', 'go'] as $language) {
            config(["modules.companions.{$language}" => [
                'command' => ['companion'], 'path' => base_path("modules/.runtime/{$language}"), 'environment' => ['DATABASE_URL' => 'sqlite:///x'],
            ]]);
        }
    }

    protected function tearDown(): void
    {
        InstalledVersions::reload($this->installed);
        Relation::morphMap([], false);
        (new Filesystem)->deleteDirectory($this->harmony);
        (new Filesystem)->deleteDirectory(base_path('modules/.runtime'));
        $this->artisan('module:delete', ['--all' => true, '--force' => true]);
        parent::tearDown();
    }

    /** Act as if laravel-harmony is installed, with its Rust and Go code or without. */
    private function install(bool $complete = true): void
    {
        foreach ($complete ? ['rust/Cargo.toml', 'go/go.mod'] : ['composer.json'] as $file) {
            (new Filesystem)->ensureDirectoryExists(dirname("{$this->harmony}/{$file}"));
            file_put_contents("{$this->harmony}/{$file}", '');
        }
        $installed = $this->installed;
        $installed['versions']['outafrica/laravel-harmony'] = ['dev_requirement' => false, 'pretty_version' => '0.1.0', 'version' => '0.1.0.0', 'install_path' => $this->harmony];
        InstalledVersions::reload($installed);
    }

    private function make(): void
    {
        $this->artisan('module:make', ['name' => ['Payments'], '--lang' => 'rust', '--no-interaction' => true]);
        $this->artisan('module:make', ['name' => ['Blog'], '--lang' => 'go', '--no-interaction' => true]);
    }

    private function read(string $path): string
    {
        return (string) file_get_contents(base_path("modules/{$path}"));
    }

    private function environment(string $language = 'rust'): array
    {
        return Companion::for($language)->process(['serve'])->getEnv();
    }

    public function test_a_companion_gets_the_login_settings_of_the_app()
    {
        $this->install();
        $this->make();

        foreach (['rust', 'go'] as $language) {
            $environment = $this->environment($language);
            $expected = [
                'SESSION_DRIVER' => 'harmony', 'SESSION_COOKIE' => 'my-session', 'SESSION_LIFETIME' => '30', 'SESSION_ENCRYPT' => 'true',
                'SESSION_EXPIRE_ON_CLOSE' => 'false', 'SESSION_PATH' => '/', 'SESSION_HTTP_ONLY' => 'true', 'SESSION_SAME_SITE' => 'lax',
                'APP_PREVIOUS_KEYS' => 'old,older', 'HARMONY_USER_IDS' => 'uuid', 'HARMONY_ALLOWED_USERS' => 'may_log_in',
                'HARMONY_TIMEZONE' => 'Africa/Nairobi', 'HARMONY_USER_MODEL' => User::class, 'HARMONY_USER_PROVIDER' => 'users', 'SANCTUM_EXPIRATION' => '600',
                // With another cost, each language would write the password's hash again, which ends the person's other sessions.
                'BCRYPT_ROUNDS' => '10',
            ];
            $this->assertEquals($expected, array_intersect_key($environment, $expected));
            // An empty value would not mean "not set" to Rust and Go.
            foreach (['SESSION_DOMAIN', 'SESSION_SECURE_COOKIE', 'SESSION_CONNECTION', 'HARMONY_DATABASE_TIMEZONE', 'REDIS_URL'] as $name) {
                $this->assertFalse($environment[$name] ?? false, $name);
            }
        }
    }

    public function test_tokens_name_the_user_as_the_morph_map_does()
    {
        $this->install();
        $this->make();
        Relation::morphMap(['person' => User::class]);
        config(['auth.guards.api' => ['driver' => 'passport', 'provider' => 'people']]);

        $this->assertSame('person', $this->environment()['HARMONY_USER_MODEL']);
        $this->assertSame('people', $this->environment()['HARMONY_USER_PROVIDER']);
    }

    public function test_redis_sessions_bring_their_address()
    {
        $this->install();
        $this->make();
        config(['session.driver' => 'harmony-redis', 'database.redis.default' => ['host' => 'cache.test', 'port' => '6380', 'username' => null, 'password' => 'p@ss/', 'database' => '2']]);
        $this->assertSame('redis://:p%40ss%2F@cache.test:6380/2', $this->environment()['REDIS_URL']);

        config(['database.redis.default' => ['url' => 'rediss://me:secret@cache.test:6380/3', 'host' => '127.0.0.1', 'port' => '6379', 'database' => '0']]);
        $this->assertSame('rediss://me:secret@cache.test:6380/3', $this->environment()['REDIS_URL']);
    }

    /** With another setting than PHP's, a login could last longer, go unencrypted or name another person. */
    public static function settings(): array
    {
        return [
            'sessions that are not shared' => [['session.driver' => 'file'], 'session.driver'],
            'a login that is not shared' => [['auth.guards.web.driver' => 'session'], 'auth.guards.web.driver'],
            'another connection for sessions' => [['session.connection' => 'other'], 'session.connection'],
            'a partitioned cookie' => [['session.partitioned' => true], 'session.partitioned'],
            'passwords that Rust and Go cannot check' => [['hashing.driver' => 'argon2id'], 'hashing.driver'],
            'no SameSite' => [['session.same_site' => null], 'session.same_site'],
            'users in another table' => [['auth.providers.users.model' => Member::class], 'auth.providers.users'],
            'users in another database' => [['auth.providers.users.model' => RemoteUser::class], 'auth.providers.users'],
            'users in another table without a model' => [['auth.providers.users' => ['driver' => 'database', 'table' => 'members']], 'auth.providers.users'],
            'users of another kind' => [['auth.providers.users' => ['driver' => 'ldap']], 'auth.providers.users'],
            'a Redis cluster' => [['session.driver' => 'harmony-redis', 'database.redis.clusters' => ['default' => [['host' => 'a']]]], 'database.redis.clusters'],
            'a Redis socket' => [['session.driver' => 'harmony-redis', 'database.redis.default' => ['host' => '/run/redis.sock', 'port' => 0]], 'database.redis.default.host'],
            'a Redis certificate' => [['session.driver' => 'harmony-redis', 'database.redis.default' => ['host' => 'a', 'context' => ['stream' => []]]], 'database.redis.default.context'],
        ];
    }

    #[DataProvider('settings')]
    public function test_a_setting_that_rust_and_go_cannot_follow_stops_the_companion(array $settings, string $name)
    {
        $this->install();
        $this->make();
        config($settings);

        $this->expectException(CompanionNotConfigured::class);
        $this->expectExceptionMessage("[{$name}]");
        $this->environment();
    }

    public function test_your_own_environment_settings_win()
    {
        $this->install();
        $this->make();
        config(['modules.companions.rust.environment' => ['DATABASE_URL' => 'sqlite:///x', 'SANCTUM_EXPIRATION' => 5]]);

        $this->assertSame('5', (string) $this->environment()['SANCTUM_EXPIRATION']);
    }

    public function test_without_the_shared_login_each_language_keeps_its_own_session()
    {
        config(['auth.guards.web.driver' => 'session', 'session.driver' => 'file', 'app.name' => 'My App']);
        $this->make();

        $environment = $this->environment();
        $this->assertSame('my_app_rust_session', $environment['SESSION_COOKIE']);
        $this->assertFalse($environment['SESSION_DRIVER'] ?? false);
        $this->assertFalse($environment['HARMONY_USER_IDS'] ?? false);
        foreach (['.runtime/rust/Cargo.toml', '.runtime/rust/src/modules.rs', '.runtime/go/go.mod', '.runtime/go/modules.go', 'Payments/Cargo.toml', 'Blog/go.mod'] as $file) {
            $this->assertStringNotContainsString('laravel-harmony ', $this->read($file), $file);
            $this->assertStringNotContainsString('laravel-harmony/go', $this->read($file), $file);
            $this->assertStringNotContainsString('laravel_harmony::', $this->read($file), $file);
        }
    }

    public function test_new_companions_and_modules_use_the_installed_login_package()
    {
        $this->install();
        $this->make();

        foreach (['.runtime/rust/Cargo.toml', 'Payments/Cargo.toml'] as $file) {
            preg_match('/^laravel-harmony = \{ path = "([^"]+)"/m', $this->read($file), $match);
            $this->assertSame(realpath("{$this->harmony}/rust"), realpath(dirname(base_path("modules/{$file}")).'/'.$match[1]));
        }
        foreach (['.runtime/go/go.mod', 'Blog/go.mod'] as $file) {
            preg_match('/^replace github.com\/outafrica\/laravel-harmony\/go => (\S+)$/m', $this->read($file), $match);
            $this->assertSame(realpath("{$this->harmony}/go"), realpath(dirname(base_path("modules/{$file}")).'/'.$match[1]));
        }
        $this->assertStringContainsString('HarmonyServiceProvider::from_env()', $this->read('.runtime/rust/src/modules.rs'));
        $this->assertStringContainsString('harmony.New()', $this->read('.runtime/go/modules.go'));
    }

    public function test_companions_made_before_the_login_was_shared_are_connected_by_a_command()
    {
        $this->make();

        foreach (['rust', 'go'] as $language) {
            try {
                $this->environment($language);
                $this->fail('The companion would have started without the shared login.');
            } catch (CompanionNotConfigured $exception) {
                $this->assertStringContainsString('module:companion', $exception->getMessage());
            }
        }

        $this->install();
        $this->assertSame(0, $this->artisan('module:companion'));
        $this->assertSame('harmony', $this->environment('rust')['SESSION_DRIVER']);
        $this->assertSame('harmony', $this->environment('go')['SESSION_DRIVER']);

        // A second run changes nothing, and it goes away with the package.
        $before = [$this->read('.runtime/rust/Cargo.toml'), $this->read('.runtime/go/go.mod')];
        $this->artisan('module:companion');
        $this->assertSame($before, [$this->read('.runtime/rust/Cargo.toml'), $this->read('.runtime/go/go.mod')]);
        InstalledVersions::reload($this->installed);
        $this->artisan('module:companion');
        $this->assertStringNotContainsString('laravel-harmony/go', $this->read('.runtime/go/go.mod'));
        $this->assertStringNotContainsString('laravel-harmony = ', $this->read('.runtime/rust/Cargo.toml'));
    }

    public function test_a_login_package_without_its_rust_and_go_code_is_named()
    {
        $this->install(complete: false);

        $this->assertNotSame(0, $this->artisan('module:companion'));
        $this->assertStringContainsString('laravel-harmony', $this->app[Kernel::class]->output());
    }

    public function test_the_command_makes_no_companion_for_a_language_without_modules()
    {
        $this->install();
        $this->artisan('module:make', ['name' => ['Blog'], '--lang' => 'go', '--no-interaction' => true]);

        $this->assertSame(0, $this->artisan('module:companion'));
        $this->assertDirectoryDoesNotExist(base_path('modules/.runtime/rust'));
    }

    /** All languages then use one token, so a copy for one address would only go out of date. */
    public function test_the_form_token_stays_shared()
    {
        $this->install();
        $this->make();
        CompanionRoutes::register($this->app);
        $answer = new MockHandler([new Response(200, ['Set-Cookie' => 'XSRF-TOKEN=abc; path=/'])]);
        $this->app->instance(Client::class, new Client(['handler' => HandlerStack::create($answer)]));

        $this->assertSame(['XSRF-TOKEN=abc; path=/'], $this->get('/payments')->headers->all('set-cookie'));
    }
}

class Member extends User
{
    protected $table = 'members';
}

class RemoteUser extends User
{
    protected $table = 'users';

    protected $connection = 'remote';
}
