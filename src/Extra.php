<?php

namespace Ruleforge;

/**
 * Things a wiki doesn't know, written with what it knows:
 * functions, for, elseif, lines after then, +=, !rlike, return and math with bits
 */
class Extra
{
    private const OPEN = ['(', '['];
    private const CLOSE = [')', ']'];
    private const VALUES = ['id', 'string', 'int', 'float'];
    /** words that are not the name of a function before a bracket */
    private const WORDS = ['and', 'or', 'xor', 'not', 'return', 'for', 'do', 'unless', ...self::ELSEIF];
    private const ELSEIF = ['elseif', 'elif', 'elsif'];
    private const BITS = ['bit_and', 'bit_or', 'bit_xor', 'shift_left', 'shift_right'];
    private const SIGNS = ['+', '-', '*', '/', '%', '**', '&', '|', '^'];
    private const LONGEST = 50_000;
    /** letters to read in all, a function that calls itself would go on forever */
    private const WORK = 1_500_000;

    /** @var Token[] */
    private array $tokens;
    /** @var Token[] */
    private array $comments;
    private string $code;
    private int $work = 0;

    private function __construct(string $code)
    {
        $this->read($code);
    }

    /** @return ?array the same as Repair::edit(), null when it's something else or can't be done */
    public static function edit(string $code, Token $token): ?array
    {
        try {
            $self = new self($code);
            $i = $self->find($token);
            if ($i !== null && $self->isNot($i)) {
                try {
                    $more = array_filter(array_keys($self->tokens), $self->isNot(...));
                    return count($more) > 1 ? [0, strlen($code), (new self($code))->all(), true, $self->inverted($i)[4] ?? null] : $self->inverted($i);
                } catch (SyntaxError) {
                    return $self->inverted($i);
                }
            }
            $what = $i === null ? null : $self->what($i);
            return $what === null ? null : [0, strlen($code), $self->all(), true, ['error-extra', [$what]]];
        } catch (SyntaxError) {
            return null;
        }
    }

    /** why it can't be done. @return ?array{string, array} */
    public static function why(string $code, ?Token $token): ?array
    {
        try {
            $self = new self($code);
            $i = $token ? $self->find($token) : null;
            if ($i !== null && $self->what($i) !== null) {
                $self->all();
            }
        } catch (SyntaxError $error) {
            return str_starts_with($error->key, 'error-extra') ? [$error->key, $error->params] : null;
        }
        return null;
    }

    /** a wiki can't have a function with this name */
    public static function isCall(string $name): bool
    {
        return in_array(strtolower($name), ['return', ...self::BITS], true);
    }

    private function read(string $code): void
    {
        $this->work += strlen($code);
        if ($this->work > self::WORK) {
            throw new SyntaxError('error-extra-long', 0);
        }
        $tokenizer = new Tokenizer();
        $this->code = $code;
        $this->tokens = $tokenizer->tokenize($code);
        $this->comments = $tokenizer->comments;
    }

    private function find(Token $token): ?int
    {
        foreach ($this->tokens as $i => $one) {
            if ($one->start === $token->start) {
                return $i;
            }
        }
        return null;
    }

    /** what the wiki stumbled over */
    private function what(int $i): ?string
    {
        foreach ([$i, $i - 1] as $at) {
            if ($this->word($at, 'return', ...self::ELSEIF) || $at === $i && $this->word($at, ...self::BITS)) {
                return strtolower($this->tokens[$at]->value);
            }
        }
        if ($this->word($i - 1, 'function', 'for') && $this->starts($i - 1)) {
            return strtolower($this->tokens[$i - 1]->value);
        }
        foreach ([$i - 2, $i - 3] as $at) {
            if ($this->isChange($at) || $this->isStep($at)) {
                return $this->tokens[$at + 1]->value . $this->tokens[$at + 2]->value;
            }
        }
        // then x := 1 end
        return $this->sign($i, ':=') && $this->word($i - 2, 'then', 'else') || $this->sign($i, ';') ? $this->block($i) : null;
    }

    private function all(): string
    {
        $this->functions();
        $this->loops();
        $this->chains();
        $this->blocks();
        $this->elseif();
        $this->changes();
        for ($i = 0; $this->at($i); $i++) {
            if ($this->isNot($i)) {
                $edit = $this->inverted($i) ?? throw new SyntaxError('error-extra-other', 0);
                $this->swap($edit[0], $edit[1], $edit[2]);
                $i = 0;
            }
        }
        $this->bits();
        $this->returns();
        $this->tidy();
        return $this->code;
    }

