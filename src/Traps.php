<?php

namespace Ruleforge;

/** Rules that are fine to save but don't do what they look like. */
class Traps
{
    private const NAMESPACES = 'Talk|User|User talk|Wikipedia|Wikipedia talk|Project|Project talk|File|File talk|MediaWiki|Template|Template talk|Help|Category|Draft|Module|Portal';

    /** @var array[] [level, key, params, node, edits, safe] */
    private array $found = [];

    private function __construct(private readonly Filter $filter)
    {
    }

    /** @return array[] */
    public static function find(Filter $filter): array
    {
        $traps = new self($filter);
        foreach ($filter->nodes() as $node) {
            $traps->grouped($node);
            $traps->list($node);
            $traps->words($node);
            $traps->groups($node);
            $traps->title($node);
            $traps->time($node);
            $traps->pattern($node);
        }
        foreach ($filter->chains() as $node) {
            $traps->lonely($node);
            $traps->opposite($node);
        }
        return $traps->found;
    }

    private function add(string $level, string $key, array $params, Node $node, ?array $edits = null, bool $safe = false): void
    {
        $this->found[] = [$level, $key, $params, $node, $edits, $safe];
    }

    private function text(Node $node): string
    {
        return $node->source($this->filter->code);
    }

    private function inner(Node $node): string
    {
        return substr($this->filter->code, $node->innerStart, $node->innerEnd - $node->innerStart);
    }

    private static function value(Node $node): bool
    {
        return $node->isString() || $node->isNumber();
    }

    /** x == ("a" | "b") */
    private function grouped(Node $node): void
    {
        if (in_array($node->type, ['compare', 'keyword'], true)) {
            [$text, $value] = $node->children;
            $all = $value->type === 'logic' && $value->op === '|' ? $value->chain() : [];
            $call = ['=' => 'equals_to_any', '==' => 'equals_to_any', 'contains' => 'contains_any'][$node->op] ?? null;
            if ($all && $call && array_filter($all, self::value(...)) === $all) {
                $edit = "$call(" . $this->text($text) . ', ' . implode(', ', array_map($this->text(...), $all)) . ')';
                $this->add('warning', 'warning-value-or', [$this->text($value)], $value, [[$node->innerStart, $node->innerEnd, $edit]]);
            }
        }
    }

    /** summary contains "a" | "b", where "b" alone is always true */
    private function lonely(Node $node): void
    {
        $parts = $node->chain();
        if (array_filter($parts, self::value(...)) === $parts) {
            return;
        }
        $before = null;
        foreach ($parts as $part) {
            if (!self::value($part)) {
                $before = $part;
                continue;
            }
            $edit = null;
            if ($before && in_array($before->type, ['compare', 'keyword'], true)) {
                [$left, $right] = $before->children;
                $edit = self::value($right) ? $this->text($left) . " $before->op " . $this->text($part)
                    : (self::value($left) ? $this->text($part) . " $before->op " . $this->text($right) : null);
            }
            $true = Value::from($part->value())->bool();
            $this->add('warning', $true ? 'warning-value-true' : 'warning-value-false', [$this->text($part)], $part, $edit ? [[$part->start, $part->end, $edit]] : null);
        }
    }

