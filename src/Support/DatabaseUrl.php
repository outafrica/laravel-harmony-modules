<?php

namespace Nwidart\Modules\Support;

use Illuminate\Support\ConfigurationUrlParser;
use Nwidart\Modules\Exceptions\CompanionNotConfigured;

/**
 * Writes one of this app's database connections as the DATABASE_URL that Rust and Go read.
 */
class DatabaseUrl
{
    /**
     * Settings that the URL cannot hold for both languages. Without them a companion could connect
     * without TLS, to another server, or to other tables, so they stop it instead.
     */
    private const UNSUPPORTED = ['options', 'unix_socket', 'prefix', 'read', 'write'];

    /**
     * @param  array<string, mixed>  $connection
     */
    public static function from(array $connection, string $language): string
    {
        $connection = (new ConfigurationUrlParser)->parseConfiguration($connection);

        foreach (self::UNSUPPORTED as $setting) {
            if (! empty($connection[$setting])) {
                throw CompanionNotConfigured::database($setting, $language);
            }
        }

        return match ($connection['driver'] ?? null) {
            'sqlite' => self::sqlite((string) $connection['database'], $language),
            'mysql', 'mariadb' => self::server($connection['driver'], $connection),
            'pgsql' => self::postgres($connection, $language),
            default => throw CompanionNotConfigured::database('driver', $language),
        };
    }

    private static function sqlite(string $database, string $language): string
    {
        // Only this process can see a database in memory.
        if (str_contains($database, ':memory:') || str_contains($database, 'mode=memory') || str_starts_with($database, 'file:')) {
            throw CompanionNotConfigured::database('database', $language);
        }

        // As Laravel does, take a path that is not found as relative to the app. A companion runs in its own folder.
        if (! str_starts_with($database, '/')) {
            $database = realpath($database) ?: base_path($database);
        }

        // Laravel Go takes the path as it is. Laravel Rust decodes it.
        return 'sqlite://'.($language === 'go' ? $database : str_replace('%2F', '/', rawurlencode($database)));
    }

    /**
     * @param  array<string, mixed>  $connection
     */
    private static function postgres(array $connection, string $language): string
    {
        if (! in_array($connection['search_path'] ?? 'public', ['public', ['public']], true)) {
            throw CompanionNotConfigured::database('search_path', $language);
        }

        $settings = array_filter(array_intersect_key($connection, array_flip(['sslmode', 'sslrootcert', 'sslcert', 'sslkey'])));

        return self::server('postgres', $connection).($settings === [] ? '' : '?'.http_build_query($settings, encoding_type: PHP_QUERY_RFC3986));
    }

    /**
     * @param  array<string, mixed>  $connection
     */
    private static function server(string $scheme, array $connection): string
    {
        $host = (string) $connection['host'];
        $user = rawurlencode((string) ($connection['username'] ?? ''));
        $password = (string) ($connection['password'] ?? '');

        return $scheme.'://'.$user.($password === '' ? '' : ':'.rawurlencode($password)).($user === '' ? '' : '@')
            .(str_contains($host, ':') ? "[{$host}]" : $host)
            .(empty($connection['port']) ? '' : ":{$connection['port']}")
            .'/'.rawurlencode((string) $connection['database']);
    }
}