    private function swap(int $start, int $end, string $text): void
    {
        // (a)in b, without the brackets it would be one word
        $text = (self::glue(substr($this->code, 0, $start), $text) ? ' ' : '') . $text . (self::glue($text, substr($this->code, $end, 1)) ? ' ' : '');
        $code = substr_replace($this->code, $text, $start, $end - $start);
        if (strlen($code) > self::LONGEST && strlen($text) > $end - $start) {
            throw new SyntaxError('error-extra-long', 0);
        }
        $this->read($code);
    }

    private static function glue(string $left, string $right): bool
    {
        return preg_match('/\w$/D', $left) && preg_match('/^\w/', $right);
    }

    private function at(int $i): ?Token
    {
        return $this->tokens[$i] ?? null;
    }

    private function sign(int $i, string ...$signs): bool
    {
        return in_array($this->at($i)?->type, ['punct', 'op'], true) && in_array($this->at($i)->value, $signs, true);
    }

    private function word(int $i, string ...$words): bool
    {
        return in_array($this->at($i)?->type, ['id', 'keyword'], true) && in_array(strtolower($this->at($i)->value), $words, true);
    }

    private function depth(int $i): int
    {
        return $this->sign($i, ...self::OPEN) ? 1 : ($this->sign($i, ...self::CLOSE) ? -1 : 0);
    }

    /** a line of the filter starts here */
    private function starts(int $i): bool
    {
        return $i === 0 || $i > 0 && ($this->sign($i - 1, ';', '(') || $this->word($i - 1, 'do', 'then', 'else'));
    }

    private function isValue(int $i): bool
    {
        return in_array($this->at($i)?->type, self::VALUES, true) || $this->word($i, 'true', 'false', 'null');
    }

    private function isNot(int $i): bool
    {
        return $i > 0 && ($this->sign($i, '!') || $this->word($i, 'not')) && $this->word($i + 1, ...array_keys(Evaluator::KEYWORDS))
            && ($this->isValue($i - 1) && !$this->word($i - 1, ...self::WORDS) || $this->sign($i - 1, ...self::CLOSE) || $this->word($i - 1, 'end'));
    }

    /** x += 1 */
    private function isChange(int $i): bool
    {
        return $this->starts($i) && $this->at($i)->type === 'id' && $this->sign($i + 1, ...self::SIGNS) && $this->sign($i + 2, '=') && $this->at($i + 1)->end === $this->at($i + 2)->start;
    }

    /** x++ */
    private function isStep(int $i): bool
    {
        return $this->starts($i) && $this->at($i)->type === 'id' && ($this->sign($i + 1, '+') && $this->sign($i + 2, '+') || $this->sign($i + 1, '-') && $this->sign($i + 2, '-'))
            && $this->at($i + 1)->end === $this->at($i + 2)->start && ($this->at($i + 3)->type === 'end' || $this->sign($i + 3, ';', ')') || $this->word($i + 3, 'end', 'else', ...self::ELSEIF));
    }

    /** "if a then", the only kind that has an end. "x if a" and "if a return" don't */
    private function opens(int $i): bool
    {
        if ($this->word($i, 'for')) {
            return $this->starts($i);
        }
        if (!$this->word($i, 'if') || $this->isValue($i - 1) && !$this->word($i - 1, ...self::WORDS) || $this->sign($i - 1, ...self::CLOSE) || $this->word($i - 1, 'end')) {
            return false;
        }
        for ($depth = 0, $i++; $this->at($i) && $depth >= 0; $i++) {
            if (!$depth && ($this->word($i, 'then', 'return') || $this->sign($i, ';'))) {
                return $this->word($i, 'then');
            }
            $depth += $this->depth($i);
        }
        return false;
    }

    /** the token that closes the bracket here */
    private function close(int $i): ?int
    {
        for ($depth = 0; $this->at($i); $i++) {
            $depth += $this->depth($i);
            if (!$depth) {
                return $i;
            }
        }
        return null;
    }

    /** the first of these words that belongs to the "if" or "for" before it */
    private function next(int $i, string ...$words): ?int
    {
        for ($depth = $inside = 0; $this->at($i); $i++) {
            $depth += $this->depth($i);
            if ($depth < 0) {
                return null;
            }
            if ($depth) {
                continue;
            }
            if (!$inside && ($this->word($i, ...$words) || $this->sign($i, ...$words))) {
                return $i;
            }
            $inside += $this->opens($i) ? 1 : ($this->word($i, 'end') ? -1 : 0);
            if ($inside < 0) {
                return null;
            }
        }
        return null;
    }

