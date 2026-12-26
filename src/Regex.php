<?php

namespace Ruleforge;

/**
 * Reads a PCRE pattern: explains it, finds slow parts, makes an example that matches.
 * A part is ['type' => ..., 'items' => [...], 'min' => 1, 'max' => 1, ...], max -1 means no limit.
 */
class Regex
{
    private const CLASSES = [
        'd' => 'digit', 'D' => 'not-digit', 'w' => 'word', 'W' => 'not-word', 's' => 'space', 'S' => 'not-space',
        'h' => 'blank', 'H' => 'not-blank', 'v' => 'newline', 'V' => 'not-newline', 'R' => 'newline', 'N' => 'not-newline', 'X' => 'any',
    ];
    private const PLACES = [
        'b' => 'word-edge', 'B' => 'not-word-edge', 'A' => 'start', 'z' => 'end', 'Z' => 'end', 'G' => 'start', 'K' => 'reset',
    ];
    private const CONTROL = ['n' => "\n", 't' => "\t", 'r' => "\r", 'f' => "\f", 'e' => "\e", 'a' => "\x07"];
    private const LETTERS = [
        'L' => 'letter', 'Lu' => 'capital', 'Ll' => 'small', 'N' => 'number', 'Nd' => 'digit', 'P' => 'punctuation',
        'S' => 'symbol', 'So' => 'emoji', 'Z' => 'space', 'Zs' => 'space', 'M' => 'mark', 'C' => 'control',
    ];

    private const POOL = 'abcdeABCDE12345 -_.,!?:/@#&\'"()[]{}<>|=+*%~$^;' . "\n\tअआकखаб中文عبéñü😀©";

    /** @var string[] */
    private array $chars;
    private int $i;
    private int $group;

    /** adds the slashes the way the extension does */
    public static function delimit(string $regex, bool $ignoreCase = false): string
    {
        return '/' . preg_replace('!((\\\\\\\\)*)(\\\\)?/!', '$1\/', $regex) . '/u' . ($ignoreCase ? 'i' : '');
    }

    /** null when it's fine, otherwise what PCRE says and where */
    public static function problem(string $regex): ?array
    {
        error_clear_last();
        if (@preg_match(self::delimit($regex), '') !== false) {
            return null;
        }
        $message = preg_replace('/^preg_match\(\): (Compilation failed: )?/', '', error_get_last()['message'] ?? preg_last_error_msg());
        $place = preg_match('/ at offset (\d+)$/', $message, $m) ? (int)$m[1] : null;
        return ['message' => preg_replace('/ at offset \d+$/', '', $message), 'place' => $place];
    }

    /** true for every text, because nothing in it has to be there */
    public static function always(string $regex): bool
    {
        // the pattern itself has all its own letters in it
        foreach (['', 'x', '1 a', "\n-", 'Aa ЖжאبअกລกΩ中かㄱ', "{{[<|=>]}}\n#*:;'\"&", $regex] as $text) {
            if (@preg_match(self::delimit($regex), $text) !== 1) {
                return false;
            }
        }
        return true;
    }

    public static function groups(string $regex): int
    {
        $regex = preg_replace('/((\\\\\\\\)*)\\\\\(/', '$1', $regex);
        $regex = preg_replace('/\(\?(?!P?<[a-zA-Z_][a-zA-Z0-9_]*>|\'[a-zA-Z_][a-zA-Z0-9_]*\')/', '', $regex);
        return substr_count(str_replace('(*', '', $regex), '(');
    }

    /** nothing special in it, so a plain search does the same */
    public static function plain(string $regex): bool
    {
        return $regex !== '' && !preg_match('/[\\\\^$.\[\]|()?*+{}]/', $regex);
    }

    public function parse(string $regex): array
    {
        $this->chars = mb_str_split($regex);
        $this->i = 0;
        $this->group = 0;
        return $this->choices();
    }

    private function char(int $ahead = 0): string
    {
        return $this->chars[$this->i + $ahead] ?? '';
    }

    private function rest(int $length = 80): string
    {
        return implode('', array_slice($this->chars, $this->i, $length));
    }

