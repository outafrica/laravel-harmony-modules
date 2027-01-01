<?php

namespace Nwidart\Modules\Generators;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use Nwidart\Modules\Contracts\RepositoryInterface;
use Nwidart\Modules\Exceptions\CompanionNotConfigured;
use Nwidart\Modules\Module;
use Nwidart\Modules\Support\GeneratorRun;
use Nwidart\Modules\Support\Migrations\NameParser;
use Nwidart\Modules\Support\SharedLogin;
use Nwidart\Modules\Support\Stub;
use Nwidart\Modules\Support\Versions;

/**
 * Writes modules in Rust or Go, and the companion app that runs them.
 */
class CompanionGenerator
{
    public const LANGUAGES = ['rust', 'go'];

    /** How the comments in the stubs say to run a command: in a PHP main app, with artisan. */
    private const RUN = 'php artisan';

    /** What finds laravel-harmony in Cargo.toml or go.mod. */
    public const LOGIN_LINE = '~^\s*(?:require\s+)?(?:laravel-harmony = |github\.com/outafrica/laravel-harmony/go v)~m';

    private const LIST_START = '# Your modules. module:make and module:delete keep the lines up to the end mark.';

    private const LIST_END = '# End of your modules.';

    /** Names that Go does not allow as a package, or that the generated files already use. */
    private const GO_RESERVED = [
        'break', 'case', 'chan', 'const', 'continue', 'default', 'defer', 'else', 'fallthrough', 'for', 'func', 'go',
        'goto', 'if', 'import', 'interface', 'map', 'package', 'range', 'return', 'select', 'struct', 'switch', 'type', 'var',
        'init', 'internal', 'main', 'testdata', 'vendor',
        'all', 'context', 'db', 'error', 'laravel', 'modules', 'nil', 'schema', 'string',
    ];

    public function __construct(private string $language, private Filesystem $files) {}

    /**
     * Stop when the companion's list of modules cannot be changed, before anything else is.
     */
    public function check(): void
    {
        $path = $this->path('Cargo.toml');

        if ($this->language === 'rust' && $path !== null && $this->files->exists($path) && $this->list($this->files->get($path)) === null) {
            throw CompanionNotConfigured::list($path, self::LIST_START, self::LIST_END);
        }
    }

    /**
     * Write the files of a new module.
     */
    public function module(string $name, string $path, bool $plain): void
    {
        $table = Str::snake(Str::singular($name)).'_items';
        $migration = date('Y_m_d_His')."_create_{$table}_table";
        $replaces = [
            'name' => $name,
            'lower' => strtolower($name),
            'run' => self::RUN,
            'language' => $this->language,
            'table' => $table,
            'migration' => $migration,
            'go_package' => $this->goPackage($name),
            'login' => $this->login($path),
            // For the Vite files, which PHP modules share.
            'lower_name' => strtolower($name),
            'studly_name' => $name,
            'kebab_name' => Str::kebab($name),
            ...Versions::replacements(),
        ];

        // The app's Vite build takes the module's assets, as it does a PHP module's, and the companion
        // reads the app's manifest through its public folder.
        $assets = $plain ? [] : [
            'vite.config.js' => 'vite',
            'resources/assets/js/app.js' => 'assets/js/app',
            'resources/assets/sass/app.scss' => 'assets/sass/app',
        ];

        $files = ['module.json' => 'language-json'] + $assets + match ($this->language) {
            'rust' => [
                'Cargo.toml' => 'rust/cargo',
                'build.rs' => 'rust/build',
                'src/lib.rs' => $plain ? 'rust/lib-plain' : 'rust/lib',
                ...($plain ? [] : [
                    "database/migrations/{$migration}.rs" => 'rust/migration',
                    'database/seeders/mod.rs' => 'rust/seeders',
                ]),
            ],
            default => [
                'go.mod' => 'go/mod',
                'module.go' => $plain ? 'go/module-plain' : 'go/module',
                ...($plain ? [] : ['database/seeders/seeders.go' => 'go/seeders']),
            ],
        };

        foreach ($files as $file => $stub) {
            $this->write("{$path}/{$file}", (string) new Stub("/{$stub}.stub", $replaces));
        }

        if ($this->language === 'go' && ! $plain) {
            $this->migration($name, $path, "create_{$table}_table", $migration);
        }

        if ($this->language === 'rust' && $plain) {
            $this->write("{$path}/database/migrations/.gitkeep", '');
        }
    }