    /**
     * The code from one token to before another. Without notes when it can be used more than once.
     *
     * @param array<string, string> $names name => what comes there instead, already in brackets when it needs them
     */
    private function piece(int $from, int $to, array $names = [], bool $notes = false): string
    {
        for ($text = '', $i = $from; $i < $to; $i++) {
            $token = $this->at($i);
            if ($i > $from) {
                $between = substr($this->code, $this->at($i - 1)->end, $token->start - $this->at($i - 1)->end);
                $text .= !$notes && str_contains($between, '/*') ? ' ' : $between;
            }
            $new = $token->type === 'id' && !$this->sign($i + 1, '(') ? $names[strtolower($token->value)] ?? null : null;
            $text .= $new ?? substr($this->code, $token->start, $token->end - $token->start);
        }
        return $text;
    }

    /** the same, in brackets unless it's one value */
    private function whole(int $from, int $to, bool $notes = false): string
    {
        for ($i = $from, $depth = 0; $i < $to && $depth >= 0; $i++) {
            $depth += $this->depth($i);
        }
        if ($from >= $to || $depth) {
            throw new SyntaxError('error-extra-other', 0);
        }
        $text = $this->piece($from, $to, notes: $notes);
        return $this->single($from, $to) ? $text : "($text)";
    }

    /** a, (a & b), lcase(a) or [a, b] */
    private function single(int $from, int $to): bool
    {
        $open = $this->at($from)->type === 'id' && $this->sign($from + 1, '(') ? $from + 1 : $from;
        return $to - $from === 1 || $this->sign($open, ...self::OPEN) && $this->close($open) === $to - 1;
    }

    /** where the parts between the commas start and end. @return array{int, int}[] */
    private function parts(int $open): array
    {
        $close = $this->close($open) ?? throw new SyntaxError('error-extra-other', 0);
        $parts = [];
        for ($i = $from = $open + 1, $depth = 0; $i <= $close; $i++) {
            if (!$depth && ($this->sign($i, ',') || $i === $close)) {
                // a comma at the end of a list is fine
                if ($i > $from || $i < $close) {
                    $parts[] = [$from, $i];
                }
                $from = $i + 1;
            }
            $depth += $this->depth($i);
        }
        return $parts;
    }

    /** variables that get a value between these tokens. @return string[] */
    private function assigned(int $from, int $to): array
    {
        $names = [];
        for ($i = $from; $i < $to; $i++) {
            $index = $this->sign($i + 1, '[') ? $this->close($i + 1) : null;
            if ($this->at($i)->type === 'id' && ($this->sign($i + 1, ':=') || $index && $this->sign($index + 1, ':=') || $this->isChange($i) || $this->isStep($i))) {
                $names[] = strtolower($this->at($i)->value);
            } elseif ($this->word($i, 'set', 'set_var') && $this->sign($i + 1, '(')) {
                $names[] = strtolower((string)$this->at($i + 2)->value);
            }
        }
        return $names;
    }

    /** function small(a) := lcase(a); */
    private function functions(): void
    {
        $known = [];
        for ($i = 0; $this->at($i); $i++) {
            if (!$this->word($i, 'function') || !$this->starts($i) || $this->at($i + 1)->type !== 'id') {
                continue;
            }
            $bad = new SyntaxError('error-extra-function', 0);
            $name = strtolower($this->at($i + 1)->value);
            $close = $this->sign($i + 2, '(') ? $this->close($i + 2) : null;
            if ($close === null || !$this->sign($close + 1, ':=') || $this->sign($i - 1, '(') || isset($known[$name]) || isset(Evaluator::ARGS[$name]) || self::isCall($name)) {
                throw $bad;
            }
            $names = [];
            foreach ($this->parts($i + 2) as [$from, $to]) {
                $names[] = $to - $from === 1 && $this->at($from)->type === 'id' ? strtolower($this->at($from)->value) : throw $bad;
            }
            $end = $this->next($close + 2, ';') ?? throw $bad;
            if ($end === $close + 2 || $names !== array_unique($names) || $this->assigned($close + 2, $end)) {
                throw $bad;
            }
            for ($at = $close + 2; $at < $end; $at++) {
                if ($this->word($at, 'return', 'function', 'for', $name)) {
                    throw $bad;
                }
            }
            $known[$name] = [$names, $this->piece($close + 2, $end)];
            $after = $this->at($end)->end;
            $this->swap($this->at($i)->start, $after + strspn($this->code, " \t\r\n", $after), '');
            $i--;
        }
        if (!$known) {
            return;
        }
        if ($this->at(0)->type === 'end') {
            throw new SyntaxError('error-extra-function', 0);
        }
        while (($i = $this->call(array_keys($known))) !== null) {
            [$names, $body] = $known[strtolower($this->at($i)->value)];
            $parts = $this->parts($i + 1);
            $end = $this->close($i + 1);
            if (count($parts) !== count($names) || $this->assigned($i + 2, $end)) {
                throw new SyntaxError('error-extra-function', 0);
            }
            $values = array_combine($names, array_map(fn ($part) => $this->whole(...$part), $parts));
            $inside = new self($body);
            $last = count($inside->tokens) - 1;
            $text = $inside->piece(0, $last, $values);
            $this->swap($this->at($i)->start, $this->at($end)->end, $inside->single(0, $last) ? $text : "($text)");
        }
    }

