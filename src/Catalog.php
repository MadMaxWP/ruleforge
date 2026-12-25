<?php

namespace Ruleforge;

/** What the extension knows: variables, actions, how heavy they are. */
class Catalog
{
    public const ACTIONS = ['edit', 'move', 'createaccount', 'autocreateaccount', 'delete', 'upload', 'stashupload'];

    /** from this cost on a variable needs the database or the parser */
    public const HEAVY = 3;

    private static function data(): array
    {
        static $data = null;
        if ($data === null) {
            $data = json_decode(file_get_contents(__DIR__ . '/../data/variables.json'), true);
            $data['variables'] = array_column($data['variables'], null, 'name');
        }
        return $data;
    }

    /** @return array<string, array> */
    public static function variables(): array
    {
        return self::data()['variables'];
    }

    /** old names work too */
    public static function variable(string $name): ?array
    {
        return self::variables()[self::deprecated()[$name] ?? $name] ?? null;
    }

    /** @return array<string, string> old name => new name */
    public static function deprecated(): array
    {
        return self::data()['deprecated'];
    }

    public static function removed(string $name): bool
    {
        return in_array($name, self::data()['removed'], true);
    }

    public static function reserved(string $name): bool
    {
        return self::variable($name) || self::removed($name)
            || isset(Evaluator::ARGS[$name]) || in_array($name, Tokenizer::KEYWORDS, true);
    }

    /** closest known word, for "did you mean" */
    public static function closest(string $word, array $words): ?string
    {
        $best = null;
        $least = max(2, intdiv(strlen($word), 4)) + 1;
        foreach ($words as $known) {
            $distance = levenshtein($word, $known);
            if ($distance < $least) {
                [$best, $least] = [$known, $distance];
            }
        }
        return $best;
    }
}
