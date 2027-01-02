<?php

namespace Nwidart\Modules\Support;

use Composer\InstalledVersions;
use Nwidart\Modules\Contracts\RepositoryInterface;
use Nwidart\Modules\Module;

/**
 * The one version of Rust, Go and each Laravel that every module in a language uses: the config
 * key modules.versions. A module that asks for another one stops the build of its companion, which
 * would otherwise compile two copies of Laravel Rust, or move every Go module to the newer Laravel Go.
 *
 * The same holds for this package's Rust crate and laravel-harmony's, whose versions are the installed
 * ones: two copies of a crate have types that don't match, so the build fails. Their Go packages are
 * only written, not checked, as Go builds one version of each package whatever the modules ask for.
 */
final class Versions
{
    /** The versions this release of the package is tested with. */
    public const DEFAULTS = ['rust' => '1.99', 'laravel-rust' => '0.7', 'go' => '1.27', 'laravel-go' => 'v0.7.0'];

    /** The versions in the manifest of each language. */
    private const KEYS = [
        'rust' => ['rust', 'laravel-rust', 'laravel-harmony-modules', 'laravel-harmony'],
        'go' => ['go', 'laravel-go', 'laravel-harmony-modules-go', 'laravel-harmony-go'],
    ];

    /** The versions that are written but not checked. */
    private const UNCHECKED = ['laravel-harmony-modules-go', 'laravel-harmony-go'];

    /** The Composer package that each package version comes from. */
    private const PACKAGES = [
        'laravel-harmony-modules' => 'outafrica/laravel-harmony-modules',
        'laravel-harmony-modules-go' => 'outafrica/laravel-harmony-modules',
        'laravel-harmony' => 'outafrica/laravel-harmony',
        'laravel-harmony-go' => 'outafrica/laravel-harmony',
    ];

    /** The Go package of each package version, whose replace lines into vendor are the old way to require it. */
    private const GO_PACKAGES = [
        'laravel-harmony-modules-go' => 'github.com/outafrica/laravel-harmony-modules/go',
        'laravel-harmony-go' => 'github.com/outafrica/laravel-harmony/go',
    ];

    /** How each version is written in a manifest: what is before it, the version, and what is after it. */
    private const PATTERNS = [
        'rust' => '/^([ \t]*rust-version[ \t]*=[ \t]*")([^"\n]*)(")/m',
        'laravel-rust' => '/^([ \t]*laravel-rust[ \t]*=[ \t]*(?:\{[^}\n]*?\bversion[ \t]*=[ \t]*)?")([^"\n]*)(")/m',
        'go' => '/^(go[ \t]+)(\S+)()/m',
        'laravel-go' => '/^([ \t]*(?:require[ \t]+)?go\.laravel\.com[ \t]+)(v\S+)()/m',
        'laravel-harmony-modules' => '/^([ \t]*laravel-harmony-modules[ \t]*=[ \t]*(?:\{[^}\n]*?\bversion[ \t]*=[ \t]*)?")([^"\n]*)(")/m',
        'laravel-harmony' => '/^([ \t]*laravel-harmony[ \t]*=[ \t]*(?:\{[^}\n]*?\bversion[ \t]*=[ \t]*)?")([^"\n]*)(")/m',
        'laravel-harmony-modules-go' => '/^([ \t]*(?:require[ \t]+)?github\.com\/outafrica\/laravel-harmony-modules\/go[ \t]+)(v\S+)()/m',
        'laravel-harmony-go' => '/^([ \t]*(?:require[ \t]+)?github\.com\/outafrica\/laravel-harmony\/go[ \t]+)(v\S+)()/m',
    ];

    /** A crate taken from a folder, as companions and modules made before 0.5 took these two from vendor. */
    private const FOLDERS = [
        'laravel-harmony-modules' => '/^([ \t]*laravel-harmony-modules[ \t]*=[ \t]*)\{([^}\n]*)\}/m',
        'laravel-harmony' => '/^([ \t]*laravel-harmony[ \t]*=[ \t]*)\{([^}\n]*)\}/m',
    ];