    /** the last one of these calls, so what is inside another call comes first */
    private function call(array $names): ?int
    {
        for ($i = count($this->tokens) - 1; $i >= 0; $i--) {
            if ($this->word($i, ...$names) && $this->sign($i + 1, '(')) {
                return $i;
            }
        }
        return null;
    }

    /** for a in ["x", "y"] do b := b + count(a, summary) end */
    private function loops(): void
    {
        for ($i = 0; $this->at($i); $i++) {
            if (!$this->word($i, 'for') || !$this->starts($i) || $this->at($i + 1)->type !== 'id' || $this->sign($i + 1, ':=')) {
                continue;
            }
            $bad = new SyntaxError('error-extra-loop', 0);
            $name = strtolower($this->at($i + 1)->value);
            $do = $this->word($i + 2, 'in') ? $this->next($i + 3, 'do') : null;
            if ($do !== null && $this->range($i + 3, $do)) {
                $i--;
                continue;
            }
            $end = $do === null ? null : $this->next($do + 1, 'end');
            if ($end === null) {
                throw $bad;
            }
            $open = $i + 3;
            if (!$this->sign($open, ...self::OPEN)) {
                $open = $do === $open + 1 ? $this->list($open, $i) : null;
            } elseif ($this->close($open) !== $do - 1) {
                $open = null;
            }
            $last = $this->sign($end - 1, ';') ? $end - 1 : $end;
            $changed = $this->assigned($do + 1, $end);
            if ($open === null || $last <= $do + 1 || in_array($name, $changed, true)) {
                throw $bad;
            }
            for ($at = $do + 1; $at < $end; $at++) {
                if ($this->word($at, 'for') && $this->starts($at) && $this->word($at + 1, $name)) {
                    throw $bad;
                }
            }
            $first = $lines = [];
            foreach ($this->parts($open) as $number => [$from, $to]) {
                if ($this->assigned($from, $to)) {
                    throw $bad;
                }
                $value = $this->whole($from, $to);
                // a value that changes on the way has to be read before that
                for ($at = $from; $at < $to; $at++) {
                    if ($this->at($at)->type === 'id' && $this->word($at, ...$changed)) {
                        for ($new = $number + 1; stripos($this->code, "{$name}_$new") !== false || isset($first["{$name}_$new"]); $new++);
                        $first["{$name}_$new"] = "{$name}_$new := $value";
                        $value = "{$name}_$new";
                        break;
                    }
                }
                $lines[] = $this->piece($do + 1, $last, [$name => $value]);
                if (strlen(implode($lines)) > self::LONGEST) {
                    throw new SyntaxError('error-extra-long', 0);
                }
            }
            $more = $this->isValue($end + 1) || $this->word($end + 1, 'if', 'return', 'for') || $this->sign($end + 1, '(', '!', '[');
            $this->swap($this->at($i)->start, $this->at($end)->end, ($lines ? implode(";\n", [...$first, ...$lines]) : throw $bad) . ($more ? ';' : ''));
            $i--;
        }
    }

    /** 1..3 is [1, 2, 3] */
    private function range(int $from, int $to): bool
    {
        $text = $to > $from ? $this->piece($from, $to) : '';
        if (!preg_match('/^(-?\d{1,9})\s*\.\.\s*(-?\d{1,9})\s*$/D', $text, $m) || $m[1] > $m[2]) {
            return false;
        }
        if ($m[2] - $m[1] > 1000) {
            throw new SyntaxError('error-extra-long', 0);
        }
        $this->swap($this->at($from)->start, $this->at($to - 1)->end, '[' . implode(', ', range((int)$m[1], (int)$m[2])) . ']');
        return true;
    }

    /** where the list is that a variable got before this, when it's only set once and has nothing but values in it */
    private function list(int $name, int $before): ?int
    {
        $name = strtolower((string)$this->at($name)->value);
        if (count(array_keys($this->assigned(0, count($this->tokens) - 1), $name, true)) !== 1) {
            return null;
        }
        for ($i = $depth = 0; $i < $before; $i++) {
            $depth += $this->depth($i);
            if (!$depth && $this->starts($i) && $this->word($i, $name) && $this->sign($i + 1, ':=') && $this->sign($i + 2, '[')) {
                $close = $this->close($i + 2);
                for ($at = $i + 3; $at < $close; $at++) {
                    if ($this->at($at)->type === 'id') {
                        return null;
                    }
                }
                return $close && $this->sign($close + 1, ';') ? $i + 2 : null;
            }
        }
        return null;
    }

