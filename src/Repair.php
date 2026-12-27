<?php

namespace Ruleforge;

/** Guesses what was meant when the rules can't be read. */
class Repair
{
    private const WORDS = ['and' => '&', 'or' => '|', 'not' => '!', 'xor' => '^'];
    private const SIGNS = ['≤' => '<=', '≥' => '>=', '≠' => '!=', '−' => '-', '–' => '-', '×' => '*', '÷' => '/', '（' => '(', '）' => ')', '，' => ',', '¦' => '|', '＆' => '&'];
    public const UNITS = ['second' => 1, 'sec' => 1, 'minute' => 60, 'min' => 60, 'hour' => 3600, 'day' => 86400, 'week' => 604800, 'month' => 2592000, 'year' => 31536000];
    private const QUOTES = ['“' => '"', '”' => '"', '„' => '"', '«' => '"', '»' => '"', '‘' => "'", '’' => "'", '`' => "'"];
    private const SPACES = ["\u{a0}", "\u{200b}", "\u{200e}", "\u{200f}", "\u{202f}", "\u{feff}", "\u{2009}", "\u{3000}"];

    /**
     * @return array{0: int, 1: int, 2: string, 3?: bool, 4?: array}|null [start, end, text],
     *  then false when it's only one of the options, then a better message as [key, params]
     */
    public static function edit(string $code, SyntaxError $error): ?array
    {
        $pos = $error->pos;
        $token = $error->token;
        $length = strlen($code);

        if ($error->key === 'error-unclosed-comment') {
            return [$length, $length, ' */'];
        }
        if ($error->key === 'error-unclosed-string') {
            // the quote can be in a note, like // don't
            $line = strrpos(substr($code, 0, $pos), "\n");
            $line = $line === false ? 0 : $line + 1;
            return preg_match('~[ \t]*(#|//)~A', $code, $m, 0, $line) ? self::comment($code, $line + strlen($m[0]) - strlen($m[1]), strlen($m[1])) : null;
        }
        if ($error->key === 'error-unknown-character') {
            $char = $token->value;
            if ($char === '#') {
                return self::comment($code, $pos, 1);
            }
            if (isset(self::SIGNS[$char])) {
                return [$pos, $token->end, self::SIGNS[$char]];
            }
            $new = in_array($char, self::SPACES, true) ? ' ' : self::QUOTES[$char] ?? null;
            if ($new === null) {
                return null;
            }
            // change the closing quote as well
            $closing = ['“' => '”', '„' => '“', '«' => '»', '‘' => '’'][$char] ?? null;
            $end = $closing ? strpos($code, $closing, $token->end) : false;
            if ($end !== false) {
                $text = substr($code, $token->end, $end - $token->end);
                return [$pos, $end + strlen($closing), $new . str_replace($new, '\\' . $new, $text) . $new];
            }
            return [$pos, $token->end, $new];
        }
        if (!$token || !str_starts_with($error->key, 'error-expected') && !in_array($error->key, ['error-unexpected', 'error-ends-early'], true)) {
            return null;
        }

        $extra = Extra::edit($code, $token);
        if ($extra || Extra::why($code, $token)) {
            return $extra;
        }

        $before = self::before($code, $pos);
        $word = $token->type === 'id' ? strtolower($token->value) : '';
        $previous = $before ? strtolower((string)$before->value) : '';

        $slash = $token->is('op', '/') && $before?->is('op', '/') && $before->end === $pos ? $pos - 1 : $pos;
        if (substr($code, $slash, 2) === '//' && preg_match('/(?:^|\n)[ \t]*$/', substr($code, 0, $slash))) {
            return self::comment($code, $slash, 2);
        }
        // the same after some rules
        if (substr($code, $slash, 2) === '//' && !in_array($previous, ['rlike', 'irlike', 'regex'], true)) {
            return array_replace(self::comment($code, $slash, 2), [3 => false]);
        }
        $note = strrpos(substr($code, 0, $pos + 2), '<!--');
        if ($note !== false && preg_match('/<!--(.*?)-->/sA', $code, $m, 0, $note) && $note + strlen($m[0]) > $pos) {
            return [$note, $note + strlen($m[0]), '/* ' . trim(str_replace('*/', '', $m[1])) . ' */', true, ['error-comment', ['<!-- -->']]];
        }
        // rlike /spam/i
        if ($token->is('op', '/') && in_array($previous, ['rlike', 'irlike', 'regex'], true) && preg_match('~/((?:[^/\\\\\n]|\\\\.)+)/([a-z]*)~A', $code, $m, 0, $pos)) {
            return [$before->start, $pos + strlen($m[0]), (str_contains($m[2], 'i') ? 'irlike ' : "$previous ") . Tokenizer::quoteRegex(str_replace('\/', '/', $m[1])), true, ['error-regex-quotes', []]];
        }
        // 10,000 and 1 day
        if ($before?->type === 'int' && $token->is('punct', ',') && preg_match('/(\d{1,3}(?:,\d{3})+)(?!\d)/A', $code, $m, 0, $before->start)) {
            return [$before->start, $before->start + strlen($m[0]), str_replace(',', '', $m[0]), true, ['error-thousands', [$m[0]]]];
        }
        $unit = self::UNITS[$word] ?? self::UNITS[rtrim($word, 's')] ?? null;
        if ($unit && $before?->type === 'int') {
            return [$before->start, $token->end, (string)($before->value * $unit), true, ['error-unit', [$token->value]]];
        }
        if (isset(self::WORDS[$word]) && $word !== 'not') {
            return [$pos, $token->end, self::WORDS[$word]];
        }
        if ($before?->type === 'id' && $previous === 'not') {
            return [$before->start, $before->end, '!'];
        }
        // summary contans "x"
        if ($word !== '' && $before && ($before->type === 'id' || $before->type === 'string' || $before->is('punct', ')'))) {
            $close = Catalog::closest($word, array_keys(Evaluator::KEYWORDS));
            if ($close && $word !== $close && levenshtein($word, $close) <= 2 && strlen($word) > 3 && preg_match('/\s*["\'(\[\w]/A', $code, $m, 0, $token->end)) {
                return [$pos, $token->end, $close, true, ['error-unknown-word-close', [$token->value, $close]]];
            }
        }
        if ($word !== '' && in_array($word, Tokenizer::KEYWORDS, true)) {
            return [$pos, $token->end, $word];
        }
        if ($before?->type === 'id' && $before->value !== $previous && in_array($previous, Tokenizer::KEYWORDS, true)) {
            return [$before->start, $before->end, $previous];
        }
        if ($token->type === 'op' && $before?->type === 'op') {
            // && and ||
            if ($token->value === $before->value && in_array($token->value, ['&', '|'], true)) {
                return [$pos, $token->end, ''];
            }
            $swapped = ['=>' => '>=', '=<' => '<=', '<>' => '!='][$before->value . $token->value] ?? null;
            if ($swapped && $before->end === $pos) {
                return [$before->start, $token->end, $swapped, true, ['error-swapped', [$before->value . $token->value, $swapped]]];
            }
        }
        // !!x is x
        if ($token->is('op', '!') && $before?->is('op', '!')) {
            return [$before->start, $token->end, ''];
        }
        // a line that starts with & or has nothing before it
        if ($token->type === 'op' && in_array($token->value, ['&', '|'], true) && (!$before || $before->is('punct', '('))) {
            return [$pos, $token->end, ''];
        }
        if (self::startsValue($token) && $before && (in_array($before->type, ['id', 'string', 'int', 'float'], true) || $before->is('punct', ')') || $before->is('punct', ']'))) {
            if (self::inCall($code, $pos)) {
                return [$before->end, $before->end, ',', true, ['error-comma', [$token->value]]];
            }
            // a new line without & in between is nearly always "and"
            if (str_contains(substr($code, $before->end, $pos - $before->end), "\n")) {
                return [$before->end, $before->end, ' &', false, ['error-new-line', []]];
            }
        }
        // x in ("a", "b")
        if ($token->is('punct', ',') && preg_match('/(\w+)\s+(?:in|contains|==?)\s*\(((?:\s*(?:"(?:[^"\\\\]|\\\\.)*"|\d+)\s*,?)+)\)/', $code, $m, PREG_OFFSET_CAPTURE) && $m[0][1] < $pos && $m[0][1] + strlen($m[0][0]) > $pos) {
            $list = str_contains($m[0][0], 'contains') || str_ends_with($m[1][0], 's') ? 'contains_any' : 'equals_to_any';
            return [$m[0][1], $m[0][1] + strlen($m[0][0]), "$list({$m[1][0]}, " . trim($m[2][0]) . ')', true, ['error-round-list', [$list]]];
        }
        $closes = $token->type === 'end' || $token->is('punct', ')') || $token->is('punct', ']');
        if ($closes && ($before?->type === 'op' || $before?->is('punct', ','))) {
            return [$before->start, $before->end, ''];
        }
        if ($token->type === 'end' && in_array($error->params[0] ?? '', [')', ']', 'end'], true)) {
            $missing = $error->params[0];
            $at = strlen(rtrim($code));
            return [$at, $at, $missing === 'end' ? ' end' : $missing];
        }
        if ($token->is('punct', ')') && $error->key === 'error-unexpected') {
            return [$pos, $token->end, ''];
        }
        return null;
    }