    private function choices(): array
    {
        $choices = [$this->sequence()];
        while ($this->char() === '|') {
            $this->i++;
            $choices[] = $this->sequence();
        }
        return count($choices) === 1 ? $choices[0] : ['type' => 'choice', 'items' => $choices, 'min' => 1, 'max' => 1];
    }

    private function sequence(): array
    {
        $items = [];
        while (($char = $this->char()) !== '' && $char !== '|' && $char !== ')') {
            $from = $this->i;
            $item = $this->item();
            if (!$item) {
                continue;
            }
            $item += ['min' => 1, 'max' => 1, 'lazy' => false];
            $this->repeat($item);
            $item += ['from' => $from, 'to' => $this->i];
            // put plain letters together so the explanation reads as words
            $last = count($items) - 1;
            if ($item['type'] === 'text' && $item['min'] === 1 && $item['max'] === 1 && $last >= 0
                && $items[$last]['type'] === 'text' && $items[$last]['min'] === 1 && $items[$last]['max'] === 1
            ) {
                $items[$last]['text'] .= $item['text'];
            } else {
                $items[] = $item;
            }
        }
        return ['type' => 'all', 'items' => $items, 'min' => 1, 'max' => 1];
    }

    private function repeat(array &$item): void
    {
        $limits = match ($this->char()) {
            '*' => [0, -1, 1],
            '+' => [1, -1, 1],
            '?' => [0, 1, 1],
            '{' => preg_match('/^\{\s*(\d*)\s*(,?)\s*(\d*)\s*\}/', $this->rest(), $m) && ($m[1] !== '' || $m[3] !== '')
                ? [(int)$m[1], $m[2] === '' ? (int)$m[1] : ($m[3] === '' ? -1 : (int)$m[3]), mb_strlen($m[0])]
                : null,
            default => null,
        };
        if (!$limits) {
            return;
        }
        [$item['min'], $item['max'], $length] = $limits;
        $this->i += $length;
        if ($this->char() === '?') {
            $item['lazy'] = true;
            $this->i++;
        } elseif ($this->char() === '+') {
            $item['possessive'] = true;
            $this->i++;
        }
    }

    private function item(): ?array
    {
        $char = $this->char();
        switch ($char) {
            case '(':
                return $this->group();
            case '[':
                return $this->set();
            case '.':
                $this->i++;
                return ['type' => 'class', 'class' => 'any'];
            case '^':
            case '$':
                $this->i++;
                return ['type' => 'place', 'place' => $char === '^' ? 'start' : 'end'];
            case '\\':
                return $this->escape();
        }
        $this->i++;
        return ['type' => 'text', 'text' => $char];
    }

    private function group(): ?array
    {
        $rest = $this->rest($this->char(1) === '?' && $this->char(2) === '#' ? 10_000 : 80);
        if (preg_match('/^\(\?#[^)]*\)|^\(\*[A-Z_0-9:]+\)/', $rest, $m)) {
            $this->i += mb_strlen($m[0]);
            return null;
        }
        if (preg_match('/^\(\?([a-zA-Z]*)(?:-([a-zA-Z]+))?\)/', $rest, $m) && $m[0] !== '(?)' && !preg_match('/^\(\?[R0-9]/', $rest)) {
            $this->i += mb_strlen($m[0]);
            return ['type' => 'flags', 'flags' => $m[1], 'off' => $m[2] ?? ''];
        }
        if (preg_match('/^\((?:\?(?:R|[+-]?\d+|&\w+|P>\w+))\)/', $rest, $m)) {
            $this->i += mb_strlen($m[0]);
            return ['type' => 'recursion'];
        }
        if (preg_match('/^\(\?\(/', $rest)) {
            // conditional groups are too rare to explain, take them as one piece
            $depth = 0;
            $from = $this->i;
            do {
                $char = $this->char();
                $depth += $char === '(' ? 1 : ($char === ')' ? -1 : 0);
                $this->i += $char === '\\' ? 2 : 1;
            } while ($depth > 0 && $char !== '');
            return ['type' => 'other', 'text' => implode('', array_slice($this->chars, $from, $this->i - $from))];
        }

        $kinds = [
            '/^\(\?=/' => ['look', 'ahead'], '/^\(\?!/' => ['look', 'not-ahead'],
            '/^\(\?<=/' => ['look', 'behind'], '/^\(\?<!/' => ['look', 'not-behind'],
            '/^\(\?>/' => ['atomic', ''], '/^\(\?\|/' => ['group', ''],
            '/^\(\?(?:P?<\w+>|\'\w+\')/' => ['capture', ''],
            '/^\(\?([a-zA-Z]*)(?:-[a-zA-Z]+)?:/' => ['group', ''],
            '/^\(/' => ['capture', ''],
        ];
        foreach ($kinds as $start => [$type, $look]) {
            if (preg_match($start, $rest, $m)) {
                break;
            }
        }
        $this->i += mb_strlen($m[0]);
        $number = $type === 'capture' ? ++$this->group : null;
        $inside = $this->choices();
        $this->i++;
        return ['type' => $type, 'look' => $look, 'items' => [$inside], 'number' => $number, 'flags' => $type === 'group' ? $m[1] ?? '' : ''];
    }