    /** if a then return b elseif c then return d else return e end */
    private function chains(): void
    {
        for ($i = 0, $depth = 0; $this->at($i); $i++) {
            $depth += $this->depth($i);
            if ($depth || !$this->word($i, 'if') || $i && !$this->sign($i - 1, ';') || !$this->opens($i)) {
                continue;
            }
            $then = $this->next($i + 1, 'then') ?? throw new SyntaxError('error-extra-other', 0);
            if ($this->next($then + 1, 'return', 'else', 'end', ...self::ELSEIF) !== $this->next($then + 1, 'return')) {
                continue;
            }
            $lines = [];
            $check = $this->whole($i + 1, $then, true);
            for ($at = $then; !$this->word($at, 'end'); $at = $next) {
                $next = $this->next($at + 1, 'else', 'end', ...self::ELSEIF);
                $return = $this->next($at + 1, 'return', 'else', 'end', ...self::ELSEIF);
                // the end can have a ; before it
                $last = $next !== null && $this->sign($next - 1, ';') ? $next - 1 : $next;
                if ($next === null || $return >= $last - 1 || $return > $at + 1 && !$this->sign($return - 1, ';') || $this->next($return + 1, ';', 'return', 'else', 'end', ...self::ELSEIF) !== $last) {
                    throw new SyntaxError('error-extra-return', 0);
                }
                if ($this->postfix($return + 1, $last) !== null) {
                    throw new SyntaxError('error-extra-return', 0);
                }
                $lines[] = 'return ' . ($return > $at + 1
                    ? '(' . $this->piece($at + 1, $return, notes: true) . ' ' . $this->piece($return + 1, $last, notes: true) . ')'
                    : $this->whole($return + 1, $last, true)) . ($check === null ? '' : " if $check");
                if ($check === null && !$this->word($next, 'end')) {
                    throw new SyntaxError('error-extra-return', 0);
                }
                $check = null;
                if ($this->word($next, ...self::ELSEIF)) {
                    $then = $this->next($next + 1, 'then') ?? throw new SyntaxError('error-extra-return', 0);
                    $check = $this->whole($next + 1, $then, true);
                    $next = $then;
                }
            }
            $this->swap($this->at($i)->start, $this->at($at)->end, implode(";\n", $lines));
        }
    }

    /** then x := 1; y := 2 end, a wiki wants brackets around that */
    private function blocks(): void
    {
        for ($i = count($this->tokens) - 1; $i >= 0; $i--) {
            if (!$this->word($i, 'then', 'else') || $this->at($i)->type !== 'keyword') {
                continue;
            }
            $end = $this->next($i + 1, 'else', 'end', ...self::ELSEIF);
            for ($at = $i + 1, $depth = 0, $lines = false; $end !== null && $at < $end; $at++) {
                $lines = $lines || !$depth && ($this->sign($at, ';', ':=') || $this->isChange($at) || $this->isStep($at));
                $depth += $this->depth($at);
            }
            if ($lines) {
                $this->swap($this->at($i + 1)->start, $this->at($end - 1)->end, '(' . $this->piece($i + 1, $end, notes: true) . ')');
            }
        }
    }

    /** the "if" when a line inside it is what the wiki stumbled over */
    private function block(int $i): ?string
    {
        for ($at = $i - 1; $at > 0; $at--) {
            if ($this->word($at, 'then', 'else') && $this->at($at)->type === 'keyword') {
                $end = $this->next($at + 1, 'else', 'end', ...self::ELSEIF);
                return $end !== null && $end > $i && $this->next($at + 1, ';', ':=', 'else', 'end') !== $end ? $this->piece($at, $at + 2) . ($this->sign($i, ':=') ? ' :=' : ' ... ;') : null;
            }
        }
        return null;
    }

    private function elseif(): void
    {
        for ($i = 0; $this->at($i); $i++) {
            if (!$this->word($i, ...self::ELSEIF) || $this->at($i)->type !== 'id' || !$i || $this->sign($i + 1, ':=')) {
                continue;
            }
            // counts from here as if it was an if of its own
            $end = $this->next($i + 1, 'end') ?? throw new SyntaxError('error-extra-other', 0);
            $this->swap($this->at($end)->end, $this->at($end)->end, ' end');
            $this->swap($this->at($i)->start, $this->at($i)->end, 'else if');
        }
    }