    /**
     * Write a migration into a module, from its name: create_posts_table creates the
     * table, add_slug_to_posts_table changes it, drop_posts_table drops it, and any
     * other name gets an empty migration. A Go module's migrations package lists it
     * in All. Returns a note for the developer, or null.
     *
     * @throws \InvalidArgumentException When the migration cannot be written.
     */
    public function migration(string $module, string $path, string $name, ?string $file = null): ?string
    {
        if (preg_match('/^[a-z][a-z0-9_]*$/', $name) !== 1) {
            throw new \InvalidArgumentException("The migration name [{$name}] must be snake_case, such as create_posts_table.");
        }

        $file ??= date('Y_m_d_His').'_'.$name;
        $parser = new NameParser($name);
        $kind = match (true) {
            $parser->getTableName() === null => 'plain',
            $parser->isCreate() => 'create',
            $parser->isAdd(), $parser->isDelete() => 'alter',
            $parser->isDrop() => 'drop',
            default => 'plain',
        };
        $folder = "{$path}/database/migrations";
        $replaces = ['name' => $module, 'run' => self::RUN, 'table' => (string) $parser->getTableName(), 'function' => Str::camel($name)];

        if ($this->language === 'rust') {
            $stub = $kind === 'create' ? 'rust/migration' : "rust/migration-{$kind}";
            $this->write("{$folder}/{$file}.rs", (string) new Stub("/{$stub}.stub", $replaces));

            return null;
        }

        $function = $replaces['function'];
        foreach ($this->files->glob("{$folder}/*.go") as $existing) {
            if (str_contains($this->files->get($existing), "func {$function}(")) {
                throw new \InvalidArgumentException("The module [{$module}] already has a migration function {$function}, in ".basename($existing).'. Give the migration another name.');
            }
        }

        $entry = "\t{Name: \"{$file}\", Run: {$function}, Down: {$function}Down},\n";
        $list = "{$folder}/migrations.go";
        $note = null;

        if (! $this->files->exists($list)) {
            $contents = (string) new Stub('/go/migrations.stub', ['name' => $module, 'run' => self::RUN, 'entry' => $entry]);
            $note = "Add func (Module) Migrations() []modules.Migration { return migrations.All } to module.go, with the imports \"modules/{$this->goPackage($module)}/database/migrations\" and modules \"github.com/outafrica/laravel-harmony-modules/go\", so that the module's migrations run and can be rolled back.";
        } else {
            $contents = $this->files->get($list);
            $start = strpos($contents, 'var All = []modules.Migration{');
            $end = $start === false ? false : strpos($contents, "\n}", $start);

            if ($end === false) {
                throw new \InvalidArgumentException("{$list} has no var All = []modules.Migration{...} to add the migration to. A module made with 0.1 lists db.Migration there: the CHANGELOG says how to move it to modules.Migration.");
            }

            $contents = substr_replace($contents, "\n".rtrim($entry, "\n"), $end, 0);
        }

        $this->write("{$folder}/{$file}.go", (string) new Stub("/go/migration-{$kind}.stub", $replaces));
        $this->write($list, $contents);

        return $note;
    }

    /**
     * The folders of the modules in this language, by name.
     *
     * @return array<string, string>
     */
    public function modules(RepositoryInterface $repository): array
    {
        return array_map(
            fn (Module $module) => $module->getPath(),
            collect($repository->all())
                ->filter(fn (Module $module) => $module->getLanguage() === $this->language)
                ->keyBy(fn (Module $module) => $module->getName())
                ->all(),
        );
    }

