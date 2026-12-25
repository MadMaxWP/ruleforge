<?php

namespace Ruleforge;

/** Guesses what was meant when the rules can't be read. */
class Repair
{
    private const WORDS = ['and' => '&', 'or' => '|', 'not' => '!', 'xor' => '^'];
    private const QUOTES = ['“' => '"', '”' => '"', '„' => '"', '«' => '"', '»' => '"', '‘' => "'", '’' => "'", '`' => "'"];
    private const SPACES = ["\u{a0}", "\u{200b}", "\u{200e}", "\u{200f}", "\u{202f}", "\u{feff}", "\u{2009}", "\u{3000}"];

    /** @return array{0: int, 1: int, 2: string}|null [start, end, text] */
    public static function edit(string $code, SyntaxError $error): ?array
    {
        $pos = $error->pos;
        $token = $error->token;
        $length = strlen($code);

        if ($error->key === 'error-unclosed-comment') {
            return [$length, $length, ' */'];
        }
        if ($error->key === 'error-unknown-character') {
            $char = $token->value;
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

        $before = self::before($code, $pos);
        $word = $token->type === 'id' ? strtolower($token->value) : '';
        $previous = $before ? strtolower((string)$before->value) : '';

        if (isset(self::WORDS[$word]) && $word !== 'not') {
            return [$pos, $token->end, self::WORDS[$word]];
        }
        if ($before?->type === 'id' && $previous === 'not') {
            return [$before->start, $before->end, '!'];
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
                return [$before->start, $token->end, $swapped];
            }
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
                if (!$edit) {
                    return null;
                }
                $code = substr_replace($code, $edit[2], $edit[0], $edit[1] - $edit[0]);
            }
        }
        return null;
    }
}
