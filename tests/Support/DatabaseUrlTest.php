<?php

namespace Nwidart\Modules\Tests\Support;

use Nwidart\Modules\Support\DatabaseUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DatabaseUrlTest extends TestCase
{
    /** Laravel's own defaults for the settings that don't end up in the URL. */
    private const MYSQL = ['driver' => 'mysql', 'host' => 'db.internal', 'port' => '3306', 'database' => 'shop', 'username' => 'app', 'password' => 'p@ss/w:rd %', 'unix_socket' => '', 'charset' => 'utf8mb4', 'prefix' => '', 'options' => []];

    private const PGSQL = ['driver' => 'pgsql', 'host' => 'db.internal', 'port' => '5432', 'database' => 'shop', 'username' => 'app', 'password' => 'secret', 'search_path' => 'public', 'sslmode' => 'prefer', 'prefix' => ''];

    public static function urls(): array
    {
        return [
            'mysql' => [self::MYSQL, 'mysql://app:p%40ss%2Fw%3Ard%20%25@db.internal:3306/shop'],
            'no password' => [['password' => ''] + self::MYSQL, 'mysql://app@db.internal:3306/shop'],
            'pgsql' => [self::PGSQL, 'postgres://app:secret@db.internal:5432/shop?sslmode=prefer'],
            'pgsql with certificates' => [['sslmode' => 'verify-full', 'sslrootcert' => '/etc/ca file.pem'] + self::PGSQL, 'postgres://app:secret@db.internal:5432/shop?sslmode=verify-full&sslrootcert=%2Fetc%2Fca%20file.pem'],
            'an address in IPv6' => [['host' => '::1'] + self::PGSQL, 'postgres://app:secret@[::1]:5432/shop?sslmode=prefer'],
            'from DB_URL' => [['url' => 'mysql://other:word@elsewhere:3307/store'] + self::MYSQL, 'mysql://other:word@elsewhere:3307/store'],
            'sqlite' => [['driver' => 'sqlite', 'database' => '/data/my app/100%.sqlite'], 'sqlite:///data/my%20app/100%25.sqlite'],
        ];
    }

    #[DataProvider('urls')]
    public function test_it_writes_the_connection_as_a_url(array $connection, string $url)
    {
        $this->assertSame($url, DatabaseUrl::from($connection, 'rust'));
    }

    public function test_go_reads_the_path_of_a_sqlite_file_as_it_is()
    {
        $this->assertSame('sqlite:///data/my app/100%.sqlite', DatabaseUrl::from(['driver' => 'sqlite', 'database' => '/data/my app/100%.sqlite'], 'go'));
    }

    /** Leaving one of these out would connect without TLS, or read and write other tables. */
    public static function unsupported(): array
    {
        return [
            [['options' => [1009 => '/etc/ca.pem']] + self::MYSQL, 'options'],
            [['unix_socket' => '/tmp/mysql.sock'] + self::MYSQL, 'unix_socket'],
            [['prefix' => 'shop_'] + self::MYSQL, 'prefix'],
            [['read' => ['host' => ['replica']]] + self::MYSQL, 'read'],
            [['search_path' => 'shop'] + self::PGSQL, 'search_path'],
            [['driver' => 'sqlite', 'database' => ':memory:'], 'database'],
            [['driver' => 'sqlsrv'] + self::MYSQL, 'driver'],
        ];
    }

    #[DataProvider('unsupported')]
    public function test_it_refuses_a_setting_it_cannot_pass_on(array $connection, string $setting)
    {
        $this->expectExceptionMessage("[{$setting}]");
        DatabaseUrl::from($connection, 'rust');
    }
}
