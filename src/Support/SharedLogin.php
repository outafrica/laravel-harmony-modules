<?php

namespace Nwidart\Modules\Support;

use Composer\InstalledVersions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\ConfigurationUrlParser;
use Laravel\Passport\Passport;
use Nwidart\Modules\Exceptions\CompanionNotConfigured;

/**
 * The login that laravel-harmony shares between PHP, Rust and Go, if this app uses it.
 *
 * A companion has to follow every setting of the app's session. With another one, a login could last
 * longer than the app allows, or name another person, so a setting it can't follow stops it.
 */
class SharedLogin
{
    private const PACKAGE = 'outafrica/laravel-harmony';

    private const DRIVERS = ['harmony', 'harmony-redis'];

    public static function isUsed(): bool
    {
        return config('auth.guards.web.driver') === 'harmony' || in_array(config('session.driver'), self::DRIVERS, true);
    }

    /**
     * The folder of laravel-harmony's library for a language, or null when the package isn't installed.
     */
    public static function library(string $language): ?string
    {
        $path = InstalledVersions::isInstalled(self::PACKAGE) ? InstalledVersions::getInstallPath(self::PACKAGE) : null;

        if ($path === null) {
            return null;
        }

        if (is_file("{$path}/{$language}/".($language === 'rust' ? 'Cargo.toml' : 'go.mod'))) {
            return "{$path}/{$language}";
        }

        return self::isUsed() ? throw CompanionNotConfigured::loginLibrary(self::PACKAGE, $language) : null;
    }

    /**
     * What a companion needs to read and write the same session.
     *
     * @param  array<string, scalar|null>  $own  What the config sets for this companion itself.
     * @return array<string, scalar|null>
     */
    public static function environment(array $own): array
    {
        self::require('session.driver', in_array(config('session.driver'), self::DRIVERS, true), 'Set SESSION_DRIVER to harmony or harmony-redis, as laravel-harmony asks');
        self::require('auth.guards.web.driver', config('auth.guards.web.driver') === 'harmony', 'Set it to harmony, as laravel-harmony asks');
        self::require('hashing.driver', config('hashing.driver', 'bcrypt') === 'bcrypt', 'Rust and Go only know bcrypt');
        self::require('session.partitioned', ! config('session.partitioned'), 'Set it to false');
        self::require('session.same_site', is_string(config('session.same_site')), 'Set it to lax, strict or none');

        $redis = config('session.driver') === 'harmony-redis';
        $default = $redis ? 'default' : config('database.default');
        self::require('session.connection', in_array(config('session.connection'), [null, '', $default], true) || isset($own['SESSION_CONNECTION']), "Leave it out, so that it is [{$default}]");

        return [
            'SESSION_DRIVER' => config('session.driver'),
            'SESSION_COOKIE' => config('session.cookie'),
            'SESSION_LIFETIME' => config('session.lifetime'),
            'SESSION_EXPIRE_ON_CLOSE' => (bool) config('session.expire_on_close'),
            'SESSION_ENCRYPT' => (bool) config('session.encrypt'),
            'SESSION_PATH' => config('session.path'),
            'SESSION_DOMAIN' => config('session.domain'),
            'SESSION_SECURE_COOKIE' => config('session.secure'),
            'SESSION_HTTP_ONLY' => (bool) config('session.http_only'),
            'SESSION_SAME_SITE' => config('session.same_site'),
            // With another cost, each language would write the password's hash again at a login, which
            // ends the person's other sessions.
            'BCRYPT_ROUNDS' => config('hashing.bcrypt.rounds'),
            'HARMONY_USER_IDS' => config('harmony.user_ids'),
            'HARMONY_ALLOWED_USERS' => config('harmony.allowed_users'),
            'HARMONY_TIMEZONE' => config('harmony.timezone'),
            'HARMONY_DATABASE_TIMEZONE' => config('harmony.database_timezone'),
            'HARMONY_USER_MODEL' => self::user(),
            'HARMONY_USER_PROVIDER' => Arr::first((array) config('auth.guards'), fn (array $guard) => ($guard['driver'] ?? null) === 'passport')['provider'] ?? 'users',
            'SANCTUM_EXPIRATION' => config('sanctum.expiration'),
            'PASSPORT_PUBLIC_KEY' => self::passportKey(),
            ...($redis && ! isset($own['REDIS_URL']) ? ['REDIS_URL' => self::redis()] : []),
        ];
    }

    /**
     * The name that Sanctum's tokens have for the user model. Rust and Go read the users themselves,
     * so anything but the standard table could give them another person with the same ID.
     */
    private static function user(): ?string
    {
        $name = config('auth.guards.web.provider');
        $provider = config("auth.providers.{$name}");
        $need = 'Rust and Go read the table [users] in the default database, by its columns [id] and [password]';

        if (($provider['driver'] ?? null) === 'database') {
            self::require("auth.providers.{$name}", $provider['table'] === 'users' && in_array($provider['connection'] ?? null, [null, config('database.default')], true), $need);

            return null;
        }

        $user = ($provider['driver'] ?? null) === 'eloquent' ? new $provider['model'] : null;
        self::require("auth.providers.{$name}", $user instanceof Model && $user->getTable() === 'users' && $user->getKeyName() === 'id'
            && in_array($user->getConnectionName(), [null, config('database.default')], true)
            && (! method_exists($user, 'getAuthPasswordName') || $user->getAuthPasswordName() === 'password'), $need);

        return $user->getMorphClass();
    }

    private static function passportKey(): ?string
    {
        if (! class_exists(Passport::class)) {
            return null;
        }

        $file = Passport::keyPath('oauth-public.key');

        return config('passport.public_key') ?: (is_file($file) ? "file://{$file}" : null);
    }

    /**
     * The default Redis connection as the REDIS_URL that Rust and Go read.
     */
    private static function redis(): string
    {
        self::require('database.redis.clusters', empty(config('database.redis.clusters')), 'Use one Redis server for sessions');

        $connection = (new ConfigurationUrlParser)->parseConfiguration(config('database.redis.default') ?? []);
        $scheme = $connection['scheme'] ?? $connection['driver'] ?? 'tcp';
        $host = (string) ($connection['host'] ?? '');

        if (str_contains($host, '://')) {
            [$scheme, $host] = explode('://', $host, 2);
        }

        self::require('database.redis.default.host', $host !== '' && ! str_contains($host, '/') && $scheme !== 'unix', 'Use a host name and a port');
        self::require('database.redis.default.context', empty($connection['context']), 'Set REDIS_URL in the environment of the companion');

        $user = rawurlencode((string) ($connection['username'] ?? ''));
        $password = (string) ($connection['password'] ?? '');

        return (in_array($scheme, ['tls', 'rediss'], true) ? 'rediss' : 'redis').'://'
            .($user === '' && $password === '' ? '' : $user.':'.rawurlencode($password).'@')
            .(str_contains($host, ':') ? "[{$host}]" : $host).':'.($connection['port'] ?? 6379).'/'.(int) ($connection['database'] ?? 0);
    }

    private static function require(string $setting, bool $condition, string $need): void
    {
        $condition || throw CompanionNotConfigured::login($setting, $need);
    }
}