    private function escape(): array
    {
        $rest = $this->rest($this->char(1) === 'Q' ? 10_000 : 80);
        if (preg_match('/^\\\\([pP])(?:\{(\^?)([^}]+)\}|(\w))/', $rest, $m)) {
            $this->i += mb_strlen($m[0]);
            $name = ($m[4] ?? '') ?: $m[3];
            return ['type' => 'class', 'class' => 'property', 'name' => $name, 'not' => $m[1] === 'P' xor ($m[2] ?? '') === '^'];
        }
        if (preg_match('/^\\\\x\{([0-9a-fA-F]+)\}|^\\\\x([0-9a-fA-F]{0,2})|^\\\\N\{U\+([0-9a-fA-F]+)\}/', $rest, $m)) {
            $this->i += mb_strlen($m[0]);
            return ['type' => 'text', 'text' => mb_chr(hexdec($m[3] ?? $m[2] ?? $m[1]) ?: hexdec($m[1] ?: '0')) ?: ''];
        }
        if (preg_match('/^\\\\Q(.*?)(?:\\\\E|$)/su', $rest, $m)) {
            $this->i += mb_strlen($m[0]);
            return ['type' => 'text', 'text' => $m[1]];
        }
        if (preg_match('/^\\\\(?:([1-9]\d?)|g\{?(-?\d+)\}?|k(?:\{\w+\}|<\w+>|\'\w+\')|g\{\w+\})/', $rest, $m)) {
            $this->i += mb_strlen($m[0]);
            $number = (int)(($m[1] ?? '') ?: ($m[2] ?? 0));
            return ['type' => 'back', 'number' => $number < 0 ? $this->group + 1 + $number : $number];
        }
        $char = $this->char(1);
        $this->i += 2;
        return match (true) {
            isset(self::PLACES[$char]) => ['type' => 'place', 'place' => self::PLACES[$char]],
            isset(self::CLASSES[$char]) => ['type' => 'class', 'class' => self::CLASSES[$char]],
            isset(self::CONTROL[$char]) => ['type' => 'text', 'text' => self::CONTROL[$char]],
            default => ['type' => 'text', 'text' => $char],
        };
    }

    private function set(): array
    {
        $this->i++;
        $not = $this->char() === '^';
        $this->i += $not ? 1 : 0;
        $items = [];
        $first = true;
        while (($char = $this->char()) !== '' && ($char !== ']' || $first)) {
            $first = false;
            if (preg_match('/^\[:(\^?)(\w+):\]/', $this->rest(), $m)) {
                $this->i += mb_strlen($m[0]);
                $items[] = ['type' => 'class', 'class' => 'posix', 'name' => $m[2], 'not' => $m[1] !== ''];
                continue;
            }
            $from = $this->setItem();
            if ($from['type'] === 'text' && $this->char() === '-' && !in_array($this->char(1), [']', ''], true)) {
                $this->i++;
                $to = $this->setItem();
                if ($to['type'] === 'text') {
                    $items[] = ['type' => 'range', 'from' => $from['text'], 'to' => $to['text']];
                    continue;
                }
                array_push($items, $from, ['type' => 'text', 'text' => '-'], $to);
                continue;
            }
            $items[] = $from;
        }
        $this->i++;
        return ['type' => 'set', 'not' => $not, 'items' => $items];
    }