    /**
     * Make the companion run these modules, and create it if it is not there yet.
     *
     * @param  array<string, string>  $modules  The folders, by module name.
     */
    public function companion(array $modules): void
    {
        $folder = $this->path();

        if ($folder === null) {
            return;
        }

        ksort($modules);
        $replaces = Versions::replacements();
        $this->linkPublic($folder);

        [$manifest, $main] = $this->language === 'rust' ? ['Cargo.toml', 'src/main.rs'] : ['go.mod', 'main.go'];

        foreach (['.gitignore' => 'gitignore', $main => 'main'] as $file => $stub) {
            if (! $this->files->exists("{$folder}/{$file}")) {
                $this->write("{$folder}/{$file}", (string) new Stub("/companion/{$this->language}/{$stub}.stub", $replaces));
            }
        }

        $content = $this->files->exists("{$folder}/{$manifest}")
            ? $this->files->get("{$folder}/{$manifest}")
            : (string) new Stub('/companion/'.$this->language.($this->language === 'rust' ? '/cargo.stub' : '/mod.stub'), $replaces);

        $login = $this->login($folder) === '' ? 'modules' : 'modules-login';

        if ($this->language === 'rust') {
            $this->write("{$folder}/{$manifest}", $this->cargo($content, $folder, $modules));
            $this->write("{$folder}/src/modules.rs", (string) new Stub("/companion/rust/{$login}.stub", [
                'modules' => $this->lines($modules, fn (string $name) => "\n        .with(\"{$name}\", module_".strtolower($name)."::{$name}ServiceProvider)"),
            ]));

            return;
        }

        $this->write("{$folder}/{$manifest}", $this->goMod($content, $folder, $modules));
        $this->write("{$folder}/modules.go", (string) new Stub("/companion/go/{$login}.stub", [
            'imports' => $this->lines($modules, fn (string $name) => "\n\t\"modules/{$this->goPackage($name)}\""),
            'modules' => $modules === [] ? '' : $this->lines($modules, fn (string $name) => "\n\t\tmodules.Module{Name: \"{$name}\", Package: {$this->goPackage($name)}.New()},")."\n\t",
        ]));
    }

    /**
     * Whether the companion's public folder is the app's, so that Laravel Rust's and Laravel Go's
     * Vite helpers read the app's build manifest and hot file.
     */
    public function sharesPublic(): bool
    {
        $folder = $this->path();

        return $folder === null || realpath("{$folder}/public") === realpath(public_path());
    }

    /**
     * Link the companion's public folder to the app's. A link or a folder with files that is there
     * already is left alone.
     */
    private function linkPublic(string $folder): void
    {
        $link = "{$folder}/public";

        if (GeneratorRun::current()?->isDryRun() === true || is_link($link)) {
            return;
        }

        if (is_dir($link)) {
            if ((new \FilesystemIterator($link))->valid()) {
                return;
            }

            rmdir($link);
        }

        $this->files->ensureDirectoryExists($folder);

        if (! @symlink($this->relative($folder, public_path()), $link) && PHP_OS_FAMILY === 'Windows') {
            // A junction needs no special rights, unlike a symbolic link.
            exec('mklink /J '.escapeshellarg(str_replace('/', '\\', $link)).' '.escapeshellarg(str_replace('/', '\\', public_path())).' 2>NUL');
        }
    }

    /**
     * Write the project's versions (modules.versions) into the companion and the modules. Nothing
     * else in their manifests changes.
     *
     * @param  array<string, string>  $modules  The folders, by module name.
     */
    public function versions(array $modules): void
    {
        $file = $this->language === 'rust' ? 'Cargo.toml' : 'go.mod';
        $folders = array_values($modules);

        if (($companion = $this->path()) !== null) {
            $folders[] = $companion;
        }

        foreach ($folders as $folder) {
            if ($this->files->exists("{$folder}/{$file}")) {
                $this->write("{$folder}/{$file}", Versions::write($this->language, $this->files->get("{$folder}/{$file}")));
            }
        }
    }

    /**
     * Take a deleted module out of the companion, if there is one.
     */
    public function remove(string $name, RepositoryInterface $repository): void
    {
        $manifest = $this->path($this->language === 'rust' ? 'Cargo.toml' : 'go.mod');

        if ($manifest !== null && $this->files->exists($manifest)) {
            $this->companion(array_diff_key($this->modules($repository), [$name => true]));
        }
    }

    /**
     * Put the modules in Cargo.toml, between the two marks.
     *
     * @param  array<string, string>  $modules
     */
    private function cargo(string $content, string $folder, array $modules): string
    {
        // A companion made before 0.5 takes this package from vendor: it moves to crates.io with the modules.
        $content = Versions::packages('rust', $content);
        $list = $this->list($content) ?? throw CompanionNotConfigured::list("{$folder}/Cargo.toml", self::LIST_START, self::LIST_END);
        $lines = $this->lines($modules, fn (string $name, string $path) => 'module-'.strtolower($name)." = { path = \"{$this->relative($folder, $path)}\" }\n");

        return substr_replace($content, $this->login($folder).$lines, ...$list);
    }

