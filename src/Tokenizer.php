<?php

namespace Ruleforge;

/**
 * Splits the rules into tokens, the same way the extension does.
 * Unlike the extension it keeps the comments and the exact place of every token.
 */
class Tokenizer
{
    public const KEYWORDS = [
        'in', 'like', 'true', 'false', 'null', 'contains', 'matches',
        'rlike', 'irlike', 'regex', 'if', 'then', 'else', 'end',
    ];

    private const OPERATORS = '/(!==|!=|!|\*\*|\*|\/|\+|-|%|&|\||\^|:=|\?|:|<=|<|>=|>|===|==|=)/A';
    private const NUMBER = '/(?:0(?<base>[xbo]))?(?<input>[0-9A-Fa-f]+(?:\.\d*)?|\.\d+)(?!\w)/Au';
    private const BASES = ['b' => 2, 'x' => 16, 'o' => 8];
    private const DIGITS = [2 => '/^[01]+$/', 8 => '/^[0-7]+$/', 10 => '/^[0-9.]+$/', 16 => '/^[0-9A-Fa-f]+$/'];

    /** @var Token[] */
    public array $comments = [];

    /** @return Token[] the last one is always "end" */
    public function tokenize(string $code): array
    {
        $this->comments = [];
        $tokens = [];
        $pos = 0;
        do {
            $token = $this->next($code, $pos);
            $tokens[] = $token;
            $pos = $token->end;
        } while ($token->type !== 'end');
        return $tokens;
    }

    private function next(string $code, int $pos): Token
    {
        while (true) {
            $pos += strspn($code, "\t\n\v\f\r ", $pos);
            if (substr($code, $pos, 2) !== '/*') {
                break;
            }
            $close = strpos($code, '*/', $pos);
            if ($close === false) {
                throw new SyntaxError('error-unclosed-comment', $pos);
            }
            $this->comments[] = new Token('comment', substr($code, $pos, $close + 2 - $pos), $pos, $close + 2);
            $pos = $close + 2;
        }

        if ($pos >= strlen($code)) {
            return new Token('end', '', $pos, $pos);
        }

        $char = $code[$pos];
        if (str_contains(',()[];', $char)) {
            return new Token('punct', $char, $pos, $pos + 1);
        }
        if ($char === '"' || $char === "'") {
            return $this->string($code, $pos);
        }
        if (preg_match(self::OPERATORS, $code, $m, 0, $pos)) {
            return new Token('op', $m[0], $pos, $pos + strlen($m[0]));
        }
        if (preg_match(self::NUMBER, $code, $m, 0, $pos)) {
            $base = $m['base'] !== '' ? self::BASES[$m['base']] : 10;
            if (preg_match(self::DIGITS[$base], $m['input'])) {
                $number = $base === 10 ? $m['input'] : base_convert($m['input'], $base, 10);
                $float = str_contains($m['input'], '.');
                return new Token(
                    $float ? 'float' : 'int',
                    $float ? (float)$number : (int)$number,
                    $pos,
                    $pos + strlen($m[0])
                );
            }
        }
        if (preg_match('/[0-9A-Za-z_]+/A', $code, $m, 0, $pos)) {
            $type = in_array($m[0], self::KEYWORDS, true) ? 'keyword' : 'id';
            return new Token($type, $m[0], $pos, $pos + strlen($m[0]));
        }

        preg_match('/./Aus', $code, $m, 0, $pos);
        $char = $m[0] ?? $char;
        throw new SyntaxError('error-unknown-character', $pos, [$char], new Token('unknown', $char, $pos, $pos + strlen($char)));
    }

    private function string(string $code, int $start): Token
    {
        $quote = $code[$start];
        $length = strlen($code);
        $value = '';
        $pos = $start + 1;
        while ($pos < $length) {
            $plain = strcspn($code, $quote . '\\', $pos);
            $value .= substr($code, $pos, $plain);
            $pos += $plain;
            if ($pos >= $length) {
                break;
            }
            if ($code[$pos] === $quote) {
                return new Token('string', $value, $start, $pos + 1);
            }
            $next = $code[$pos + 1] ?? null;
            if ($next === null) {
                break;
            }
            if ($next === 'x' && preg_match('/[0-9A-Fa-f]{2}/A', $code, $m, 0, $pos + 2)) {
                $value .= chr(hexdec($m[0]));
                $pos += 4;
                continue;
            }
            $value .= match ($next) {
                '\\' => '\\',
                $quote => $quote,
                'n' => "\n",
                'r' => "\r",
                't' => "\t",
                // unknown escapes keep the backslash, so "\d" works in a regex
                default => '\\' . $next,
            };
            $pos += 2;
        }
        throw new SyntaxError('error-unclosed-string', $start, [$quote]);
    }

    /** writes a value the way it has to be typed in a filter */
    public static function quote(string $value): string
    {
        return '"' . strtr($value, ['\\' => '\\\\', '"' => '\\"', "\n" => '\\n', "\r" => '\\r', "\t" => '\\t']) . '"';
    }

    /** same for a regex, but without doubling every backslash */
    public static function quoteRegex(string $regex): string
    {
        $out = preg_replace_callback('/\\\\(.)|"|[\n\r\t]/us', static function (array $m): string {
            return match (true) {
                $m[0] === '"', $m[0] === '\\"' => '\\"',
                $m[0] === "\n" => '\\n',
                $m[0] === "\r" => '\\r',
                $m[0] === "\t" => '\\t',
                $m[1] === '\\' => '\\\\\\\\',
                $m[1] === 'x' => '\\\\x',
                default => $m[0],
            };
        }, $regex);
        return '"' . $out . '"';
    }
}
