<?php

namespace Ruleforge;

/** Runs a filter on a set of variables, the way FilterEvaluator of the extension does. */
class Evaluator
{
    public const KEYWORDS = [
        'in' => 1, 'like' => 1, 'matches' => 1, 'contains' => 1, 'rlike' => 1, 'irlike' => 1, 'regex' => 1,
    ];

    /** least and most arguments of every function */
    public const ARGS = [
        'lcase' => [1, 1], 'ucase' => [1, 1], 'length' => [1, 1], 'strlen' => [1, 1],
        'string' => [1, 1], 'int' => [1, 1], 'float' => [1, 1], 'bool' => [1, 1],
        'norm' => [1, 1], 'ccnorm' => [1, 1], 'sanitize' => [1, 1],
        'ccnorm_contains_any' => [2, INF], 'ccnorm_contains_all' => [2, INF],
        'specialratio' => [1, 1], 'rmspecials' => [1, 1], 'rmdoubles' => [1, 1], 'rmwhitespace' => [1, 1],
        'count' => [1, 2], 'rcount' => [1, 2], 'ircount' => [1, 2], 'get_matches' => [2, 2],
        'ip_in_range' => [2, 2], 'ip_in_ranges' => [2, INF],
        'contains_any' => [2, INF], 'contains_all' => [2, INF], 'equals_to_any' => [2, INF],
        'substr' => [2, 3], 'strpos' => [2, 3], 'str_replace' => [3, 3], 'str_replace_regexp' => [3, 3],
        'rescape' => [1, 1], 'set' => [2, 2], 'set_var' => [2, 2],
    ];

    private const MAX_TEXT = 8_000_000;

    public int $conditions = 0;
    /** @var array<int, Value> result of every part that was looked at, by object id */
    public array $seen = [];
    /** @var array<string, true> variables the filter asked for that nobody gave */
    public array $missing = [];

    /** @var array<string, Value> */
    private array $vars = [];
    /** @var array<string, Value> */
    private array $cache = [];
    private float $deadline;

