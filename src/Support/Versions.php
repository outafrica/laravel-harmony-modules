<?php

namespace Nwidart\Modules\Support;

use Nwidart\Modules\Contracts\RepositoryInterface;
use Nwidart\Modules\Module;

/**
 * The one version of Rust, Go and each Laravel that every module in a language uses: the config
 * key modules.versions. A module that asks for another one stops the build of its companion, which
 * would otherwise compile two copies of Laravel Rust, or move every Go module to the newer Laravel Go.
 */
final class Versions
{
    /** The versions this release of the package is tested with. */
    public const DEFAULTS = ['rust' => '1.99', 'laravel-rust' => '0.3', 'go' => '1.27', 'laravel-go' => 'v0.5.0'];

    /** The versions in the manifest of each language. */
    private const KEYS = ['rust' => ['rust', 'laravel-rust'], 'go' => ['go', 'laravel-go']];

    /** How each version is written in a manifest: what is before it, the version, and what is after it. */
    private const PATTERNS = [
        'rust' => '/^([ \t]*rust-version[ \t]*=[ \t]*")([^"\n]*)(")/m',
        'laravel-rust' => '/^([ \t]*laravel-rust[ \t]*=[ \t]*(?:\{[^}\n]*?\bversion[ \t]*=[ \t]*)?")([^"\n]*)(")/m',
        'go' => '/^(go[ \t]+)(\S+)()/m',
        'laravel-go' => '/^([ \t]*(?:require[ \t]+)?go\.laravel\.com[ \t]+)(v\S+)()/m',
    ];

    /** What each version is called in a manifest. */
    private const NAMES = ['rust' => 'rust-version', 'laravel-rust' => 'laravel-rust', 'go' => 'go', 'laravel-go' => 'go.laravel.com'];

    /**
     * The project's version of one of: rust, laravel-rust, go, laravel-go.
     */
    public static function get(string $key): string
    {
        $version = config("modules.versions.{$key}");

        return is_string($version) && $version !== '' ? $version : self::DEFAULTS[$key];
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
            preg_match_all(self::PATTERNS[$key], $manifest, $matches);

            foreach ($matches[2] as $version) {
                if (! self::matches($key, $version)) {
                    $differences[] = 'asks for '.self::NAMES[$key]." {$version}, but this project uses ".self::get($key)." (modules.versions.{$key}).";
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
        foreach (self::KEYS[$language] ?? [] as $key) {
            $manifest = (string) preg_replace_callback(self::PATTERNS[$key], fn (array $match) => $match[1].self::get($key).$match[3], $manifest);
        }

        return $manifest;
    }

    /**
     * Whether a version is the project's. Cargo takes "0.3", "^0.3" and "0.3.2" from the same range,
     * so a Laravel Rust version matches when its range is the project's. Go has no ranges.
     */
    private static function matches(string $key, string $version): bool
    {
        if ($key !== 'laravel-rust') {
            return $version === self::get($key);
        }

        $range = self::range($version);

        return $range !== null && $range === self::range(self::get($key));
    }

    /**
     * The range of a Cargo version requirement written as a plain or caret version: "0.3" for
     * 0.3.x, "1" for 1.x. Null for any other kind of requirement.
     */
    private static function range(string $requirement): ?string
    {
        if (preg_match('/^\^?(\d+)(?:\.(\d+))?(?:\.\d+)?$/', trim($requirement), $match) !== 1) {
            return null;
        }

        return $match[1] === '0' && isset($match[2]) ? "0.{$match[2]}" : $match[1];
    }
}