    private function changes(): void
    {
        for ($i = 0; $this->at($i); $i++) {
            if ($this->isStep($i)) {
                $this->swap($this->at($i)->start, $this->at($i + 2)->end, "{$this->at($i)->value} := {$this->at($i)->value} {$this->at($i + 1)->value} 1");
            }
            if (!$this->isChange($i)) {
                continue;
            }
            for ($end = $i + 3, $depth = 0; $this->at($end)->type !== 'end' && !(!$depth && $this->sign($end, ';', ')')); $end++) {
                $depth += $this->depth($end);
            }
            $name = $this->at($i)->value;
            $this->swap($this->at($i)->start, $this->at($end - 1)->end, "$name := $name {$this->at($i + 1)->value} " . $this->whole($i + 3, $end, true));
        }
    }

    /** math with bits, only with what is left after dividing */
    private function bits(): void
    {
        while (($i = $this->call(self::BITS)) !== null) {
            $name = strtolower($this->at($i)->value);
            $bad = new SyntaxError('error-extra-bits', 0, [$name]);
            $parts = $this->parts($i + 1);
            if (count($parts) !== 2) {
                throw $bad;
            }
            [$first, $second] = array_map(fn ($part) => $this->whole(...$part), $parts);
            $number = fn (array $part) => $part[1] - $part[0] === 1 && $this->at($part[0])->type === 'int' ? $this->at($part[0])->value : null;
            $mask = $number($parts[1]);
            if ($mask === null && str_starts_with($name, 'bit_')) {
                [$first, $mask] = [$second, $number($parts[0])];
            }
            if ($mask === null || $mask > (str_starts_with($name, 'bit_') ? 2 ** 52 : 52)) {
                throw $bad;
            }
            // always from 0, also for numbers below zero
            $rest = static fn (int $size) => $size === 1 ? '0' : (self::positive($first) ? "$first % $size" : "($first % $size + $size) % $size");
            $and = [];
            for ($bit = 0; $mask >> $bit && $bit < 53; $bit++) {
                $from = $bit;
                while ($mask >> $bit & 1) {
                    $bit++;
                }
                if ($bit > $from) {
                    $and[] = $rest(1 << $bit) . ($from ? ' - ' . $rest(1 << $from) : '');
                }
            }
            $and = $and ? implode(' + ', $and) : '0';
            // % drops the part after the point, but + - * and / don't
            $whole = self::integer($first) ? $first : (str_starts_with($first, '(') ? "int$first" : "int($first)");
            $size = str_starts_with($name, 'bit_') ? 0 : 1 << $mask;
            $text = match ($name) {
                'bit_and' => "($and)",
                'bit_or' => "($whole + $mask - ($and))",
                'bit_xor' => "($whole + $mask - 2 * ($and))",
                'shift_left' => "($whole * $size)",
                'shift_right' => "(($whole - {$rest($size)}) / $size)",
            };
            $this->swap($this->at($i)->start, $this->at($this->close($i + 1))->end, $text);
        }
    }

    /** a number that is never below zero */
    private static function positive(string $value): bool
    {
        $name = strtolower($value);
        return (Catalog::variable($name)['type'] ?? '') === 'int' && !preg_match('/delta|namespace/', $name) || preg_match('/^(?:length|strlen|count|rcount|ircount)\(/', $value);
    }

    /** a number without a point, and never a text */
    private static function integer(string $code): bool
    {
        try {
            return self::isInteger((new Filter($code))->root);
        } catch (SyntaxError) {
            return false;
        }
    }

    private static function isInteger(Node $node): bool
    {
        return match (true) {
            $node->type === 'atom' => $node->token->type === 'int' || $node->isVar() && (Catalog::variable($node->name())['type'] ?? '') === 'int',
            $node->type === 'call' => in_array(strtolower($node->op), ['int', 'length', 'strlen', 'count', 'rcount', 'ircount'], true),
            $node->type === 'unary' => self::isInteger($node->children[0]),
            $node->op === '%' => true,
            in_array($node->op, ['+', '-', '*'], true) => self::isInteger($node->children[0]) && self::isInteger($node->children[1]),
            default => false,
        };
    }

    /** a !rlike b */
    private function inverted(int $i): ?array
    {
        $first = $this->valueStart($i - 1);
        $last = $this->valueEnd($i + 2);
        if ($first === null || $last === null) {
            return null;
        }
        [$start, $end] = [$this->at($first)->start, $this->at($last)->end];
        $word = $this->at($i + 1);
        return [$start, $end, '!(' . substr($this->code, $start, $this->at($i)->start - $start) . strtolower($word->value) . substr($this->code, $word->end, $end - $word->end) . ')', true,
            ['error-inverted', [substr($this->code, $this->at($i)->start, $word->end - $this->at($i)->start), strtolower($word->value)]]];
    }