    private function list(Node $node): void
    {
        $many = ['contains_any', 'contains_all', 'equals_to_any', 'ccnorm_contains_any', 'ccnorm_contains_all', 'ip_in_ranges'];
        if ($node->type === 'call' && in_array($node->op, $many, true)) {
            foreach (array_slice($node->children, 1) as $child) {
                if ($child->type === 'array' && $child->children) {
                    $items = implode(', ', array_map($this->text(...), $child->children));
                    $this->add('warning', 'warning-list-in-call', [$node->op], $child, [[$child->start, $child->end, $items]]);
                }
            }
        }
        // count(added_lines, "x"), the word goes first
        if ($node->type === 'call' && in_array($node->op, ['count', 'rcount', 'ircount', 'get_matches'], true) && count($node->children) === 2) {
            [$first, $second] = $node->children;
            if ($first->isVar() && $second->isString() && !isset($this->filter->assigned[$first->name()])) {
                $this->add('warning', 'warning-count-order', [$node->op], $node, [[$first->start, $first->end, $this->text($second)], [$second->start, $second->end, $this->text($first)]]);
            }
        }
        if ($node->type === 'keyword' && $node->op === 'contains' && $node->children[1]->type === 'array' && $node->children[1]->children) {
            [$text, $list] = $node->children;
            $items = implode(', ', array_map($this->text(...), $list->children));
            $this->add('warning', 'warning-list-contains', [], $list, [[$node->innerStart, $node->innerEnd, 'contains_any(' . $this->text($text) . ", $items)"]]);
        }
        if ($node->type === 'compare' && in_array($node->op, ['=', '==', '!='], true)) {
            foreach ([[0, 1], [1, 0]] as [$a, $b]) {
                [$flag, $value] = [$node->children[$a], $node->children[$b]];
                if ($flag->isVar() && $this->filter->type($flag) === 'bool' && $value->isString() && in_array(strtolower($value->value()), ['true', 'false'], true)) {
                    $this->add('warning', 'warning-bool-text', [$this->text($flag), $this->text($value)], $value, [[$value->start, $value->end, strtolower($value->value())]]);
                }
            }
        }
    }

    /** stars, pipes and empty texts */
    private function words(Node $node): void
    {
        [$left, $right] = $node->children + [null, null];
        if ($node->type === 'keyword' && in_array($node->op, ['contains', 'in'], true)) {
            [$text, $word] = $node->op === 'in' ? [$right, $left] : [$left, $right];
            if ($word->isString() && $word->value() === '') {
                $this->add('warning', 'warning-empty-text', [], $node);
                return;
            }
            $big = $word->isVar() && $text->isString() ? $word->name() : '';
            if ($big !== '' && (preg_match('/_(?:lines|wikitext|links|diff|pst|groups|rights)$/', $big) || $big === 'summary')) {
                $this->add('warning', 'warning-other-way', [$this->text($word), $this->text($text)], $node, [[$node->innerStart, $node->innerEnd, $this->text($word) . ' contains ' . $this->text($text)]]);
            }
        }
        $compare = $node->type === 'compare' && in_array($node->op, ['=', '==', '!='], true);
        $words = match (true) {
            $compare, $node->type === 'keyword' && $node->op === 'contains' => [$right],
            $node->type === 'call' && in_array($node->op, ['contains_any', 'contains_all', 'equals_to_any'], true) => array_slice($node->children, 1),
            default => [],
        };
        foreach ($words as $word) {
            if (!$word->isString()) {
                continue;
            }
            $value = $word->value();
            if ($compare && $left->isVar() && preg_match('/^\*.|.\*$/su', $value) && !str_contains($value, '/*')) {
                $edit = $this->text($left) . ' like ' . $this->text($word);
                $this->add('warning', 'warning-star', [], $word, [[$node->innerStart, $node->innerEnd, $node->op === '!=' ? "!($edit)" : $edit]]);
            } elseif (preg_match('/^[\p{L}\p{M}\p{N} .-]+(?:\|[\p{L}\p{M}\p{N} .-]+)+$/u', $value)) {
                $items = implode(', ', array_map(Tokenizer::quote(...), explode('|', $value)));
                $edit = $node->type === 'call' ? [[$word->start, $word->end, $items]]
                    : [[$node->innerStart, $node->innerEnd, ($node->op === '!=' ? '!' : '') . ($compare ? 'equals_to_any(' : 'contains_any(') . $this->text($left) . ", $items)"]];
                $this->add('hint', 'hint-pipe', [], $word, $node->op === 'contains_all' ? null : $edit);
            }
        }
        if ($node->type === 'keyword' && in_array($node->op, ['like', 'matches'], true) && $right->isString()
            && $left->isVar() && $this->filter->type($left) === 'string' && !preg_match('/[*?\[\]\\\\]/', $right->value())
        ) {
            $this->add('hint', 'hint-like-plain', [$node->op], $node, [[$node->innerStart, $node->innerEnd, $this->text($left) . ' == ' . $this->text($right)]], true);
        }
    }