    /** What each version is called in a manifest. */
    private const NAMES = [
        'rust' => 'rust-version', 'laravel-rust' => 'laravel-rust', 'go' => 'go', 'laravel-go' => 'go.laravel.com',
        'laravel-harmony-modules' => 'laravel-harmony-modules', 'laravel-harmony' => 'laravel-harmony',
        'laravel-harmony-modules-go' => 'github.com/outafrica/laravel-harmony-modules/go', 'laravel-harmony-go' => 'github.com/outafrica/laravel-harmony/go',
    ];

    /**
     * The project's version of one of: rust, laravel-rust, go, laravel-go, and, as a Cargo or Go
     * requirement, laravel-harmony-modules, laravel-harmony, laravel-harmony-modules-go and
     * laravel-harmony-go. An empty string for laravel-harmony when it isn't installed.
     */
    public static function get(string $key): string
    {
        $version = config("modules.versions.{$key}");

        if (is_string($version) && $version !== '') {
            return $version;
        }

        if (! isset(self::PACKAGES[$key])) {
            return self::DEFAULTS[$key];
        }

        $installed = self::installed(self::PACKAGES[$key]);

        if ($installed === null) {
            return '';
        }

        return isset(self::GO_PACKAGES[$key]) ? "v{$installed}" : (string) self::range($installed);
    }

    /**
     * The version of a package's Rust crate, such as 0.5.0, which its Go package shares: from its
     * rust/Cargo.toml, as a checkout of a branch has no released version, or else from Composer.
     */
    public static function installed(string $package): ?string
    {
        $path = $package === 'outafrica/laravel-harmony-modules'
            ? dirname(__DIR__, 2)
            : (InstalledVersions::isInstalled($package) ? InstalledVersions::getInstallPath($package) : null);

        if ($path === null) {
            return null;
        }

        $cargo = "{$path}/rust/Cargo.toml";

        if (is_file($cargo) && preg_match('/^\[package\][^\[]*?^version[ \t]*=[ \t]*"(\d+\.\d+\.\d+)"/ms', (string) file_get_contents($cargo), $match) === 1) {
            return $match[1];
        }

        $pretty = InstalledVersions::isInstalled($package) ? ltrim((string) InstalledVersions::getPrettyVersion($package), 'v') : '';

        return preg_match('/^\d+\.\d+\.\d+$/', $pretty) === 1 ? $pretty : null;
    }

    /**
     * The versions, for the stubs of manifests.
     *
     * @return array<string, string>
     */
    public static function replacements(): array
    {
        return [
            'rust_version' => self::get('rust'),
            'laravel_rust' => self::get('laravel-rust'),
            'go_version' => self::get('go'),
            'laravel_go' => self::get('laravel-go'),
            'modules_rust' => self::get('laravel-harmony-modules'),
            'modules_go' => self::get('laravel-harmony-modules-go'),
        ];
    }

    /**
     * What the companion in a folder and the modules in its language ask for that is not the
     * project's: one line for each.
     *
     * @return array<int, string>
     */
    public static function check(string $language, string $companion, RepositoryInterface $repository): array
    {
        $file = $language === 'rust' ? 'Cargo.toml' : 'go.mod';
        $manifests = ['The companion' => "{$companion}/{$file}"];

        /** @var Module $module */
        foreach ($repository->all() as $module) {
            if ($module->getLanguage() === $language) {
                $manifests["Module [{$module->getName()}]"] = $module->getPath()."/{$file}";
            }
        }

        $lines = [];

        foreach ($manifests as $owner => $path) {
            if (is_file($path)) {
                foreach (self::differences($language, (string) file_get_contents($path)) as $difference) {
                    $lines[] = "{$owner} {$difference}";
                }
            }
        }

        return $lines;
    }

