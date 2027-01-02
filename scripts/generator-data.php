<?php

/**
 * Writes resources/generator.json: what module:make in a Rust or Go main app needs from PHP to write
 * the same files as PHP's module:make, without PHP.
 *
 * - versions: Versions::DEFAULTS, the versions new modules get.
 * - go_reserved: the names Go doesn't allow as a package, from CompanionGenerator.
 * - singular: Doctrine Inflector's English rules for singular nouns, which Str::singular() uses for the
 *   table of a new module's first migration. Rust and Go apply them in the same order: uninflected,
 *   irregular, then the first rule whose pattern matches. Patterns are case-insensitive, and
 *   replacements use ${1} for a group. Neither Rust's nor Go's regex has lookbehind, so a pattern
 *   that ends with one has it as "unless": the rule is skipped when the word matches that too.
 *
 * Run it after updating doctrine/inflector or changing either constant, then scripts/sync-stubs.sh.
 * CI fails when the file differs.
 */

use Doctrine\Inflector\Rules\English\Inflectible;
use Doctrine\Inflector\Rules\English\Uninflected;
use Nwidart\Modules\Generators\CompanionGenerator;
use Nwidart\Modules\Support\Versions;

require __DIR__.'/../vendor/autoload.php';

function check(string $pattern): string
{
    if (preg_match('/\(\?[<=!]/', $pattern) === 1) {
        fwrite(STDERR, "Rust and Go can't read the lookaround in {$pattern}: teach scripts/generator-data.php to turn it into \"unless\".\n");
        exit(1);
    }

    return $pattern;
}

$rules = [];
foreach (Inflectible::getSingular() as $transformation) {
    $pattern = $transformation->getPattern()->getPattern();
    $unless = null;
    if (preg_match('/^(.*)\(\?<!([^()]+)\)\$$/', $pattern, $match) === 1) {
        [$pattern, $unless] = ["{$match[1]}\$", "{$match[2]}\$"];
    }
    $rules[] = array_filter([
        'pattern' => check($pattern),
        'replacement' => preg_replace('/\\\\(\d)/', '\${$1}', $transformation->getReplacement()),
        'unless' => $unless,
    ], fn ($value) => $value !== null);
}

$irregular = [];
foreach (Inflectible::getIrregular() as $substitution) {
    // The singular ruleset flips them: the plural becomes the singular.
    $irregular[strtolower($substitution->getTo()->getWord())] = $substitution->getFrom()->getWord();
}

$data = [
    'versions' => Versions::DEFAULTS,
    'go_reserved' => (new ReflectionClassConstant(CompanionGenerator::class, 'GO_RESERVED'))->getValue(),
    'singular' => [
        'uninflected' => array_map(fn ($pattern) => check($pattern->getPattern()), iterator_to_array(Uninflected::getSingular(), false)),
        'irregular' => $irregular,
        'rules' => $rules,
    ],
];

file_put_contents(__DIR__.'/../resources/generator.json', json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