    private function groups(Node $node): void
    {
        $words = match (true) {
            $node->type === 'keyword' && $node->op === 'in' && $node->children[1]->isVar('user_groups') => [$node->children[0]],
            $node->type === 'keyword' && $node->op === 'contains' && $node->children[0]->isVar('user_groups') => [$node->children[1]],
            $node->type === 'call' && $node->op === 'contains_any' && ($node->children[0] ?? null)?->isVar('user_groups') => array_slice($node->children, 1),
            default => [],
        };
        foreach ($words as $word) {
            $name = $word->isString() ? $word->value() : '';
            if (in_array(strtolower($name), ['admin', 'admins', 'administrator', 'administrators'], true)) {
                $this->add('warning', 'warning-admin', [$name], $word, [[$word->start, $word->end, '"sysop"']]);
            } elseif ($name !== strtolower($name)) {
                $this->add('hint', 'hint-group-small', [$name], $word, [[$word->start, $word->end, Tokenizer::quote(strtolower($name))]]);
            }
        }
    }

    private function title(Node $node): void
    {
        $find = $node->type === 'keyword' || $node->type === 'compare' || $node->type === 'call' && in_array($node->op, ['contains_any', 'equals_to_any'], true);
        $text = $node->children[0] ?? null;
        $name = $text?->isVar() ? Catalog::deprecated()[$text->name()] ?? $text->name() : '';
        if (!$find || !str_ends_with($name, '_title') && !str_ends_with($name, '_prefixedtitle')) {
            return;
        }
        $regex = in_array($node->op, ['rlike', 'irlike', 'regex'], true);
        foreach (array_slice($node->children, 1) as $word) {
            if (!$word->isString()) {
                continue;
            }
            $value = $word->value();
            if (str_ends_with($name, '_title') && preg_match('/^' . ($regex ? '\^' : '') . '(?:' . self::NAMESPACES . '):/', $value)) {
                $full = str_replace('_title', '_prefixedtitle', $name);
                $this->add('warning', 'warning-title-namespace', [$name, $full], $text, [[$text->start, $text->end, $full]]);
            }
            if (!$regex && preg_match('/[\p{L}\p{N})]_[\p{L}\p{N}(]/u', $value)) {
                $this->add('warning', 'warning-underscore', [], $word, [[$word->start, $word->end, Tokenizer::quote(str_replace('_', ' ', $value))]]);
            }
        }
    }

    /** user_age < 7 is seven seconds */
    private function time(Node $node): void
    {
        if ($node->type !== 'compare' || !in_array($node->op, ['<', '>', '<=', '>='], true)) {
            return;
        }
        foreach ([[0, 1], [1, 0]] as [$a, $b]) {
            [$age, $number] = [$node->children[$a], $node->children[$b]];
            if ($age->isVar() && str_ends_with($age->name(), '_age') && $number->token?->type === 'int' && $number->value() > 1 && $number->value() <= 60) {
                $this->add('hint', 'hint-seconds', [$age->name(), $number->value()], $number, [[$number->start, $number->end, (string)($number->value() * 86400)]]);
            }
        }
    }

    /** ^...$ is about the whole text, (?m) would change that */
    private static function whole(string $plain): bool
    {
        $depth = 0;
        $parts = [''];
        foreach (mb_str_split($plain) as $sign) {
            $depth += ['(' => 1, ')' => -1][$sign] ?? 0;
            if ($sign === '|' && $depth === 0) {
                $parts[] = '';
            } else {
                $parts[count($parts) - 1] .= $sign;
            }
        }
        return !preg_grep('/^\^[^^$]*\$$/', $parts, PREG_GREP_INVERT);
    }