    public function __construct(array $vars, float $seconds = 2.0)
    {
        foreach ($vars as $name => $value) {
            $this->vars[Catalog::deprecated()[$name] ?? $name] = Value::from($value);
        }
        $this->deadline = microtime(true) + $seconds;
        // anybody can type a regex here, so keep a bad one from hogging the server
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '300000');
    }

    public function matches(?Node $root): bool
    {
        return $root && $this->run($root)->bool();
    }

    public function run(Node $node): Value
    {
        if (microtime(true) > $this->deadline) {
            throw new RunError('error-too-slow', $node->start);
        }
        $value = $this->evaluate($node);
        $this->seen[spl_object_id($node)] = $value;
        return $value;
    }

    private function evaluate(Node $node): Value
    {
        $kids = $node->children;
        switch ($node->type) {
            case 'atom':
                return $node->isVar() ? $this->variable($node->name()) : Value::from($node->value());
            case 'array':
                return new Value('array', array_map($this->run(...), $kids));
            case 'statements':
                foreach ($kids as $kid) {
                    $last = $this->run($kid);
                }
                return $last;
            case 'assign':
                return $this->vars[$node->name()] = $this->run($kids[0]);
            case 'assignindex':
            case 'append':
                return $this->assignInside($node);
            case 'if':
                if ($this->run($kids[0])->bool()) {
                    return $this->run($kids[1]);
                }
                return $kids[2] ? $this->run($kids[2]) : new Value('null');
            case 'logic':
                $left = $this->run($kids[0]);
                if ($node->op === '&' && !$left->bool() || $node->op === '|' && $left->bool()) {
                    return $left;
                }
                $right = $this->run($kids[1])->bool();
                return new Value('bool', $node->op === '^' ? $left->bool() !== $right : $right);
            case 'not':
                $value = $this->run($kids[0]);
                return $value->type === 'undefined' ? $value : new Value('bool', !$value->bool());
            case 'call':
                return $this->call($node, array_map($this->run(...), $kids));
        }

        $a = $this->run($kids[0]);
        if ($node->type === 'unary') {
            return $node->op === '-' ? $a->minus() : $a;
        }
        $b = $this->run($kids[1]);
        if (in_array($node->type, ['compare', 'keyword'], true)) {
            $this->conditions++;
        }
        if ($node->type === 'keyword') {
            $value = $this->keyword($node, $a->undefined() ? '' : $a->string(), $b->undefined() ? '' : $b->string());
            return $a->undefined() || $b->undefined() ? new Value('undefined') : new Value('bool', $value);
        }
        if (in_array($node->op, ['/', '%'], true) && $b->type !== 'undefined' && ($node->op === '/' ? (float)$b->number() === 0.0 : (int)$b->number() === 0)) {
            throw new RunError('error-divide-by-zero', $node->start);
        }
        if ($a->type === 'undefined' || $b->type === 'undefined') {
            return new Value('undefined');
        }
        return match ($node->type) {
            'compare' => new Value('bool', $this->compare($node->op, $a, $b)),
            'sum' => $this->sum($node, $a, $b),
            'mul' => Value::from(match ($node->op) {
                '*' => $a->number() * $b->number(),
                '/' => $a->number() / $b->number(),
                '%' => (int)$a->number() % (int)$b->number(),
            }),
            'pow' => Value::from($a->number() ** $b->number()),
            'index' => $this->item($node, $a, $b->int()),
        };
    }

    private function variable(string $name): Value
    {
        $name = Catalog::deprecated()[$name] ?? $name;
        if (isset($this->vars[$name])) {
            return $this->vars[$name];
        }
        if (Catalog::variable($name)) {
            // the extension reads a variable that isn't set as null
            $this->missing[$name] = true;
            return new Value('null');
        }
        return new Value('undefined');
    }

    private function item(Node $node, Value $list, int $index): Value
    {
        if ($list->type !== 'array') {
            throw new RunError('error-not-a-list', $node->start);
        }
        if ($index < 0 || $index >= count($list->data)) {
            throw new RunError('error-no-such-item', $node->start, [$index, count($list->data)]);
        }
        return $list->data[$index];
    }

    private function assignInside(Node $node): Value
    {
        $list = $this->variable($node->name());
        $value = $this->run($node->children[count($node->children) - 1]);
        if ($list->type === 'undefined') {
            return $value;
        }
        if ($list->type !== 'array') {
            throw new RunError('error-not-a-list', $node->start);
        }
        $data = $list->data;
        if ($node->type === 'append') {
            $data[] = $value;
        } else {
            $index = $this->run($node->children[0])->int();
            $this->item($node, $list, $index);
            $data[$index] = $value;
        }
        $this->vars[$node->name()] = new Value('array', $data);
        return $value;
    }

    private function sum(Node $node, Value $a, Value $b): Value
    {
        if ($node->op === '-') {
            return Value::from($a->number() - $b->number());
        }
        if ($a->type === 'string' || $b->type === 'string') {
            return new Value('string', $this->small($node, $a->string() . $b->string()));
        }
        if ($a->type === 'array' && $b->type === 'array') {
            return new Value('array', [...$a->data, ...$b->data]);
        }
        return Value::from($a->number() + $b->number());
    }

    private function small(Node $node, string $text): string
    {
        if (strlen($text) > self::MAX_TEXT) {
            throw new RunError('error-too-big', $node->start);
        }
        return $text;
    }

    private function compare(string $op, Value $a, Value $b): bool
    {
        return match ($op) {
            '=', '==' => $a->equals($b),
            '!=' => !$a->equals($b),
            '===' => $a->equals($b, true),
            '!==' => !$a->equals($b, true),
            '<' => $a->string() < $b->string(),
            '>' => $a->string() > $b->string(),
            '<=' => $a->string() <= $b->string(),
            '>=' => $a->string() >= $b->string(),
        };
    }

    private function keyword(Node $node, string $a, string $b): bool
    {
        switch ($node->op) {
            case 'in':
                return $a !== '' && $b !== '' && str_contains($b, $a);
            case 'contains':
                return $a !== '' && $b !== '' && str_contains($a, $b);
            case 'like':
            case 'matches':
                $glob = strtr(preg_quote($b, '#'), [
                    '\*' => '.*', '\+' => '\+', '\-' => '\-', '\.' => '\.', '\?' => '.',
                    '\[' => '[', '\[\!' => '[^', '\\' => '\\\\', '\]' => ']',
                ]);
                return (bool)@preg_match("#^$glob$#u", $a);
            default:
                return (bool)$this->regex($node, $b, $node->op === 'irlike', static fn ($regex) => @preg_match($regex, $a));
        }
    }

    private function regex(Node $node, string $pattern, bool $ignoreCase, callable $run): mixed
    {
        $result = $run(Regex::delimit($pattern, $ignoreCase));
        if ($result === false || $result === null) {
            throw new RunError(
                preg_last_error() === PREG_BACKTRACK_LIMIT_ERROR ? 'error-regex-slow' : 'error-regex',
                $node->start,
                [$pattern]
            );
        }
        return $result;
    }

    /** @param Value[] $args */
    private function call(Node $node, array $args): Value
    {
        $name = $node->op;
        if (!isset(self::ARGS[$name])) {
            throw new RunError('error-unknown-function', $node->start, [$name]);
        }
        $least = self::ARGS[$name][0];
        if (count($args) < $least) {
            throw new RunError('error-few-arguments', $node->start, [$name, $least, count($args)]);
        }
        if ($name === 'set' || $name === 'set_var') {
            $this->conditions++;
            return $this->vars[strtolower($args[0]->string())] = $args[1];
        }

        // strlen is another name for length, the extension counts both once
        $key = ($name === 'strlen' ? 'length' : $name) . hash('xxh128', serialize($args), true);
        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }
        $this->conditions++;
        $undefined = false;
        foreach ($args as $i => $arg) {
            if ($arg->undefined()) {
                $undefined = true;
                $args[$i] = new Value('null');
            }
        }
        $value = $this->func($node, $name, $args);
        return $this->cache[$key] = $undefined ? new Value('undefined') : Value::from($value);
    }

    /** @param Value[] $args */
    private function func(Node $node, string $name, array $args): mixed
    {
        $first = $args[0];
        $text = $first->string();
        $words = array_map(static fn (Value $arg) => $arg->string(), array_slice($args, 1));

        switch ($name) {
            case 'lcase':
                return mb_strtolower($text);
            case 'ucase':
                return mb_strtoupper($text);
            case 'length':
            case 'strlen':
                return $first->type === 'array' ? count($first->data) : mb_strlen($text);
            case 'string':
                return $text;
            case 'int':
                return $first->int();
            case 'float':
                return $first->type === 'array' ? (float)count($first->data) : (float)$first->data;
            case 'bool':
                return $first->bool();
            case 'ccnorm':
                return self::ccnorm(html_entity_decode($text, ENT_QUOTES, 'UTF-8'));
            case 'norm':
                return self::norm($text);
            case 'sanitize':
                return html_entity_decode(html_entity_decode($text, ENT_QUOTES, 'UTF-8'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            case 'contains_any':
                return self::contains($text, $words, true);
            case 'contains_all':
                return self::contains($text, $words, false);
            case 'ccnorm_contains_any':
                return self::contains(self::ccnorm($text), array_map(self::ccnorm(...), $words), true);
            case 'ccnorm_contains_all':
                return self::contains(self::ccnorm($text), array_map(self::ccnorm(...), $words), false);
            case 'equals_to_any':
                foreach (array_slice($args, 1) as $other) {
                    if ($first->equals($other, true)) {
                        return true;
                    }
                }
                return false;
            case 'specialratio':
                return $text === '' ? 0.0 : 1.0 - mb_strlen(self::rmspecials($text)) / mb_strlen($text);
            case 'rmspecials':
                return self::rmspecials($text);
            case 'rmdoubles':
                return self::rmdoubles($text);
            case 'rmwhitespace':
                return (string)preg_replace('/\s+/u', '', $text);
            case 'count':
                if (count($args) === 1) {
                    return $first->type === 'array' ? count($first->data) : count(explode(',', $text));
                }
                return $text === '' ? 0 : substr_count($words[0], $text);
            case 'rcount':
            case 'ircount':
                if (count($args) === 1) {
                    return count(explode(',', $text));
                }
                return $this->regex($node, $text, $name === 'ircount', static fn ($regex) => @preg_match_all($regex, $words[0]));
            case 'get_matches':
                $matches = [];
                $this->regex($node, $text, false, static function ($regex) use ($words, &$matches) {
                    return @preg_match($regex, $words[0], $matches);
                });
                $matches = array_filter($matches, is_int(...), ARRAY_FILTER_USE_KEY) + array_fill(0, Regex::groups($text) + 1, false);
                ksort($matches);
                return $matches;
            case 'ip_in_range':
            case 'ip_in_ranges':
                $found = false;
                foreach ($words as $range) {
                    $limits = Ip::range($range);
                    if (!$limits) {
                        throw new RunError('error-ip-range', $node->start, [$range]);
                    }
                    $found = $found || Ip::inRange($text, $limits);
                }
                return $found;
            case 'substr':
                return mb_substr($text, $args[1]->int(), isset($args[2]) ? $args[2]->int() : null);
            case 'strpos':
                $offset = isset($args[2]) ? $args[2]->int() : 0;
                if ($words[0] === '' || abs($offset) > mb_strlen($text)) {
                    return -1;
                }
                $found = mb_strpos($text, $words[0], $offset);
                return $found === false ? -1 : $found;
            case 'str_replace':
                return $this->small($node, str_replace($words[0], $words[1], $text));
            case 'str_replace_regexp':
                return $this->small($node, $this->regex($node, $words[0], false, static fn ($regex) => @preg_replace($regex, $words[1], $text)));
            case 'rescape':
                return preg_quote($text);
        }
        throw new RunError('error-unknown-function', $node->start, [$name]);
    }

    private static function contains(string $text, array $words, bool $any): bool
    {
        if ($text === '') {
            return false;
        }
        foreach ($words as $word) {
            if ($word !== '' && str_contains($text, $word) === $any) {
                return $any;
            }
        }
        return !$any;
    }

    public static function ccnorm(string $text): string
    {
        static $map = null;
        $map ??= json_decode(file_get_contents(__DIR__ . '/../data/equivset.json'), true);
        return strtr($text, $map);
    }

    public static function norm(string $text): string
    {
        return (string)preg_replace('/\s+/u', '', self::rmspecials(self::rmdoubles(self::ccnorm($text))));
    }

    private static function rmspecials(string $text): string
    {
        return (string)preg_replace('/[^\p{L}\p{N}\s]/u', '', $text);
    }

    private static function rmdoubles(string $text): string
    {
        return (string)preg_replace('/(.)\1+/us', '\1', $text);
    }
}