    /**
     * Where the modules are in Cargo.toml: the offset and length of what is between the marks.
     *
     * @return array{int, int}|null
     */
    private function list(string $content): ?array
    {
        $start = strpos($content, self::LIST_START."\n");

        if ($start === false) {
            return null;
        }

        $start += strlen(self::LIST_START) + 1;
        $end = strpos($content, self::LIST_END, $start);

        return $end === false ? null : [$start, $end - $start];
    }

    /**
     * Put the modules in go.mod. Go moves the lines around, so ours are known by their path, modules/<name>.
     *
     * @param  array<string, string>  $modules
     */
    private function goMod(string $content, string $folder, array $modules): string
    {
        // A companion made before 0.5 takes this package from vendor: it moves to the Go proxy with the modules.
        $content = Versions::packages('go', $content);
        // Ours: the modules, by their path modules/<name>, and laravel-harmony, which login() adds back when it's installed.
        $content = rtrim((string) preg_replace('/^\s*(?:require\s+|replace\s+)?(?:modules\/\w+ (?:v0\.0\.0|=>)|github\.com\/outafrica\/laravel-harmony\/go v\S+\s*$).*\n?/m', '', $content))."\n";
        // Companions made with 0.1 used our version of Laravel Go for rollbacks. The released one is enough now.
        $content = (string) preg_replace('/^[ \t]*(?:\/\/ No release of Laravel Go has Down yet|(?:replace[ \t]+)?go\.laravel\.com => github\.com\/outafrica\/go-framework ).*\n/m', '', $content);

        return $content.$this->login($folder).$this->lines($modules, fn (string $name, string $path) => "\nrequire modules/{$this->goPackage($name)} v0.0.0\n"
            ."\nreplace modules/{$this->goPackage($name)} => {$this->relative($folder, $path)}\n");
    }

    /**
     * The lines that add laravel-harmony to the Cargo.toml or go.mod in a folder, if it is installed.
     */
    private function login(string $folder): string
    {
        $library = SharedLogin::library($this->language);

        if ($library === null) {
            return '';
        }

        $version = Versions::get($this->language === 'rust' ? 'laravel-harmony' : 'laravel-harmony-go');

        if ($version === '') {
            throw new \RuntimeException('Cannot tell which version of outafrica/laravel-harmony is installed: its rust/Cargo.toml names none.');
        }

        return $this->language === 'rust'
            ? "laravel-harmony = { version = \"{$version}\", features = [\"redis\"] }\n"
            : "\nrequire github.com/outafrica/laravel-harmony/go {$version}\n";
    }

    private function goPackage(string $name): string
    {
        $package = strtolower($name);

        return in_array($package, self::GO_RESERVED, true) ? "{$package}module" : $package;
    }

    /**
     * @param  array<string, string>  $modules
     * @param  callable(string, string): string  $line
     */
    private function lines(array $modules, callable $line): string
    {
        return implode('', array_map($line, array_keys($modules), $modules));
    }

    /**
     * The companion's folder or a file in it, or null when the config has no folder.
     */
    private function path(?string $file = null): ?string
    {
        $path = config("modules.companions.{$this->language}.path");

        return is_string($path) && $path !== '' ? rtrim($path, '/').($file === null ? '' : "/{$file}") : null;
    }

    /**
     * The path from one folder to another, so that the app can move as a whole.
     */
    private function relative(string $from, string $to): string
    {
        $from = explode('/', trim(GeneratorRun::normalizePath($from), '/'));
        $to = explode('/', trim(GeneratorRun::normalizePath($to), '/'));

        while ($from !== [] && $to !== [] && $from[0] === $to[0]) {
            array_shift($from);
            array_shift($to);
        }

        return str_repeat('../', count($from)).implode('/', $to);
    }

    /**
     * Write a file unless it already holds this.
     */
    private function write(string $path, string $contents): void
    {
        if ($this->files->exists($path) && $this->files->get($path) === $contents) {
            return;
        }

        if (GeneratorRun::current()?->isDryRun() !== true) {
            $this->files->ensureDirectoryExists(dirname($path));
        }

        (new FileGenerator($path, $contents, $this->files))->withFileOverwrite(true)->generate();
    }
}
