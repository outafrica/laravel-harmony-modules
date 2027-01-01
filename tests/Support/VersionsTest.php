<?php

namespace Nwidart\Modules\Tests\Support;

use Nwidart\Modules\Support\Versions;
use Nwidart\Modules\Tests\BaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class VersionsTest extends BaseTestCase
{
    private const CARGO = <<<'TOML'
        [package]
        name = "module-blog"
        rust-version = "1.99"

        [dependencies]
        laravel-harmony-modules = { path = "../../vendor/outafrica/laravel-harmony-modules/rust" }
        laravel-rust = { version = "0.7", default-features = false, features = ["database"] }
        serde = "1"
        TOML;

    private const GO_MOD = <<<'MOD'
        module modules/blog

        go 1.27

        require (
        	github.com/outafrica/laravel-harmony-modules/go v0.0.0
        	go.laravel.com v0.7.0
        )
        MOD;

    protected function setUp(): void
    {
        parent::setUp();

        // The versions these tests are written for, whatever the package defaults to: the framework updater changes
        // the defaults, and these tests don't follow them.
        config(['modules.versions' => ['rust' => '1.99', 'laravel-rust' => '0.7', 'go' => '1.27', 'laravel-go' => 'v0.7.0']]);
    }

    public function test_the_projects_versions_pass()
    {
        $this->assertSame([], Versions::differences('rust', self::CARGO));
        $this->assertSame([], Versions::differences('go', self::GO_MOD));
    }

    public static function sameRange(): array
    {
        return [['"0.7"'], ['"^0.7"'], ['"0.7.2"'], ['"^0.7.7"']];
    }

    #[DataProvider('sameRange')]
    public function test_a_laravel_rust_version_in_the_projects_range_passes(string $version)
    {
        $this->assertSame([], Versions::differences('rust', "laravel-rust = {$version}\n"));
    }

    public static function otherVersions(): array
    {
        return [
            'a newer Laravel Rust' => ['rust', str_replace('version = "0.7"', 'version = "0.8"', self::CARGO), 'asks for laravel-rust 0.8, but this project uses 0.7 (modules.versions.laravel-rust).'],
            'a range Cargo would read differently' => ['rust', 'laravel-rust = ">=0.3"', 'asks for laravel-rust >=0.3'],
            'another Rust' => ['rust', str_replace('1.99', '1.100', self::CARGO), 'asks for rust-version 1.100, but this project uses 1.99 (modules.versions.rust).'],
            'a newer Laravel Go' => ['go', str_replace('v0.7.0', 'v0.8.0', self::GO_MOD), 'asks for go.laravel.com v0.8.0, but this project uses v0.7.0 (modules.versions.laravel-go).'],
            'a single require line' => ['go', "go 1.27\n\nrequire go.laravel.com v0.4.1\n", 'asks for go.laravel.com v0.4.1'],
            'another Go' => ['go', str_replace('go 1.27', 'go 1.28', self::GO_MOD), 'asks for go 1.28, but this project uses 1.27 (modules.versions.go).'],
        ];
    }

    #[DataProvider('otherVersions')]
    public function test_another_version_is_reported(string $language, string $manifest, string $expected)
    {
        $differences = Versions::differences($language, $manifest);

        $this->assertCount(1, $differences);
        $this->assertStringStartsWith($expected, $differences[0]);
    }

    public function test_a_module_that_doesnt_use_the_framework_passes()
    {
        $this->assertSame([], Versions::differences('rust', "[dependencies]\nserde = \"1\"\nlaravel-rust-extra = \"9\"\n"));
        $this->assertSame([], Versions::differences('go', "module modules/plain\n\ngo 1.27\n"));
    }

    public function test_the_config_is_the_projects_version()
    {
        config(['modules.versions.laravel-go' => 'v0.8.0', 'modules.versions.laravel-rust' => '0.8']);

        $this->assertNotSame([], Versions::differences('go', self::GO_MOD));
        $this->assertSame([], Versions::differences('go', str_replace('v0.7.0', 'v0.8.0', self::GO_MOD)));
        $this->assertSame([], Versions::differences('rust', 'laravel-rust = "0.8.1"'));
    }

    public function test_write_changes_the_version_lines_and_nothing_else()
    {
        config(['modules.versions' => ['rust' => '1.100', 'laravel-rust' => '0.8', 'go' => '1.28', 'laravel-go' => 'v0.8.0']]);

        $this->assertSame(str_replace(['"1.99"', 'version = "0.7"'], ['"1.100"', 'version = "0.8"'], self::CARGO), Versions::write('rust', self::CARGO));
        $this->assertSame(str_replace(['go 1.27', 'v0.7.0'], ['go 1.28', 'v0.8.0'], self::GO_MOD), Versions::write('go', self::GO_MOD));
    }
}