    private function pattern(Node $node): void
    {
        $keyword = $node->type === 'keyword' && in_array($node->op, ['rlike', 'irlike', 'regex'], true);
        $call = $node->type === 'call' && in_array($node->op, ['rcount', 'ircount'], true) && count($node->children) === 2;
        if (!$keyword && !$call) {
            $this->diff($node);
            return;
        }
        [$text, $part] = $keyword ? $node->children : array_reverse($node->children);
        $regex = $this->filter->constant($part)?->string();
        if ($regex === null) {
            return;
        }
        $plain = preg_replace('/\\\\(?:[xopPkg]\{[^}]*\}|.)|\[\^?\]?(?:\\\\.|\[:\w+:\]|[^\]])*\]/su', '', $regex);
        if ($part->isString() && $keyword && preg_match('~^/(.+)/([imsux]+)$~s', $regex, $m)) {
            $op = str_contains($m[2], 'i') ? 'irlike' : $node->op;
            $this->add('warning', 'warning-regex-slashes', [], $part, [[$node->innerStart, $node->innerEnd, $this->text($text) . " $op " . Tokenizer::quoteRegex(str_replace('\/', '/', $m[1]))]]);
            return;
        }
        if (preg_match('/\{(?:,\d+\}|\d+,?\d*(?![\d,}]))/', $plain, $m)) {
            $better = preg_match('/^\{,(\d+)\}$/', $m[0], $n) ? "{0,$n[1]}" : null;
            $at = $part->isString() ? strpos($this->inner($part), $m[0]) : false;
            $better ? $this->add('hint', 'hint-regex-upto', [$m[0], $better], $part, $at === false ? null : [[$part->innerStart + $at, $part->innerStart + $at + strlen($m[0]), $better]], true)
                : $this->add('warning', 'warning-regex-braces', [$m[0]], $part);
        }
        if (preg_match('/\p{M}\\\\b|\\\\b\p{M}/u', $regex)) {
            $edge = '(?![\p{L}\p{M}\p{N}_])';
            $source = $this->inner($part);
            $edits = [];
            preg_match_all('/(?<=\p{M})\\\\b/u', $source, $m, PREG_OFFSET_CAPTURE);
            foreach ($m[0] as [$sign, $at]) {
                $edits[] = [$part->innerStart + $at, $part->innerStart + $at + 2, $edge];
            }
            $this->add('warning', 'warning-regex-edge', [], $part, $part->isString() && $edits ? $edits : null);
        }
        $list = $text->isVar() && preg_match('/_lines(?:_pst)?$/', $text->name());
        // a redirect only works at the very start, so ^ is right there
        $lines = preg_match('/\(\?[a-z]*m/', $regex) || str_contains($regex, '\A') || preg_match('/^\^(?:\\\\s[*+?]?)*#[^|^]*(?:redirect|अनुप्रेषित)[^|^]*$/iu', $regex);
        if ($list && !$lines && !self::whole($plain) && (str_starts_with($plain, '^') || preg_match('/\$$|[|(]\^|\$[|)]/', $plain)) && !preg_match('/\\\\[nR]|\n/', $regex)) {
            $this->add('hint', 'hint-lines', [$text->name()], $part, $part->isString() ? [[$part->innerStart + 1, $part->innerStart + 1, '(?m)']] : null);
        }
        $this->diff($node, $regex);
    }

    /** edit_diff has more than what was added */
    private function diff(Node $node, string $regex = ''): void
    {
        if (!in_array($node->type, ['keyword', 'call'], true) || preg_match('/[+@-]|\\\\n/', $regex)) {
            return;
        }
        foreach ($node->children as $child) {
            if ($child->isVar('edit_diff') || $child->isVar('edit_diff_pst')) {
                $better = $child->isVar('edit_diff') ? 'added_lines' : 'added_lines_pst';
                $this->add('hint', 'hint-diff', [$child->name(), $better], $child, [[$child->start, $child->end, $better]]);
            }
        }
    }

    /** a == 1 & a == 2 is never true, a != 1 | a != 2 always is */
    private function opposite(Node $node): void
    {
        $signs = $node->op === '&' ? ['=', '==', '==='] : ['!=', '!=='];
        $seen = [];
        $parts = $node->chain();
        foreach ($parts as $part) {
            if ($part->type === 'compare' && in_array($part->op, $signs, true) && $part->children[0]->isVar() && self::value($part->children[1])) {
                $seen[$part->children[0]->name()][Value::from($part->children[1]->value())->string()] = $part;
            }
        }
        foreach ($seen as $name => $values) {
            if (count($values) < 2 || isset($this->filter->assigned[$name])) {
                continue;
            }
            $edit = null;
            if (count($values) === count($parts)) {
                $list = implode(', ', array_map(fn ($part) => $this->text($part->children[1]), $values));
                $edit = [[$node->innerStart, $node->innerEnd, ($node->op === '&' ? '' : '!') . "equals_to_any($name, $list)"]];
            }
            $this->add('warning', $node->op === '&' ? 'warning-never-both' : 'warning-always-one', [$name], end($values), $edit);
        }
    }
}