    /** first token of the value that ends here */
    private function valueStart(int $i): ?int
    {
        while ($this->sign($i, ...self::CLOSE)) {
            $list = $this->sign($i, ']');
            for ($depth = 0; $i >= 0; $i--) {
                $depth += $this->depth($i);
                if (!$depth) {
                    break;
                }
            }
            if ($i < 0) {
                return null;
            }
            $name = $this->at($i - 1)?->type === 'id' && !$this->word($i - 1, ...self::WORDS);
            if (!$list) {
                $i -= $name ? 1 : 0;
                break;
            }
            if (!$name && !$this->sign($i - 1, ...self::CLOSE)) {
                break;
            }
            // a[1], the value is what stands before it
            $i--;
        }
        if (!$this->sign($i, ...self::OPEN) && !$this->isValue($i)) {
            return null;
        }
        if ($this->sign($i - 1, '+', '-') && ($i < 2 || $this->at($i - 2)->type === 'op' || $this->at($i - 2)->type === 'keyword' && !$this->word($i - 2, 'true', 'false', 'null', 'end') || $this->sign($i - 2, '(', '[', ',', ';') || $this->word($i - 2, ...self::WORDS))) {
            $i--;
        }
        $before = $this->at($i - 1);
        return $before?->type === 'keyword' && isset(Evaluator::KEYWORDS[$before->value]) ? null : $i;
    }

    /** last token of the value that starts here */
    private function valueEnd(int $i): ?int
    {
        $i += $this->sign($i, '+', '-') ? 1 : 0;
        if ($this->at($i)?->type === 'id' && $this->sign($i + 1, '(')) {
            $i = $this->close($i + 1);
        } elseif ($this->sign($i, ...self::OPEN)) {
            $i = $this->close($i);
        } elseif (!$this->isValue($i)) {
            return null;
        }
        while ($i !== null && $this->sign($i + 1, '[')) {
            $i = $this->close($i + 1);
        }
        return $i;
    }

    /** every "return" between the lines of the filter, all at once */
    private function returns(): void
    {
        $lines = [];
        $any = false;
        for ($i = $from = $depth = 0; $this->at($i); $i++) {
            $depth += $this->depth($i);
            $any = $any || $this->isReturn($i);
            if (!$depth && $this->sign($i, ';') || $this->at($i)->type === 'end') {
                $lines[] = [$from, $i];
                $from = $i + 1;
            }
        }
        if ($any && $depth) {
            throw new SyntaxError('error-extra-return', 0);
        }
        if ($any) {
            $this->read($this->join($lines, 0));
        }
    }

    /** not a variable with this name */
    private function isReturn(int $i): bool
    {
        return $this->word($i, 'return') && !in_array('return', $this->assigned(0, count($this->tokens) - 1), true);
    }

    /** @param array{int, int}[] $lines first token of each line and the sign after it */
    private function join(array $lines, int $number): string
    {
        $start = $lines[$number][0] ? $this->at($lines[$number][0] - 1)->end : 0;
        for ($i = $number; $i < count($lines); $i++) {
            [$from, $to] = $lines[$i];
            $found = $this->readReturn($from, $to);
            if (!$found) {
                continue;
            }
            [$value, $check] = $found;
            $before = substr($this->code, $start, $this->at($from)->start - $start);
            $after = $i + 1 < count($lines) ? $this->join($lines, $i + 1) : '';
            $more = $i + 1 < count($lines) && array_filter(array_slice($lines, $i + 1), static fn ($line) => $line[1] > $line[0]);
            $plain = strtolower(trim($value, '() '));
            // nothing runs after a return without "if", and nothing can match after "return false if" alone
            if ($check === null ? $more : !$more && $plain === 'false') {
                throw new SyntaxError('error-extra-return', 0);
            }
            $after = $more ? trim($after, "; \n\r\t") : 'false' . rtrim($after);
            return $before . match (true) {
                $check === null => self::part($value, '') . substr($after, 5),
                // the last line says the same anyway
                $plain === 'false' && $after === 'true' => self::negative($check),
                $plain === 'true' && !$more => self::part($check, '') . substr($after, 5),
                $plain === 'true' && $after === 'false' => self::part($check, ''),
                $plain === 'false' => self::negative($check) . " &\n" . self::part($after, '&'),
                $plain === 'true' => self::part($check, '|') . " |\n" . self::part($after, '|'),
                !$more => 'if ' . self::part($check, 'if') . ' then ' . self::part($value, '') . ' else false end' . substr($after, 5),
                default => 'if ' . self::part($check, 'if') . ' then ' . self::part($value, '') . " else\n" . self::part($after, '') . "\nend",
            };
        }
        return substr($this->code, $start);
    }