    /**
     * What a manifest asks for that is not the project's.
     *
     * @return array<int, string>
     */
    public static function differences(string $language, string $manifest): array
    {
        $differences = [];

        foreach (self::KEYS[$language] ?? [] as $key) {
            if (in_array($key, self::UNCHECKED, true) || self::get($key) === '') {
                continue;
            }

            $source = isset(self::PACKAGES[$key]) ? 'the installed '.self::PACKAGES[$key] : "modules.versions.{$key}";
            preg_match_all(self::PATTERNS[$key], $manifest, $matches);

            foreach ($matches[2] as $version) {
                if (! self::matches($key, $version)) {
                    $differences[] = 'asks for '.self::NAMES[$key]." {$version}, but this project uses ".self::get($key)." ({$source}).";
                }
            }

            if (isset(self::FOLDERS[$key]) && preg_match_all(self::FOLDERS[$key], $manifest, $matches) > 0) {
                foreach ($matches[2] as $inside) {
                    if (preg_match('/\bpath[ \t]*=/', $inside) === 1 && preg_match('/\bversion[ \t]*=/', $inside) !== 1) {
                        $differences[] = 'takes '.self::NAMES[$key].' from a folder, but this project uses version '.self::get($key).' from crates.io.';
                    }
                }
            }
        }

        return $differences;
    }

    /**
     * The manifest with the project's versions in place of the ones it has. Nothing else changes.
     */
    public static function write(string $language, string $manifest): string
    {
        return self::rewrite(self::KEYS[$language] ?? [], $manifest);
    }

    /**
     * The manifest with the installed versions of this package and laravel-harmony in place of the
     * ones it has, or of the folders it takes them from. The other versions stay.
     */
    public static function packages(string $language, string $manifest): string
    {
        return self::rewrite(array_intersect(self::KEYS[$language] ?? [], array_keys(self::PACKAGES)), $manifest);
    }

    /**
     * @param  array<int, string>  $keys
     */
    private static function rewrite(array $keys, string $manifest): string
    {
        foreach ($keys as $key) {
            $version = self::get($key);

            if ($version === '') {
                continue;
            }

            if (isset(self::FOLDERS[$key])) {
                // { path = "..." } becomes "0.5", and { path = "...", features = [...] } becomes { version = "0.5", features = [...] }.
                $manifest = (string) preg_replace_callback(self::FOLDERS[$key], function (array $match) use ($version) {
                    if (preg_match('/\bpath[ \t]*=/', $match[2]) !== 1 || preg_match('/\bversion[ \t]*=/', $match[2]) === 1) {
                        return $match[0];
                    }

                    $inside = trim((string) preg_replace('/\bpath[ \t]*=[ \t]*"[^"\n]*"/', "version = \"{$version}\"", $match[2]));

                    return $match[1].($inside === "version = \"{$version}\"" ? "\"{$version}\"" : "{ {$inside} }");
                }, $manifest);
            }

            if (isset(self::GO_PACKAGES[$key])) {
                // The replace lines into vendor that companions and modules made before 0.5 had. Others are the developer's own.
                $package = preg_quote(self::GO_PACKAGES[$key], '/');
                $manifest = (string) preg_replace('/^[ \t]*(?:replace[ \t]+)?'.$package.'(?:[ \t]+v\S+)?[ \t]+=>[ \t]+\S*vendor\/outafrica\/[\w-]+\/go[ \t]*\n?/m', '', $manifest);
            }

            $manifest = (string) preg_replace_callback(self::PATTERNS[$key], fn (array $match) => $match[1].$version.$match[3], $manifest);
        }

        return $manifest;
    }

    /**
     * Whether a version is the project's. Cargo takes "0.3", "^0.3" and "0.3.2" from the same range,
     * so a Laravel Rust version matches when its range is the project's. Go has no ranges.
     */
    private static function matches(string $key, string $version): bool
    {
        if (! in_array($key, ['laravel-rust', 'laravel-harmony-modules', 'laravel-harmony'], true)) {
            return $version === self::get($key);
        }

        $range = self::range($version);

        return $range !== null && $range === self::range(self::get($key));
    }

    /**
     * The range of a Cargo version requirement written as a plain or caret version: "0.3" for
     * 0.3.x, "1" for 1.x. Null for any other kind of requirement.
     */
    public static function range(string $requirement): ?string
    {
        if (preg_match('/^\^?(\d+)(?:\.(\d+))?(?:\.\d+)?$/', trim($requirement), $match) !== 1) {
            return null;
        }

        return $match[1] === '0' && isset($match[2]) ? "0.{$match[2]}" : $match[1];
    }
}