    private function setItem(): array
    {
        if ($this->char() !== '\\') {
            return ['type' => 'text', 'text' => $this->chars[$this->i++]];
        }
        if ($this->char(1) === 'b') {
            $this->i += 2;
            return ['type' => 'text', 'text' => "\x08"];
        }
        $item = $this->escape();
        return in_array($item['type'], ['text', 'class'], true) ? $item : ['type' => 'text', 'text' => ''];
    }

    /** a repeat inside a repeat, like (a+)+, can take forever on a long text */
    public function slow(array $part, bool $repeated = false, bool $last = true): bool
    {
        $endless = static fn (array $item) => ($item['max'] ?? 1) === -1 && empty($item['possessive']);
        if ($part['type'] === 'atomic' || !isset($part['items'])) {
            return false;
        }
        // a look ahead is done once it fits
        $last = $last || $part['type'] === 'look';
        // when nothing after it can fail, no other way is ever tried
        $repeated = $repeated || $endless($part) && !$last;
        foreach ($part['items'] as $i => $item) {
            $end = $last && ($part['type'] !== 'all' || !array_filter(array_slice($part['items'], $i + 1), static fn ($next) => ($next['min'] ?? 1) > 0));
            if (!in_array($item['type'], ['text', 'class', 'set'], true)) {
                // (x(a+)y)+ is kept apart by x and y as well
                $apart = $part['type'] === 'all' && $this->apart($part['items'], $i, null);
                if ($this->slow($item, $repeated && !$apart, $end)) {
                    return true;
                }
            } elseif ($repeated && $endless($item) && !($part['type'] === 'all' && $this->apart($part['items'], $i, $item))) {
                return true;
            }
        }
        return false;
    }

    /** a repeated group that can take the same text in many ways, like (\w|\d)+. tried on short texts, because it can't always be seen */
    public function crowded(array $part, bool $last = true): bool
    {
        $last = $last || $part['type'] === 'look';
        foreach ($part['type'] === 'atomic' ? [] : $part['items'] ?? [] as $i => $item) {
            $end = $last && ($part['type'] !== 'all' || !array_filter(array_slice($part['items'], $i + 1), static fn ($next) => ($next['min'] ?? 1) > 0));
            $many = isset($item['items'], $item['from']) && empty($item['possessive']) && (($item['max'] ?? 1) === -1 || ($item['max'] ?? 1) > 4);
            if ($many && !$end && $this->jammed($item) || $this->crowded($item, $end)) {
                return true;
            }
        }
        return false;
    }

    private function jammed(array $part): bool
    {
        $source = implode('', array_slice($this->chars, $part['from'], $part['to'] - $part['from']));
        // a part that points to another group doesn't work alone
        if (preg_match('/\\\\(?:[1-9gk])|\(\?(?:R|&|P[>=]|[+-]?\d|\()/', $source)) {
            return false;
        }
        $flags = preg_match('/^\(\?[a-z]+\)/', implode('', $this->chars), $m) ? $m[0] : '';
        $signs = array_slice(array_unique([...array_intersect(['a', '1', ' '], $pool = $this->pool($part)), ...$pool]), 0, 12);
        $texts = [...$signs, ...array_map(static fn ($sign) => ($signs[0] ?? '') . $sign, array_slice($signs, 1)), (string)(new self())->example($flags . $source)];
        foreach ($texts as $text) {
            if ($text === '' || mb_strlen($text) > 30) {
                continue;
            }
            $text = str_repeat($text, (int)ceil(30 / mb_strlen($text)));
            $matched = @preg_match(self::delimit("(*NO_JIT)(*LIMIT_MATCH=100000)$flags\\A(?:$source)(?!)"), $text);
            if ($matched === false && preg_last_error() === PREG_BACKTRACK_LIMIT_ERROR) {
                return true;
            }
        }
        return false;
    }

    /** something else in the row has to match, and it can't be confused with the repeat */
    private function apart(array $items, int $repeat, ?array $item): bool
    {
        foreach ($items as $i => $other) {
            if ($i === $repeat || ($other['min'] ?? 1) < 1 || in_array($other['type'], ['place', 'look', 'flags', 'back', 'other', 'recursion'], true)) {
                continue;
            }
            if (!$item) {
                return true;
            }
            if (!array_intersect($this->pool($other), $this->pool($item))) {
                return true;
            }
        }
        return false;
    }