    /** # and // comments become the only kind there is */
    private static function comment(string $code, int $pos, int $sign): array
    {
        $end = strcspn($code, "\n", $pos) + $pos;
        return [$pos, $end, '/* ' . str_replace('*/', '', trim(substr($code, $pos + $sign, $end - $pos - $sign), "#/ \t")) . ' */', true, ['error-comment', [$sign === 1 ? '#' : '//']]];
    }

    private static function startsValue(Token $token): bool
    {
        return in_array($token->type, ['id', 'string', 'int', 'float'], true) || $token->is('punct', '(') || $token->is('op', '!');
    }

    /** is the innermost open bracket the one of a function or a list */
    private static function inCall(string $code, int $pos): bool
    {
        $open = [];
        $last = null;
        try {
            foreach ((new Tokenizer())->tokenize(substr($code, 0, $pos)) as $token) {
                if ($token->is('punct', '(')) {
                    $open[] = $last?->type === 'id';
                } elseif ($token->is('punct', '[')) {
                    // [1, 2] is a list, a[1] is not
                    $open[] = !$last || $last->type !== 'id' && !$last->is('punct', ')') && !$last->is('punct', ']');
                } elseif ($token->is('punct', ')') || $token->is('punct', ']')) {
                    array_pop($open);
                }
                $last = $token;
            }
        } catch (SyntaxError) {
            return false;
        }
        return (bool)end($open);
    }

    private static function before(string $code, int $pos): ?Token
    {
        $last = null;
        try {
            foreach ((new Tokenizer())->tokenize(substr($code, 0, $pos)) as $token) {
                $last = $token->type === 'end' ? $last : $token;
            }
        } catch (SyntaxError) {
        }
        return $last;
    }

    /** keeps fixing until the rules can be read, null when it doesn't work out */
    public static function all(string $code): ?string
    {
        for ($round = 0; $round < 40; $round++) {
            try {
                (new Parser())->parse($code);
                return $code;
            } catch (SyntaxError $error) {
                $edit = self::edit($code, $error);
                if (!$edit || ($edit[3] ?? true) === false) {
                    return null;
                }
                $code = substr_replace($code, $edit[2], $edit[0], $edit[1] - $edit[0]);
            }
        }
        return null;
    }
}
