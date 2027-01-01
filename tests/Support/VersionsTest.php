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
        laravel-harmony-modules = "0.9"
        laravel-rust = { version = "0.7", default-features = false, features = ["database"] }
        serde = "1"
        TOML;

    private const GO_MOD = <<<'MOD'
        module modules/blog

        go 1.27

        require (
        	github.com/outafrica/laravel-harmony-modules/go v0.9.0
        	go.laravel.com v0.7.0
        )
        MOD;

    protected function setUp(): void
    {
        parent::setUp();

        // The versions these tests are written for, whatever the package defaults to: the framework updater changes
        // the defaults, and these tests don't follow them.
        config(['modules.versions' => ['rust' => '1.99', 'laravel-rust' => '0.7', 'go' => '1.27', 'laravel-go' => 'v0.7.0',
            'laravel-harmony-modules' => '0.9', 'laravel-harmony-modules-go' => 'v0.9.0', 'laravel-harmony' => '0.3', 'laravel-harmony-go' => 'v0.3.0']]);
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
            'another release of this package' => ['rust', str_replace('"0.9"', '"0.8"', self::CARGO), 'asks for laravel-harmony-modules 0.8, but this project uses 0.9 (the installed outafrica/laravel-harmony-modules).'],
            'this package from a folder' => ['rust', str_replace('"0.9"', '{ path = "../../vendor/outafrica/laravel-harmony-modules/rust" }', self::CARGO), 'takes laravel-harmony-modules from a folder, but this project uses version 0.9 from crates.io.'],
            'laravel-harmony from a folder' => ['rust', "laravel-harmony = { path = \"../../vendor/outafrica/laravel-harmony/rust\", features = [\"redis\"] }\n", 'takes laravel-harmony from a folder, but this project uses version 0.3 from crates.io.'],
        ];
    }

    #[DataProvider('otherVersions')]
    public function test_another_version_is_reported(string $language, string $manifest, string $expected)
    {
        $differences = Versions::differences($language, $manifest);

        $this->assertCount(1, $differences);
        $this->assertStringStartsWith($expected, $differences[0]);
    }

    public function test_a_go_module_may_ask_for_another_release_of_the_go_packages()
    {
        // Go builds one version of each package, the newest that any module asks for, so nothing breaks.
        config(['modules.versions.laravel-harmony-go' => 'v0.3.0']);

        $this->assertSame([], Versions::differences('go', str_replace('v0.9.0', 'v0.8.0', self::GO_MOD)."require github.com/outafrica/laravel-harmony/go v0.2.0\n"));
    }

    public function test_write_moves_the_packages_from_vendor_to_their_releases()
    {
        $cargo = "[dependencies]\nlaravel-harmony-modules = { path = \"../../vendor/outafrica/laravel-harmony-modules/rust\" }\n"
            ."laravel-harmony = { path = \"../../vendor/outafrica/laravel-harmony/rust\", features = [\"redis\"] }\nlaravel-harmony-modules-macros = { path = \"x\" }\n";
        $mod = "module companion\n\ngo 1.27\n\nrequire (\n\tgithub.com/outafrica/laravel-harmony-modules/go v0.0.0\n\tgo.laravel.com v0.7.0\n)\n\n"
            ."replace github.com/outafrica/laravel-harmony-modules/go => ../../../vendor/outafrica/laravel-harmony-modules/go\n\n"
            ."require github.com/outafrica/laravel-harmony/go v0.0.0\n\nreplace github.com/outafrica/laravel-harmony/go => ../../../vendor/outafrica/laravel-harmony/go\n";

        $this->assertSame(
            "[dependencies]\nlaravel-harmony-modules = \"0.9\"\nlaravel-harmony = { version = \"0.3\", features = [\"redis\"] }\nlaravel-harmony-modules-macros = { path = \"x\" }\n",
            Versions::packages('rust', $cargo),
        );
        $this->assertSame(
            "module companion\n\ngo 1.27\n\nrequire (\n\tgithub.com/outafrica/laravel-harmony-modules/go v0.9.0\n\tgo.laravel.com v0.7.0\n)\n\n\nrequire github.com/outafrica/laravel-harmony/go v0.3.0\n\n",
            Versions::packages('go', $mod),
        );
    }

    public function test_the_package_version_comes_from_its_cargo_toml()
    {
        config(['modules.versions' => []]);
        preg_match('/^version = "(\d+)\.(\d+)\.\d+"/m', (string) file_get_contents(dirname(__DIR__, 2).'/rust/Cargo.toml'), $match);

        $this->assertSame("{$match[1]}.{$match[2]}", Versions::get('laravel-harmony-modules'));
        $this->assertSame(Versions::installed('outafrica/laravel-harmony-modules'), ltrim(Versions::get('laravel-harmony-modules-go'), 'v'));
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
        config(['modules.versions.rust' => '1.100', 'modules.versions.laravel-rust' => '0.8', 'modules.versions.go' => '1.28', 'modules.versions.laravel-go' => 'v0.8.0']);

        $this->assertSame(str_replace(['"1.99"', 'version = "0.7"'], ['"1.100"', 'version = "0.8"'], self::CARGO), Versions::write('rust', self::CARGO));
        $this->assertSame(str_replace(['go 1.27', 'v0.7.0'], ['go 1.28', 'v0.8.0'], self::GO_MOD), Versions::write('go', self::GO_MOD));
    }
}