    /** the code as one side of & or |, after "if", or after then and else when there is no sign. In brackets only when it needs them */
    private static function part(string $code, string $sign): string
    {
        try {
            $filter = new Filter($code);
        } catch (SyntaxError) {
            return "(\n$code\n)";
        }
        $node = $filter->root;
        $lines = in_array($node->type, ['statements', 'assign', 'assignindex', 'append'], true) || str_contains(substr($code, 0, $node->start) . substr($code, $node->end), ';');
        if ($lines || $sign !== '' && $node->type === 'if' || in_array($sign, ['&', '|'], true) && self::isMixed($node, $sign)) {
            return $node->brackets && $node->start === 0 && $node->end === strlen($code) ? $code : ($lines || str_contains($code, "\n") ? "(\n$code\n)" : "($code)");
        }
        return $node->brackets && !$filter->comments ? substr($code, $node->innerStart, $node->innerEnd - $node->innerStart) : $code;
    }

    /** a | b & c is read from the left, so every sign has to be the same */
    private static function isMixed(Node $node, string $sign): bool
    {
        return $node->type === 'logic' && ($node->op !== $sign || !$node->children[0]->brackets && self::isMixed($node->children[0], $sign));
    }

    private static function negative(string $code): string
    {
        try {
            $filter = new Filter($code);
            $node = $filter->root;
            if ($node->type === 'not' && !$filter->comments) {
                return self::part($node->children[0]->source($code), '&');
            }
            $code = $node->brackets === 1 && !$filter->comments && in_array($node->type, ['atom', 'call'], true) ? substr($code, $node->innerStart, $node->innerEnd - $node->innerStart) : $code;
        } catch (SyntaxError) {
        }
        return "!$code";
    }

    /** a value that stands alone between commas or brackets needs no brackets of its own */
    private function tidy(): void
    {
        for ($i = 1; $this->at($i); $i++) {
            if (!$this->sign($i, '(') || !$this->sign($i - 1, '(', ',', ':=')) {
                continue;
            }
            $close = $this->close($i);
            if ($close === null || !$this->sign($close + 1, ')', ',', ';') && $this->at($close + 1)->type !== 'end') {
                continue;
            }
            for ($at = $i + 1, $depth = 0; $at < $close && ($depth || !$this->sign($at, ';', ':=')); $at++) {
                $depth += $this->depth($at);
            }
            if ($at === $close) {
                $this->swap($this->at($close)->start, $this->at($close)->end, '');
                $this->swap($this->at($i)->start, $this->at($i)->end, '');
                $i--;
            }
        }
    }

    /**
     * "return a if b", "if b return a" and "return a"
     *
     * @return array{string, ?string}|null the value and the check, null when there is no return
     */
    private function readReturn(int $from, int $to): ?array
    {
        $found = array_filter(range($from, max($from, $to - 1)), fn ($i) => $i < $to && $this->isReturn($i));
        if (!$found) {
            return null;
        }
        $at = reset($found);
        $if = $this->postfix($at + 1, $to);
        if (count($found) > 1 || $at !== $from && ($if !== null || !$this->word($from, 'if') || $this->word($at - 1, 'then'))) {
            throw new SyntaxError('error-extra-return', 0);
        }
        try {
            $check = $if === null ? null : $this->line($if + 1, $to);
            return $at === $from
                ? [$this->line($at + 1, $if ?? $to), $check !== null && $this->word($if, 'unless') ? "(!$check)" : $check]
                : [$this->line($at + 1, $to), $this->line($from + 1, $at)];
        } catch (SyntaxError) {
            throw new SyntaxError('error-extra-return', 0);
        }
    }

    /** whole(), but a sign that is missing at the end of a line can't be guessed */
    private function line(int $from, int $to): string
    {
        for ($i = $from + 1; $i < $to; $i++) {
            $value = $this->isValue($i) || $this->sign($i, '(', '!');
            if ($value && ($this->isValue($i - 1) && !($this->at($i - 1)->type === 'id' && $this->sign($i, '(')) || $this->sign($i - 1, ...self::CLOSE) || $this->word($i - 1, 'end'))) {
                throw new SyntaxError('error-extra-return', 0);
            }
        }
        return $this->whole($from, $to, true);
    }

    /** where the "if" after a value is, the ones with then and end belong to the value */
    private function postfix(int $from, int $to): ?int
    {
        for ($i = $from, $depth = 0; $i < $to; $i++) {
            $depth += $this->depth($i) + ($this->opens($i) ? 1 : ($this->word($i, 'end') ? -1 : 0));
            if (!$depth && $i > $from && ($this->word($i, 'if') || $this->word($i, 'unless') && !$this->sign($i - 1, ...self::SIGNS))) {
                return $i;
            }
        }
        return null;
    }
}