    /** some characters a part can match. @return string[] */
    private function pool(array $part): array
    {
        if ($part['type'] === 'text') {
            return mb_str_split($part['text']);
        }
        if (!in_array($part['type'], ['class', 'set'], true)) {
            return in_array($part['type'], ['look', 'place', 'flags'], true) ? [] : array_merge([], ...array_map($this->pool(...), $part['items'] ?? []));
        }
        $class = $part['type'] === 'set' ? $this->setSource($part) : $this->source($part);
        preg_match_all(self::delimit($class), self::POOL, $m);
        return $m[0] ?? [];
    }

    /** @return array[] list of ['text' => ..., 'items' => [...]] */
    public function explain(array $part): array
    {
        $lines = [];
        foreach ($part['type'] === 'all' ? $part['items'] : [$part] as $item) {
            $line = $this->line($item);
            if ($line) {
                $lines[] = $line;
            }
        }
        return $lines;
    }

    private function line(array $part): ?array
    {
        $items = [];
        switch ($part['type']) {
            case 'text':
                $text = I18n::t('regex-text', self::visible($part['text']));
                break;
            case 'class':
                $text = $this->className($part);
                break;
            case 'set':
                $text = I18n::t($part['not'] ? 'regex-not-set' : 'regex-set', implode(', ', array_map($this->setName(...), $part['items'])));
                break;
            case 'place':
                return ['text' => I18n::t('regex-' . $part['place']), 'items' => []];
            case 'back':
                $text = I18n::t('regex-back', (string)$part['number']);
                break;
            case 'flags':
                $on = str_contains($part['flags'], 'i') ? 'regex-ignore-case' : (str_contains($part['off'], 'i') ? 'regex-mind-case' : null);
                return $on ? ['text' => I18n::t($on), 'items' => []] : null;
            case 'choice':
                $text = I18n::t('regex-choice');
                foreach ($part['items'] as $choice) {
                    $lines = $this->explain($choice);
                    $items[] = count($lines) === 1 ? $lines[0] : ($lines ? ['text' => I18n::t('regex-in-order'), 'items' => $lines] : ['text' => I18n::t('regex-nothing'), 'items' => []]);
                }
                break;
            case 'capture':
            case 'group':
            case 'atomic':
            case 'look':
                $inside = $part['items'][0];
                $items = $this->explain($inside);
                if (count($items) === 1 && $part['min'] === 1 && $part['max'] === 1 && $part['type'] !== 'look') {
                    return $items[0];
                }
                $text = I18n::t($part['type'] === 'look' ? 'regex-look-' . $part['look'] : 'regex-group');
                if (count($items) === 1 && $part['type'] !== 'look' && !$items[0]['items']) {
                    [$text, $items] = [$items[0]['text'], []];
                }
                break;
            default:
                $text = I18n::t('regex-other', $part['text'] ?? '(?R)');
        }
        $times = $this->times($part);
        return ['text' => $times === '' ? $text : I18n::t('regex-times', $text, $times), 'items' => $items];
    }

    private function times(array $part): string
    {
        [$min, $max] = [$part['min'], $part['max']];
        return match (true) {
            $min === 1 && $max === 1 => '',
            $min === 0 && $max === 1 => I18n::t('regex-maybe'),
            $min === 0 && $max === -1 => I18n::t('regex-any-times'),
            $min === 1 && $max === -1 => I18n::t('regex-once-or-more'),
            $max === -1 => I18n::t('regex-at-least', (string)$min),
            $min === $max => I18n::t('regex-exactly', (string)$min),
            $min === 0 => I18n::t('regex-at-most', (string)$max),
            default => I18n::t('regex-between', (string)$min, (string)$max),
        };
    }

