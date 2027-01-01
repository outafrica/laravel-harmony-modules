<?php

namespace Nwidart\Modules\Tests\Commands\Make;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Process;
use Nwidart\Modules\Contracts\RepositoryInterface;
use Nwidart\Modules\Support\Versions;
use Nwidart\Modules\Tests\BaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class ModuleMakeLanguageTest extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The versions these tests are written for, whatever the package defaults to: the framework updater changes
        // the defaults, and these tests don't follow them.
        config(['modules.versions' => ['rust' => '1.99', 'laravel-rust' => '0.7', 'go' => '1.27', 'laravel-go' => 'v0.7.0',
            'laravel-harmony-modules' => '0.9', 'laravel-harmony-modules-go' => 'v0.9.0']]);

        foreach (['rust', 'go'] as $language) {
            config(["modules.companions.{$language}.path" => base_path("modules/.runtime/{$language}")]);
        }
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory(base_path('modules/.runtime'));
        $this->artisan('module:delete', ['--all' => true, '--force' => true]);
        parent::tearDown();
    }

    private function make(string|array $names, string $language, array $options = []): int
    {
        return $this->artisan('module:make', ['name' => (array) $names, '--lang' => $language, '--no-interaction' => true, ...$options]);
    }

    private function printed(): string
    {
        return $this->app[Kernel::class]->output();
    }

    private function read(string $path): string
    {
        return (string) file_get_contents(base_path("modules/{$path}"));
    }

    public function test_it_makes_a_rust_module()
    {
        Process::fake();
        $this->assertSame(0, $this->make('Payments', 'rust'));
        Process::assertNothingRan();

        $module = $this->app[RepositoryInterface::class]->findOrFail('Payments');
        $this->assertSame('rust', $module->getLanguage());
        $this->assertSame(['prefix' => 'payments'], $module->get('routes'));
        $this->assertTrue($module->isEnabled());

        $this->assertStringContainsString('name = "module-payments"', $this->read('Payments/Cargo.toml'));
        $this->assertStringContainsString("laravel-harmony-modules = \"0.9\"\n", $this->read('Payments/Cargo.toml'));
        $this->assertStringContainsString("laravel-harmony-modules = \"0.9\"\n", $this->read('.runtime/rust/Cargo.toml'));
        $this->assertStringContainsString('`php artisan module:seed Payments`', $this->read('Payments/database/seeders/mod.rs'));
        $this->assertStringContainsString('impl ServiceProvider for PaymentsServiceProvider', $this->read('Payments/src/lib.rs'));
        $this->assertFileExists(base_path('modules/Payments/build.rs'));
        $this->assertFileDoesNotExist(base_path('modules/Payments/composer.json'));

        $migrations = glob(base_path('modules/Payments/database/migrations/*_create_payment_items_table.rs'));
        $this->assertCount(1, $migrations);
        $this->assertStringContainsString('pub async fn down', file_get_contents($migrations[0]));
    }

    public function test_it_makes_a_go_module()
    {
        $this->assertSame(0, $this->make('Blog', 'go'));

        $this->assertSame('go', $this->app[RepositoryInterface::class]->findOrFail('Blog')->getLanguage());
        $this->assertStringContainsString('module modules/blog', $this->read('Blog/go.mod'));
        $this->assertStringContainsString('package blog', $this->read('Blog/module.go'));
        $this->assertStringContainsString('func (Module) Migrations() []modules.Migration { return migrations.All }', $this->read('Blog/module.go'));
        foreach (['Blog/go.mod', '.runtime/go/go.mod'] as $manifest) {
            $this->assertStringContainsString('github.com/outafrica/laravel-harmony-modules/go v0.9.0', $this->read($manifest));
            $this->assertStringNotContainsString('replace github.com/outafrica/laravel-harmony-modules/go', $this->read($manifest));
        }
        $this->assertStringContainsString('for php artisan module:seed Blog.', $this->read('Blog/module.go'));
        $this->assertStringNotContainsString('go-framework', $this->read('Blog/go.mod'));
        $this->assertStringContainsString('func (Module) Seeders() []laravel.Seeder { return seeders.All }', $this->read('Blog/module.go'));
        $this->assertMatchesRegularExpression(
            '/\{Name: "(\d{4}_\d\d_\d\d_\d{6}_create_blog_items_table)", Run: createBlogItemsTable, Down: createBlogItemsTableDown\},/',
            $this->read('Blog/database/migrations/migrations.go'),
        );
        $migrations = glob(base_path('modules/Blog/database/migrations/*_create_blog_items_table.go'));
        $this->assertCount(1, $migrations);
        $this->assertStringContainsString('func createBlogItemsTableDown(ctx context.Context) error', file_get_contents($migrations[0]));
        $this->assertStringContainsString('var All = []laravel.Seeder{}', $this->read('Blog/database/seeders/seeders.go'));
    }

    public function test_make_migration_writes_a_rust_migration()
    {
        $this->make('Payments', 'rust', ['--plain' => true]);

        $this->assertSame(0, $this->artisan('module:make-migration', ['name' => 'add_reference_to_payments_table', 'module' => 'Payments']));
        $this->assertSame(0, $this->artisan('module:make-migration', ['name' => 'backfill_references', 'module' => 'Payments']));

        $alter = glob(base_path('modules/Payments/database/migrations/*_add_reference_to_payments_table.rs'));
        $this->assertCount(1, $alter);
        $this->assertStringContainsString('tx.schema().alter("payments", |_table| {}).await', file_get_contents($alter[0]));
        $plain = glob(base_path('modules/Payments/database/migrations/*_backfill_references.rs'));
        $this->assertStringContainsString('pub async fn down(_tx', file_get_contents($plain[0]));
        $this->assertSame([], glob(base_path('modules/Payments/database/migrations/*.php')));
    }

    public function test_make_migration_writes_a_go_migration_and_lists_it()
    {
        $this->make('Blog', 'go');

        $this->assertSame(0, $this->artisan('module:make-migration', ['name' => 'drop_comments_table', 'module' => 'Blog']));

        $list = $this->read('Blog/database/migrations/migrations.go');
        $this->assertMatchesRegularExpression('/create_blog_items_table.*\n.*Run: dropCommentsTable, Down: dropCommentsTableDown\},\n\}/', $list);
        $drop = glob(base_path('modules/Blog/database/migrations/*_drop_comments_table.go'));
        $this->assertStringContainsString('return schema.Drop(ctx, "comments")', file_get_contents($drop[0]));

        // The same name again would be the same Go function.
        $this->assertNotSame(0, $this->artisan('module:make-migration', ['name' => 'drop_comments_table', 'module' => 'Blog']));
        $this->assertStringContainsString('already has a migration function dropCommentsTable', $this->printed());
    }

    public function test_make_migration_starts_the_migrations_package_of_a_go_module_without_one()
    {
        $this->make('Blog', 'go', ['--plain' => true]);

        $this->assertSame(0, $this->artisan('module:make-migration', ['name' => 'create_posts_table', 'module' => 'Blog']));

        $this->assertStringContainsString('Run: createPostsTable', $this->read('Blog/database/migrations/migrations.go'));
        $this->assertStringContainsString('func (Module) Migrations() []modules.Migration { return migrations.All }', $this->printed());
    }

    public function test_make_migration_refuses_what_it_cannot_write_in_another_language()
    {
        $this->make('Payments', 'rust', ['--plain' => true]);

        $this->assertNotSame(0, $this->artisan('module:make-migration', ['name' => 'create_posts_table', 'module' => 'Payments', '--fields' => 'title:string']));
        $this->assertStringContainsString('--fields', $this->printed());
        $this->assertNotSame(0, $this->artisan('module:make-migration', ['name' => 'CreatePosts', 'module' => 'Payments']));
        $this->assertStringContainsString('snake_case', $this->printed());
        $this->assertSame([], glob(base_path('modules/Payments/database/migrations/*.rs')));
    }

    public function test_no_placeholder_is_left_in_any_file()
    {
        $this->make('Payments', 'rust');
        $this->make('Blog', 'go');

        foreach ((new Filesystem)->allFiles(base_path('modules'), true) as $file) {
            $this->assertDoesNotMatchRegularExpression('/\$[A-Z_]+\$/', $file->getContents(), $file->getPathname());
        }
    }

    public function test_a_plain_module_has_no_migration()
    {
        $this->make('Payments', 'rust', ['--plain' => true]);
        $this->make('Blog', 'go', ['--plain' => true]);

        $this->assertSame([], glob(base_path('modules/Payments/database/migrations/*.rs')));
        // The macro reads this folder, so git has to keep it.
        $this->assertFileExists(base_path('modules/Payments/database/migrations/.gitkeep'));
        $this->assertStringNotContainsString('Migration', $this->read('Blog/module.go'));
        $this->assertDirectoryDoesNotExist(base_path('modules/Blog/database'));
    }

    public function test_the_companion_holds_every_module_of_its_language()
    {
        $this->make(['Payments', 'Refunds'], 'rust');
        $this->make(['Blog', 'Comments'], 'go');

        $cargo = $this->read('.runtime/rust/Cargo.toml');
        $this->assertStringContainsString('module-payments = { path = "../../Payments" }', $cargo);
        $this->assertStringContainsString('module-refunds = { path = "../../Refunds" }', $cargo);
        $this->assertStringContainsString('.with("Payments", module_payments::PaymentsServiceProvider)', $this->read('.runtime/rust/src/modules.rs'));
        $this->assertStringContainsString('.with("Refunds", module_refunds::RefundsServiceProvider)', $this->read('.runtime/rust/src/modules.rs'));

        $mod = $this->read('.runtime/go/go.mod');
        foreach (['blog' => 'Blog', 'comments' => 'Comments'] as $package => $name) {
            $this->assertSame(1, substr_count($mod, "modules/{$package} v0.0.0"));
            $this->assertSame(1, substr_count($mod, "modules/{$package} => ../../{$name}"));
            $this->assertStringContainsString("{Name: \"{$name}\", Package: {$package}.New()}", $this->read('.runtime/go/modules.go'));
        }
        $this->assertStringNotContainsString('Blog', $cargo);
    }

    public function test_your_own_changes_to_the_companion_stay()
    {
        $this->make('Payments', 'rust');
        $this->make('Blog', 'go');
        $changes = [
            '.runtime/rust/src/main.rs' => '// mine',
            '.runtime/go/main.go' => '// mine',
            '.runtime/rust/Cargo.toml' => str_replace("[dependencies]\n", "[dependencies]\nserde = \"1\"\n", $this->read('.runtime/rust/Cargo.toml')),
            // What "go mod tidy" makes of the file.
            '.runtime/go/go.mod' => "module companion\n\ngo 1.27\n\nrequire (\n\tgithub.com/mine/package v1.0.0\n\tmodules/blog v0.0.0\n)\n\nreplace (\n\tmodules/blog => ../../Blog\n)\n",
        ];
        foreach ($changes as $path => $content) {
            file_put_contents(base_path("modules/{$path}"), $content);
        }

        $this->make('Refunds', 'rust');
        $this->make('Comments', 'go');

        $this->assertSame('// mine', $this->read('.runtime/rust/src/main.rs'));
        $this->assertSame('// mine', $this->read('.runtime/go/main.go'));
        $this->assertStringContainsString('serde = "1"', $this->read('.runtime/rust/Cargo.toml'));
        $mod = $this->read('.runtime/go/go.mod');
        $this->assertStringContainsString('github.com/mine/package v1.0.0', $mod);
        $this->assertSame(1, substr_count($mod, 'modules/blog v0.0.0'));
        $this->assertSame(1, substr_count($mod, 'modules/comments => ../../Comments'));
    }

    public function test_a_companion_made_before_0_5_moves_from_vendor_to_the_published_package()
    {
        $this->make('Payments', 'rust');
        $this->make('Blog', 'go');
        $old = [
            '.runtime/rust/Cargo.toml' => str_replace('laravel-harmony-modules = "0.9"', 'laravel-harmony-modules = { path = "../../../vendor/outafrica/laravel-harmony-modules/rust" }', $this->read('.runtime/rust/Cargo.toml')),
            'Payments/Cargo.toml' => str_replace('laravel-harmony-modules = "0.9"', 'laravel-harmony-modules = { path = "../../vendor/outafrica/laravel-harmony-modules/rust" }', $this->read('Payments/Cargo.toml')),
            '.runtime/go/go.mod' => str_replace('laravel-harmony-modules/go v0.9.0', 'laravel-harmony-modules/go v0.0.0', $this->read('.runtime/go/go.mod'))
                ."\nreplace github.com/outafrica/laravel-harmony-modules/go => ../../../vendor/outafrica/laravel-harmony-modules/go\n",
        ];
        foreach ($old as $path => $content) {
            file_put_contents(base_path("modules/{$path}"), $content);
        }

        // Making a module moves the companion.
        $this->make('Refunds', 'rust');
        $this->make('Comments', 'go');
        $this->assertStringContainsString("laravel-harmony-modules = \"0.9\"\n", $this->read('.runtime/rust/Cargo.toml'));
        $mod = $this->read('.runtime/go/go.mod');
        $this->assertStringContainsString('github.com/outafrica/laravel-harmony-modules/go v0.9.0', $mod);
        $this->assertStringNotContainsString('vendor', $mod);

        // A Rust module that still takes it from vendor would build a second copy: it stops the companion until module:companion moves it.
        $this->assertSame(1, $this->artisan('module:migrate-status', ['module' => ['Payments'], '--no-interaction' => true]));
        $this->assertStringContainsString('Module [Payments] takes laravel-harmony-modules from a folder', $this->printed());
        $this->assertSame(0, $this->artisan('module:companion', ['--no-interaction' => true]));
        $this->assertStringContainsString("laravel-harmony-modules = \"0.9\"\n", $this->read('Payments/Cargo.toml'));
    }

    public function test_your_own_replace_of_the_go_package_stays()
    {
        $this->make('Blog', 'go');
        $mod = $this->read('.runtime/go/go.mod')."\nreplace github.com/outafrica/laravel-harmony-modules/go => /home/me/laravel-harmony-modules/go\n";
        file_put_contents(base_path('modules/.runtime/go/go.mod'), $mod);

        $this->make('Comments', 'go');

        $this->assertStringContainsString('replace github.com/outafrica/laravel-harmony-modules/go => /home/me/laravel-harmony-modules/go', $this->read('.runtime/go/go.mod'));
    }

    public function test_a_companion_made_with_0_1_stops_using_our_laravel_go()
    {
        $this->make('Blog', 'go');
        file_put_contents(base_path('modules/.runtime/go/go.mod'), "module companion\n\ngo 1.27\n\nrequire go.laravel.com v0.3.0\n\n"
            ."// No release of Laravel Go has Down yet: https://github.com/laravel/go-framework/pull/680\n"
            ."replace go.laravel.com => github.com/outafrica/go-framework v0.0.0-20261213160710-2be65b5b948f\n");

        $this->make('Comments', 'go');

        $mod = $this->read('.runtime/go/go.mod');
        $this->assertStringNotContainsString('go-framework', $mod);
        $this->assertStringNotContainsString('Down yet', $mod);
        $this->assertStringContainsString('modules/comments => ../../Comments', $mod);
    }

    public function test_new_modules_and_companions_get_the_projects_versions()
    {
        config(['modules.versions' => ['rust' => '1.100', 'laravel-rust' => '0.8', 'go' => '1.28', 'laravel-go' => 'v0.8.0']]);
        $this->make('Payments', 'rust');
        $this->make('Blog', 'go');

        foreach (['Payments/Cargo.toml', '.runtime/rust/Cargo.toml'] as $manifest) {
            $this->assertStringContainsString('rust-version = "1.100"', $this->read($manifest));
            $this->assertStringContainsString('laravel-rust = { version = "0.8"', $this->read($manifest));
        }
        foreach (['Blog/go.mod', '.runtime/go/go.mod'] as $manifest) {
            $this->assertStringContainsString("go 1.28\n", $this->read($manifest));
            $this->assertStringContainsString('go.laravel.com v0.8.0', $this->read($manifest));
        }
    }

    public function test_a_module_with_another_version_stops_its_companion_until_module_companion_writes_the_projects()
    {
        $this->make('Blog', 'go');
        $this->make('Payments', 'rust');
        file_put_contents(base_path('modules/Blog/go.mod'), str_replace('go.laravel.com v0.7.0', 'go.laravel.com v0.8.0', $this->read('Blog/go.mod')));
        file_put_contents(base_path('modules/Payments/Cargo.toml'), str_replace('version = "0.7"', 'version = "0.8"', $this->read('Payments/Cargo.toml')));

        foreach (['Blog' => 'go.laravel.com v0.8.0, but this project uses v0.7.0', 'Payments' => 'laravel-rust 0.8, but this project uses 0.7'] as $module => $message) {
            $this->assertSame(1, $this->artisan('module:migrate-status', ['module' => [$module], '--no-interaction' => true]));
            $this->assertStringContainsString("Module [{$module}] asks for {$message}", $this->printed());
        }

        // The project moves to the newer Laravel Go: module:companion moves the companion and every module.
        config(['modules.versions.laravel-go' => 'v0.8.0']);
        $this->assertSame(1, $this->artisan('module:migrate-status', ['module' => ['Blog'], '--no-interaction' => true]));
        $this->assertStringContainsString('The companion asks for go.laravel.com v0.7.0', $this->printed());

        $before = $this->read('Payments/Cargo.toml');
        $this->assertSame(0, $this->artisan('module:companion'));
        $this->assertStringContainsString('go.laravel.com v0.8.0', $this->read('.runtime/go/go.mod'));
        $this->assertStringContainsString('go.laravel.com v0.8.0', $this->read('Blog/go.mod'));
        $this->assertSame(str_replace('version = "0.8"', 'version = "0.7"', $before), $this->read('Payments/Cargo.toml'));
        $this->assertSame([], Versions::check('go', base_path('modules/.runtime/go'), $this->app[RepositoryInterface::class]));
        $this->assertSame([], Versions::check('rust', base_path('modules/.runtime/rust'), $this->app[RepositoryInterface::class]));
    }

    public function test_rust_and_go_modules_join_the_apps_vite_build()
    {
        $this->make('Payments', 'rust');
        $this->make('Blog', 'go');
        $this->make('Reports', 'rust', ['--plain' => true]);

        foreach (['Payments' => 'payments', 'Blog' => 'blog'] as $module => $lower) {
            $this->assertStringContainsString('export const paths', $this->read("{$module}/vite.config.js"));
            $this->assertStringContainsString("build-{$lower}", $this->read("{$module}/vite.config.js"));
            $this->assertFileExists(base_path("modules/{$module}/resources/assets/js/app.js"));
            $this->assertFileExists(base_path("modules/{$module}/resources/assets/sass/app.scss"));
        }
        $this->assertFileDoesNotExist(base_path('modules/Reports/vite.config.js'));
    }

    public function test_the_companions_public_folder_is_the_apps()
    {
        $this->make('Payments', 'rust');
        $this->make('Blog', 'go');

        foreach (['rust', 'go'] as $language) {
            $link = base_path("modules/.runtime/{$language}/public");
            $this->assertTrue(is_link($link), $language);
            $this->assertStringStartsWith('../', readlink($link), 'The link is relative, so the app can move.');
            $this->assertSame(realpath(public_path()), realpath($link));
        }
    }

    public function test_a_public_folder_with_files_is_left_alone_and_module_companion_warns()
    {
        $this->make('Blog', 'go');
        $link = base_path('modules/.runtime/go/public');
        unlink($link);
        mkdir($link);
        file_put_contents("{$link}/keep.txt", 'mine');

        $this->assertSame(0, $this->artisan('module:companion'));
        $this->assertStringContainsString('The public folder of the go companion is not the app\'s', $this->printed());
        $this->assertSame('mine', file_get_contents("{$link}/keep.txt"));

        // An empty folder, as companions made before had, becomes the link.
        unlink("{$link}/keep.txt");
        $this->assertSame(0, $this->artisan('module:companion'));
        $this->assertTrue(is_link($link));
        $this->assertStringNotContainsString('is not the app\'s', $this->printed());
    }

    public function test_deleting_a_module_takes_it_out_of_the_companion()
    {
        $this->make(['Payments', 'Refunds'], 'rust');
        $this->make('Blog', 'go');
        $this->artisan('module:delete', ['module' => ['Payments', 'Blog'], '--force' => true]);

        $this->assertStringNotContainsString('ayments', $this->read('.runtime/rust/Cargo.toml').$this->read('.runtime/rust/src/modules.rs'));
        $this->assertStringContainsString('Refunds', $this->read('.runtime/rust/src/modules.rs'));
        $this->assertStringNotContainsString('blog', $this->read('.runtime/go/go.mod').$this->read('.runtime/go/modules.go'));
    }

    public function test_deleting_a_module_makes_no_companion_in_a_folder_without_one()
    {
        $this->make('Payments', 'rust');
        (new Filesystem)->deleteDirectory(base_path('modules/.runtime/rust'));
        mkdir(base_path('modules/.runtime/rust'));
        $this->artisan('module:delete', ['module' => ['Payments'], '--force' => true]);

        $this->assertSame([], (new Filesystem)->allFiles(base_path('modules/.runtime/rust'), true));
    }

    public function test_a_companion_whose_list_of_modules_is_gone_stops_before_anything_is_written()
    {
        $this->make('Payments', 'rust');
        file_put_contents(base_path('modules/.runtime/rust/Cargo.toml'), "[dependencies]\n");

        $this->assertNotSame(0, $this->make('Refunds', 'rust'));
        $this->assertStringContainsString('Cargo.toml', $this->printed());
        $this->assertDirectoryDoesNotExist(base_path('modules/Refunds'));
    }

    /** Go rejects these as package names, or the generated code already uses them. */
    #[DataProvider('reservedNames')]
    public function test_a_name_that_go_reserves_gets_another_package_name(string $name)
    {
        $this->make($name, 'go');
        $package = strtolower($name).'module';

        $this->assertStringContainsString("package {$package}\n", $this->read("{$name}/module.go"));
        $this->assertStringContainsString("modules/{$package}\"", $this->read('.runtime/go/modules.go'));
    }

    public static function reservedNames(): array
    {
        return [['Type'], ['Package'], ['Internal'], ['Main'], ['Schema']];
    }

    public function test_a_dry_run_lists_the_files_and_writes_nothing()
    {
        $this->assertSame(0, $this->make('Payments', 'rust', ['--dry-run' => true, '--json' => true]));

        $paths = array_column(json_decode($this->printed(), true)['files'], 'path');
        foreach (['Payments/module.json', 'Payments/Cargo.toml', 'Payments/src/lib.rs', '.runtime/rust/Cargo.toml', '.runtime/rust/src/modules.rs'] as $path) {
            $this->assertContains(base_path("modules/{$path}"), $paths);
        }
        $this->assertDirectoryDoesNotExist(base_path('modules/Payments'));
        $this->assertDirectoryDoesNotExist(base_path('modules/.runtime'));
    }

    public function test_an_existing_module_is_kept_unless_forced()
    {
        $this->make('Payments', 'rust');
        file_put_contents(base_path('modules/Payments/src/lib.rs'), '// mine');

        $this->assertNotSame(0, $this->make('Payments', 'go'));
        $this->assertSame('// mine', $this->read('Payments/src/lib.rs'));

        $this->assertSame(0, $this->make('Payments', 'go', ['--force' => true]));
        $this->assertFileDoesNotExist(base_path('modules/Payments/src/lib.rs'));
        $this->assertStringNotContainsString('Payments', $this->read('.runtime/rust/src/modules.rs'));
        $this->assertStringContainsString('Payments', $this->read('.runtime/go/modules.go'));
    }

    public function test_it_refuses_an_unknown_language_and_options_for_php_modules()
    {
        $this->assertNotSame(0, $this->make('Payments', 'python'));
        $this->assertStringContainsString('python', $this->printed());

        foreach (['api', 'web', 'inertia', 'author-name'] as $option) {
            $this->assertNotSame(0, $this->make('Payments', 'rust', ["--{$option}" => $option === 'author-name' ? 'Someone' : true]));
            $this->assertStringContainsString("--{$option}", $this->printed());
        }
        $this->assertDirectoryDoesNotExist(base_path('modules/Payments'));
    }

    public function test_it_refuses_a_name_whose_address_belongs_to_every_api()
    {
        $this->assertNotSame(0, $this->make('Api', 'rust'));
        $this->assertStringContainsString('/api', $this->printed());
        $this->assertDirectoryDoesNotExist(base_path('modules/Api'));
    }

    public function test_a_new_module_answers_at_its_address_unless_it_is_plain()
    {
        foreach (['rust' => ['Payments', 'src/lib.rs'], 'go' => ['Blog', 'module.go']] as $language => [$name, $file]) {
            $this->make($name, $language);
            $this->assertStringContainsString('"/'.strtolower($name).'"', $this->read("{$name}/{$file}"));
            $this->make("{$name}Plain", $language, ['--plain' => true]);
            $this->assertStringNotContainsString('route', $this->read("{$name}Plain/{$file}"));
        }
        $this->assertStringContainsString('Modules::companion()', $this->read('.runtime/rust/src/modules.rs'));
        $this->assertStringContainsString('modules.Companion(', $this->read('.runtime/go/modules.go'));
    }

    public function test_the_language_defaults_to_php()
    {
        $this->assertSame(0, $this->make('Shop', 'PHP'));
        $this->assertFileExists(base_path('modules/Shop/composer.json'));
        $this->assertDirectoryDoesNotExist(base_path('modules/.runtime'));
    }

    public function test_a_generator_for_php_files_refuses_a_module_in_another_language()
    {
        $this->make('Payments', 'rust');

        $this->assertNotSame(0, $this->artisan('module:make-model', ['model' => 'Invoice', 'module' => 'Payments']));
        $this->assertStringContainsString('written in rust', $this->printed());
        $this->assertDirectoryDoesNotExist(base_path('modules/Payments/app'));
    }
}