    private function className(array $part): string
    {
        if ($part['class'] === 'property') {
            $name = isset(self::LETTERS[$part['name']]) ? I18n::t('regex-' . self::LETTERS[$part['name']]) : I18n::t('regex-script', str_replace('_', ' ', $part['name']));
            return $part['not'] ? I18n::t('regex-not', $name) : $name;
        }
        if ($part['class'] === 'posix') {
            $names = ['alpha' => 'letter', 'digit' => 'digit', 'alnum' => 'letter-or-digit', 'upper' => 'capital', 'lower' => 'small', 'space' => 'space', 'punct' => 'punctuation'];
            $name = isset($names[$part['name']]) ? I18n::t('regex-' . $names[$part['name']]) : $part['name'];
            return $part['not'] ? I18n::t('regex-not', $name) : $name;
        }
        return I18n::t('regex-' . $part['class']);
    }

    private function setName(array $item): string
    {
        return match ($item['type']) {
            'range' => I18n::t('regex-range', trim(self::visible($item['from']), '`'), trim(self::visible($item['to']), '`')),
            'text' => self::visible($item['text']),
            default => $this->className($item),
        };
    }

    private static function visible(string $text): string
    {
        $text = strtr($text, ["\n" => '↵', "\t" => '⇥', ' ' => '␣', '`' => 'ˋ']);
        // things nobody can see get their number
        return '`' . preg_replace_callback('/[\p{C}\p{Z}]/u', static fn ($m) => sprintf('U+%04X', mb_ord($m[0])), $text) . '`';
    }

    /** a text the pattern matches, or null when it couldn't be made */
    public function example(string $regex, bool $ignoreCase = false): ?string
    {
        $groups = [];
        $tree = $this->parse($regex);
        for ($try = 0; $try < 6; $try++) {
            $text = $this->make($tree, $groups, $try);
            foreach ([$text, "$text ", " $text", "$text a", "a $text"] as $example) {
                if (@preg_match(self::delimit($regex, $ignoreCase), $example)) {
                    return $example;
                }
            }
        }
        return null;
    }

    private function make(array $part, array &$groups, int $try): string
    {
        $times = max($part['min'], $try % 2 && $part['max'] !== 0 ? 1 : 0);
        $times = min($times, 40);
        $out = '';
        for ($n = 0; $n < $times; $n++) {
            $out .= match ($part['type']) {
                'text' => $part['text'],
                'all' => implode('', array_map(function ($item) use (&$groups, $try) {
                    return $this->make($item, $groups, $try);
                }, $part['items'])),
                'choice' => $this->make($part['items'][$try % count($part['items'])], $groups, $try),
                'group', 'atomic' => $this->make($part['items'][0], $groups, $try),
                'capture' => $groups[$part['number']] = $this->make($part['items'][0], $groups, $try),
                'back' => $groups[$part['number']] ?? '',
                'class', 'set' => $this->pick($part, $n + $try),
                default => '',
            };
        }
        return $out;
    }

    private function pick(array $part, int $n): string
    {
        $class = $part['type'] === 'set' ? $this->setSource($part) : $this->source($part);
        $pool = $this->pool($part);
        if ($pool) {
            // stay with letters of one kind when we can
            return $pool[$n % min(count($pool), 5)];
        }
        foreach ($part['items'] ?? [] as $item) {
            if ($item['type'] === 'range') {
                return $item['from'];
            }
            if ($item['type'] === 'text') {
                return $item['text'];
            }
        }
        if (($part['class'] ?? '') === 'property') {
            for ($code = 0x370; $code < 0x3100; $code++) {
                if (@preg_match("/$class/u", mb_chr($code) ?: '')) {
                    return mb_chr($code);
                }
            }
        }
        return '';
    }

    private function source(array $part): string
    {
        return match ($part['class']) {
            'any' => '.',
            'property' => '\\' . ($part['not'] ? 'P' : 'p') . '{' . $part['name'] . '}',
            'posix' => '[[:' . ($part['not'] ? '^' : '') . $part['name'] . ':]]',
            default => '\\' . array_search($part['class'], self::CLASSES, true),
        };
    }

    private function setSource(array $part): string
    {
        $out = '';
        foreach ($part['items'] as $item) {
            $out .= match ($item['type']) {
                'range' => preg_quote($item['from']) . '-' . preg_quote($item['to']),
                'text' => preg_quote($item['text']),
                default => trim($this->source($item), '[]') === $this->source($item) ? $this->source($item) : substr($this->source($item), 1, -1),
            };
        }
        return '[' . ($part['not'] ? '^' : '') . $out . ']';
    }
}
