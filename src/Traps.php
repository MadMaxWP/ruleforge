<?php

namespace Ruleforge;

/** Rules that are fine to save but don't do what they look like. */
class Traps
{
    private const NAMESPACES = [
        'Talk' => 1, 'User' => 2, 'User talk' => 3, 'Wikipedia' => 4, 'Wikipedia talk' => 5, 'Project' => 4, 'Project talk' => 5, 'File' => 6, 'File talk' => 7,
        'MediaWiki' => 8, 'Template' => 10, 'Template talk' => 11, 'Help' => 12, 'Category' => 14, 'Draft' => 118, 'Module' => 828, 'Portal' => 100,
    ];

    private const VALUES = ['user_type' => ['named', 'temp', 'ip', 'external', 'unknown'], 'action' => Catalog::ACTIONS];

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
            $traps->useless($node);
            $traps->mixed($node);
            $traps->always($node);
            $traps->position($node);
            $traps->fixed($node);
            $traps->plain($node);
            $traps->types($node);
        }
        foreach ($filter->chains() as $node) {
            $traps->lonely($node);
            $traps->opposite($node);
            $traps->range($node);
            $traps->numbers($node);
            $traps->both($node);
        }
        $condition = $filter->condition();
        if ($condition && $condition->type !== 'logic') {
            $traps->alwaysTrue($condition);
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

    /** !a like "b" is !(a like "b"), but !a == "b" would be (!a) == "b" */
    private function alone(Node $node, string $text): string
    {
        $code = preg_replace('~/\*.*?\*/~s', ' ', substr($this->filter->code, 0, $node->start));
        $after = ltrim(preg_replace('~/\*.*?\*/~s', ' ', substr($this->filter->code, $node->end)));
        $free = preg_match('/(?:^|[(,;&|?]|:=?|\bthen|\belse|\bif)\s*$/', $code) && preg_match('/^(?:$|[),;&|?:]|then\b|else\b|end\b)/', $after);
        return $free || $node->brackets ? $text : "($text)";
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
            // x := ...; 1 & ... only holds the place
            if (!self::value($part) || $part === $parts[0] && $part->isNumber() && $part->value() == 1) {
                $before = self::value($part) ? null : $part;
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
                // equals_to_any(user_groups, ["*"]) compares lists
                if ($child->type === 'array' && $child->children && ($node->op !== 'equals_to_any' || $this->filter->type($node->children[0]) !== 'array')) {
                    $items = implode(', ', array_map($this->text(...), $child->children));
                    $this->add('warning', 'warning-list-in-call', [$node->op], $child, [[$child->start, $child->end, $items]]);
                }
            }
        }
        // count(added_lines, "x"), the word goes first
        if ($node->type === 'call' && in_array($node->op, ['count', 'rcount', 'ircount', 'get_matches'], true) && count($node->children) === 2) {
            [$first, $second] = $node->children;
            if ($first->isVar() && !in_array($first->name(), ['action', 'user_name', 'user_type', 'account_name'], true) && $second->isString() && !isset($this->filter->assigned[$first->name()])) {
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
        // the extension puts one backslash too many before these, so they are never found. inside [ ] they work
        if ($node->type === 'keyword' && in_array($node->op, ['like', 'matches'], true) && $right->isString()
            && preg_match('/[\\\\^$(){}=!<>:#|]/', preg_replace('/\[[^\]]*\]/', '', $right->value()), $m)
        ) {
            // \* was meant as a real star
            $regex = preg_replace_callback('/\[!?[^\]]*\]|\\\\.|./us', static fn ($m) => match (true) {
                $m[0] === '*' => '.*',
                $m[0] === '?' => '.',
                strlen($m[0]) > 1 && $m[0][0] === '[' => str_replace('[!', '[^', $m[0]),
                default => preg_replace('/\\\\(?=[:=!<>#-])/', '', preg_quote(substr($m[0], strlen($m[0]) > 1 && $m[0][0] === '\\' ? 1 : 0))),
            }, $right->value());
            $regex = preg_replace(['/^\^\.\*/', '/\.\*\$$/'], '', "^$regex$");
            if (str_contains(preg_replace('/\[[^\]]*\]/', '', $right->value()), '|')) {
                $this->add('warning', 'warning-like-pipe', [$node->op], $right);
                return;
            }
            $this->add('warning', 'warning-like-signs', [$node->op, $m[0]], $right, $regex === '' ? null : [[$node->innerStart, $node->innerEnd, $this->text($left) . ' rlike ' . Tokenizer::quoteRegex($regex)]]);
        } elseif ($node->type === 'keyword' && in_array($node->op, ['like', 'matches'], true) && $right->isString()
            && $left->isVar() && $this->filter->type($left) === 'string' && !preg_match('/[*?\[\]\\\\]/', $right->value())
        ) {
            // like also takes a new line at the end, == doesn't. only names and titles never have one
            $this->add('hint', 'hint-like-plain', [$node->op], $node, [[$node->innerStart, $node->innerEnd, $this->alone($node, $this->text($left) . ' == ' . $this->text($right))]], (bool)preg_match('/^(?:action|\w+_(?:title|prefixedtitle|name|content_model))$/', $left->name()));
        } elseif ($node->type === 'keyword' && in_array($node->op, ['like', 'matches'], true) && $right->isString() && $left->isVar()
            && preg_match('/^(?:added|removed)_lines(?:_pst)?$/', $left->name()) && !preg_match('/[*?\[\]\\\\]/', $right->value())
        ) {
            $word = $this->text($right);
            $this->add('warning', 'warning-like-line', [$node->op, $left->name()], $node, [[$right->start, $right->end, $word[0] . '*' . substr($word, 1, -1) . '*' . $word[0]]]);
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
            if ($name === '*' && $node->op !== 'contains_any') {
                $this->add('warning', 'warning-everyone', [], $node);
            }
            if (in_array(strtolower($name), ['admin', 'admins', 'administrator', 'administrators'], true)) {
                $this->add('warning', 'warning-admin', [$name], $word, [[$word->start, $word->end, '"sysop"']]);
            } elseif ($name !== strtolower($name)) {
                $this->add('hint', 'hint-group-small', [$name], $word, [[$word->start, $word->end, Tokenizer::quote(strtolower($name))]]);
            }
        }
    }

    /** the filter is only about other namespaces, there Template:User:A/b has the title User:A/b */
    private function elsewhere(int $namespace): bool
    {
        $numbers = [];
        foreach ($this->filter->nodes() as $node) {
            $first = $node->children[0] ?? null;
            $is = $node->type === 'compare' && in_array($node->op, ['=', '==', '==='], true) || $node->type === 'call' && $node->op === 'equals_to_any';
            if ($is && $first?->isVar() && (Catalog::deprecated()[$first->name()] ?? $first->name()) === 'page_namespace') {
                foreach (array_slice($node->children, 1) as $number) {
                    $numbers[] = $number->isLiteral() ? (int)$number->value() : $namespace;
                }
            }
        }
        return $numbers && !in_array($namespace, $numbers, true);
    }

    private function title(Node $node): void
    {
        $same = in_array($node->op, ['=', '==', '===', '!=', '!==', 'equals_to_any'], true);
        $like = in_array($node->op, ['like', 'matches'], true);
        $regex = in_array($node->op, ['rlike', 'irlike', 'regex'], true);
        $part = in_array($node->op, ['contains', 'in', 'contains_any'], true);
        if (!in_array($node->type, ['compare', 'keyword', 'call'], true) || !$same && !$like && !$regex && !$part) {
            return;
        }
        $words = $node->children;
        $text = $node->op === 'in' ? array_pop($words) : array_shift($words);
        $name = $text?->isVar() ? Catalog::deprecated()[$text->name()] ?? $text->name() : '';
        if (!str_ends_with($name, '_title') && !str_ends_with($name, '_prefixedtitle')) {
            return;
        }
        foreach ($words as $word) {
            if (!$word->isString()) {
                continue;
            }
            $value = $word->value();
            if (str_ends_with($name, '_title') && preg_match('/^' . ($regex ? '(\^?)' : '()') . '(' . implode('|', array_keys(self::NAMESPACES)) . '):/', $value, $m) && !$this->elsewhere(self::NAMESPACES[$m[2]])) {
                $full = str_replace('_title', '_prefixedtitle', $name);
                // a page like Project:Deletion/User:A has it in the middle
                $start = $same || $like || $m[1] !== '';
                $this->add($start ? 'warning' : 'hint', $start ? 'warning-title-namespace' : 'hint-title-namespace', [$name, $full], $text, [[$text->start, $text->end, $full]]);
            }
            if (!$regex && preg_match('/[\p{L}\p{N})]_[\p{L}\p{N}(]/u', $value)) {
                $this->add('warning', 'warning-underscore', [], $word, [[$word->start, $word->end, Tokenizer::quote(str_replace('_', ' ', $value))]]);
            }
        }
    }

    /** the parts of a filter that are only asked if they are true */
    private function always(Node $node): void
    {
        $asked = match ($node->type) {
            'logic' => $node->children,
            'not', 'if' => [$node->children[0]],
            default => [],
        };
        if ($node->type === 'not' && $node->children[0]->isString()) {
            $this->add('warning', 'warning-value-true', [$this->text($node->children[0])], $node->children[0]);
        }
        foreach ($asked as $part) {
            $this->alwaysTrue($part);
        }
    }

    /** get_matches() and strpos() alone are true even when nothing was found */
    private function alwaysTrue(Node $part): void
    {
        $call = $this->filter->origin($part);
        if ($call->type !== 'call') {
            return;
        }
        if ($call->op === 'get_matches' && count($call->children) === 2) {
            [$regex, $text] = $call->children;
            $this->add('warning', 'warning-matches-alone', [], $part, $part === $call ? [[$part->innerStart, $part->innerEnd, '(' . $this->text($text) . ' rlike ' . $this->text($regex) . ')']] : null);
        } elseif ($call->op === 'strpos') {
            $this->add('warning', 'warning-strpos-alone', [], $part, [[$part->innerStart, $part->innerEnd, '(' . $this->text($part) . ' >= 0)']]);
        }
    }

    /** strpos() is 0 for a word at the very start */
    private function position(Node $node): void
    {
        [$left, $right] = $node->children + [null, null];
        if ($node->type === 'compare' && $left->type === 'call' && $left->op === 'strpos' && count($left->children) === 2 && $right->isNumber()
            // " (" is never at the start of a title
            && !preg_match('/^\s/', (string)$left->children[1]->value())
            && ($node->op === '>' && $right->value() === 0 || $node->op === '>=' && $right->value() === 1)
        ) {
            $this->add('hint', 'hint-strpos-start', [$node->op . ' ' . $this->text($right)], $node, [[$node->innerStart, $node->innerEnd, $this->text($left) . ' >= 0']]);
        }
    }

    /** a check that gives the same for all kinds of users or all actions */
    private function fixed(Node $node): void
    {
        if (!in_array($node->type, ['compare', 'keyword', 'call'], true) || $this->filter->type($node) !== 'bool') {
            return;
        }
        $names = [];
        foreach ($node->walk() as $part) {
            if ($part->isVar()) {
                $names[$part->name()] = true;
            } elseif (in_array($part->type, ['assign', 'assignindex', 'append', 'statements'], true)) {
                return;
            }
        }
        $name = array_key_first($names);
        $values = self::VALUES[$name] ?? null;
        // a wrong name of an action has its own tip
        if (count($names) !== 1 || !$values || isset($this->filter->assigned[$name]) || $name === 'action' && ($node->type === 'compare' || preg_match('/topic|post|header|reply/', $this->text($node)))) {
            return;
        }
        $answers = [];
        foreach ($values as $value) {
            try {
                $answers[] = (new Evaluator([$name => $value], 0.2))->matches($node);
            } catch (SyntaxError) {
                return;
            }
        }
        if (count(array_unique($answers)) === 1) {
            $this->add('warning', $answers[0] ? 'warning-every-value' : 'warning-no-value', [$name, implode(', ', $values)], $node);
        }
    }

    /** a check and its opposite, "a" in summary & !("a" in summary) */
    private function both(Node $node): void
    {
        $seen = [];
        foreach ($node->chain() as $part) {
            $check = $part;
            for ($yes = true; $check->type === 'not'; $yes = !$yes) {
                $check = $check->children[0];
            }
            $shape = $check->shape();
            if ($check->type === 'compare' && in_array($check->op, ['!=', '!=='], true)) {
                $yes = !$yes;
                $shape = str_replace(['compare!==', 'compare!='], ['compare===', 'compare=='], $shape);
            }
            // a tip about numbers or values says the same
            if (isset($seen[$shape][!$yes]) && !array_filter($this->found, static fn ($tip) => in_array($tip[1], ['warning-no-number', 'warning-any-number', 'warning-no-value', 'warning-every-value'], true) && $tip[3]->start >= $node->start && $tip[3]->end <= $node->end)) {
                $this->add('warning', $node->op === '&' ? 'warning-both-and' : 'warning-both-or', [$this->text($check)], $part);
                return;
            }
            $seen[$shape][$yes] = true;
        }
    }

    /** page_namespace == 0 & equals_to_any(page_namespace, 1, 2) */
    private function numbers(Node $node): void
    {
        $parts = $about = [];
        foreach ($node->chain() as $part) {
            $names = $numbers = [];
            foreach ($part->walk() as $piece) {
                if ($piece->isVar()) {
                    $names[$piece->name()] = true;
                } elseif ($piece->isLiteral()) {
                    $numbers[] = $piece->value();
                } elseif (!in_array($piece->type, ['compare', 'logic', 'not', 'keyword'], true) && $piece->op !== 'equals_to_any') {
                    continue 2;
                }
            }
            $name = array_key_first($names);
            $fits = isset(self::VALUES[$name]) ? $numbers === array_filter($numbers, is_string(...))
                : $part->type !== 'keyword' && (Catalog::variable($name ?? '')['type'] ?? '') === 'int' && $numbers === array_filter($numbers, is_int(...));
            if (count($names) === 1 && $fits && $this->filter->type($part) === 'bool' && !isset($this->filter->assigned[$name])) {
                $parts[$name][] = $part;
                $about[$name] = [...$about[$name] ?? [], ...$numbers];
            }
        }
        foreach ($parts as $name => $checks) {
            if (count($checks) < 2 || array_filter($this->found, static fn ($tip) => in_array($tip[1], ['warning-no-number', 'warning-any-number', 'warning-never-both', 'warning-always-one', 'warning-no-value', 'warning-every-value'], true) && $tip[2][0] === $name)) {
                continue;
            }
            $values = self::VALUES[$name] ?? [null, 0];
            foreach (isset(self::VALUES[$name]) ? [] : $about[$name] as $number) {
                array_push($values, $number - 1, $number, $number + 1);
            }
            $answers = [];
            foreach (array_unique($values, SORT_REGULAR) as $value) {
                $each = array_map(static fn ($check) => (new Evaluator([$name => $value], 0.2))->matches($check), $checks);
                $answers[] = $node->op === '&' ? !in_array(false, $each, true) : in_array(true, $each, true);
            }
            if (count(array_unique($answers)) === 1 && $answers[0] === ($node->op === '|')) {
                $params = isset(self::VALUES[$name]) ? [$name, implode(', ', self::VALUES[$name])] : [$name];
                $key = $node->op === '&' ? ['warning-no-number', 'warning-no-value'] : ['warning-any-number', 'warning-every-value'];
                $this->add('warning', $key[count($params) - 1], $params, end($checks));
            }
        }
    }

    /** a pattern where only plain text is looked for, "(a|b)" in summary */
    private function plain(Node $node): void
    {
        $call = $node->type === 'call' && in_array($node->op, ['contains_any', 'contains_all', 'count', 'str_replace'], true);
        if (!$call && ($node->type !== 'keyword' || !in_array($node->op, ['in', 'contains'], true))) {
            return;
        }
        [$left, $right] = $node->children + [null, null];
        $words = match (true) {
            $node->op === 'count' => $right ? [$left] : [],
            $node->op === 'str_replace' => $right ? [$right] : [],
            $call => array_slice($node->children, 1),
            default => [$node->op === 'in' ? $left : $right],
        };
        foreach ($words as $word) {
            $value = $word->isString() ? $word->value() : '';
            // [[File:A (b|c)]] is wikitext
            $links = preg_replace('/\[\[[^\]]*\]\]/', '', $value);
            if (preg_match('/\((?:\?:)?[^()\[\]{}]+\|[^()\[\]{}]*\)|\\\\[bdws]|\\\\[.()\[{]|\.[*+]|\[[a-z]-[a-z]\]|^\\\\[^\w\s]$/iu', $links) && Regex::problem($value) === null) {
                $text = $node->op === 'in' ? $right : $left;
                $edit = $call ? null : [[$node->innerStart, $node->innerEnd, $this->alone($node, $this->text($text) . ' rlike ' . $this->text($word))]];
                if ($node->op === 'str_replace') {
                    $this->add('warning', 'warning-replace-pattern', [], $word, [[$node->innerStart, $node->innerStart + strlen('str_replace'), 'str_replace_regexp']]);
                    continue;
                }
                $this->add('warning', 'warning-pattern-as-text', [$node->op], $word, $edit);
            }
        }
    }

    /** signs that never fit where they are */
    private function misplaced(string $regex, Node $part): bool
    {
        $free = preg_replace('/\[\^?\]?(?:\\\\.|\[:\w+:\]|[^\]\\\\])*\]/su', '[]', $regex);
        if (preg_match('/\(\?[a-z]*x|\(\*|\(\?\(/', $free)) {
            return false;
        }
        // \blol\b\bLol\b without the | in between
        if (preg_match('/(?<!\\\\)[\p{L}\p{N}_](?:\\\\b)+[\p{L}\p{N}_]/u', $free, $m)) {
            $this->add('warning', 'warning-edge-inside', [$m[0]], $part);
        }
        // \bstop!\b
        if (preg_match('/\\\\b[\p{L}\p{N} ]+((?<!\\\\)[!,;:]|\\\\[.?!])\\\\b(?=$|[|)])/u', $free, $m)) {
            $this->add('warning', 'warning-edge-sign', [$m[1]], $part);
        }
        if (preg_match('/(?:(?<!\\\\)[\p{L}\p{N}]|\\\\[^\w\s])(\^)|(?<!\\\\)(\$)(?:[\p{L}\p{N}]|\\\\[^\w\s])|\((?:\?:)?(\$)\|[^()|]*\)[\p{L}\p{N}]/u', $free, $m)) {
            $this->add('warning', 'warning-anchor-inside', [end($m)], $part);
            return true;
        }
        return false;
    }

    /** lines and checks that change nothing */
    private function useless(Node $node): void
    {
        if ($node->type === 'statements') {
            foreach (array_slice($node->children, 0, -1) as $line) {
                if (!in_array($line->type, ['compare', 'keyword'], true) || array_filter([...$line->walk()], static fn ($part) => in_array($part->type, ['assign', 'append', 'assignindex'], true))) {
                    continue;
                }
                $left = $line->children[0];
                if (in_array($line->op, ['=', '=='], true) && $left->isVar() && !Catalog::variable($left->name())) {
                    $this->add('warning', 'warning-not-set', [$left->name(), $line->op], $line, [[$line->innerStart, $line->innerEnd, $this->text($left) . ' := ' . $this->text($line->children[1])]]);
                } else {
                    $this->add('warning', 'warning-thrown-away', [$this->text($line)], $line);
                }
            }
        }
        if ($node->type !== 'compare') {
            return;
        }
        [$left, $right] = $node->children;
        if (self::value($left) && self::value($right)) {
            $this->add('hint', 'hint-no-variable', [$this->text($node)], $node);
        }
        $counts = $left->type === 'call' && in_array($left->op, ['count', 'rcount', 'ircount', 'length', 'strlen'], true);
        if ($counts && $right->token?->type === 'int' && $right->value() === 0 && in_array($node->op, ['>=', '<'], true)) {
            $this->add('warning', $node->op === '<' ? 'warning-below-zero' : 'warning-from-zero', [$left->op], $node, $node->op === '<' ? null : [[$node->innerStart, $node->innerEnd, $this->text($left) . ' > 0']]);
        }
    }

    /** two kinds of values that never fit together */
    private function mixed(Node $node): void
    {
        $type = $this->filter->type(...);
        if ($node->type === 'keyword') {
            foreach ($node->children as $part) {
                // "a" | "b" has its own tip
                if ($type($part) === 'bool' && !$part->isVar() && !$part->isLiteral()) {
                    $this->add('warning', 'warning-bool-search', [$this->text($part), $node->op], $part);
                }
            }
            [$left, $right] = $node->children;
            [$text, $word] = $node->op === 'in' ? [$right, $left] : [$left, $right];
            if (in_array($node->op, ['in', 'contains'], true) && $this->lines($word) && $text->isVar() && ($text->name() === 'summary' || preg_match('/(?:title|name)$/', $text->name())) && $type($text) === 'string') {
                $this->add('warning', 'warning-lines-in', [$this->text($word), $text->name()], $node);
            }
            // page_namespace contains "User"
            $plain = in_array($node->op, ['in', 'contains'], true) ? '/^[^\d.-]+$/u' : '/^\^?[\p{L}\p{M} _]+\$?$/u';
            if ($text->isVar() && $type($text) === 'int' && $word->isString() && preg_match($plain, $word->value())) {
                $this->add('warning', 'warning-number-text', [$text->name(), $this->text($word)], $node);
            }
            return;
        }
        if ($node->type === 'call' && in_array($node->op, ['contains_any', 'contains_all'], true) && count($node->children) > 1) {
            $words = array_slice($node->children, 1);
            if ($node->op === 'contains_any' && array_filter($words, static fn ($word) => !$word->isString() || $word->value() !== '') === []) {
                $this->add('warning', 'warning-empty-text', [], $node);
            }
            $first = $node->children[0];
            if ($node->op === 'contains_any' && $first->isVar() && $type($first) === 'int') {
                $numbers = array_filter($words, static fn ($word) => $word->token?->type === 'int' || $word->isString() && preg_match('/^(?:0|[1-9]\d{0,17})$/', $word->value()));
                $list = implode(', ', array_map(static fn ($word) => (string)$word->value(), $words));
                $this->add('warning', 'warning-number-parts', [$node->op, $first->name()], $node, $numbers === $words ? [[$node->innerStart, $node->innerEnd, 'equals_to_any(' . $this->text($first) . ", $list)"]] : null);
            }
            return;
        }
        if ($node->type !== 'compare' || !in_array($node->op, ['=', '==', '!='], true)) {
            return;
        }
        foreach ([[0, 1], [1, 0]] as [$a, $b]) {
            [$one, $other] = [$node->children[$a], $node->children[$b]];
            $not = $node->op === '!=';
            $name = $one->isVar() ? $one->name() : '';
            if ($name !== '' && $type($one) === 'array' && !$other->isLiteral() && $type($other) === 'string') {
                $this->add('warning', 'warning-list-equals', [$name], $node, [[$node->innerStart, $node->innerEnd, ($not ? '!' : '') . '(' . $this->text($other) . ' in ' . $this->text($one) . ')']]);
            } elseif ($name !== '' && $type($one) === 'array' && $other->isNumber()) {
                $zero = $other->value() === 0;
                $this->add('warning', 'warning-list-number', [$name], $node, [[$node->innerStart, $node->innerEnd, $zero ? "$name " . ($not ? '!=' : '==') . ' []' : 'length(' . $this->text($one) . ") $node->op " . $this->text($other)]]);
            } elseif ($name !== '' && $type($one) === 'int' && $other->isString() && $other->value() !== '' && !is_numeric($other->value())) {
                $this->add('warning', 'warning-number-text', [$name, $this->text($other)], $node);
            } elseif ($name !== '' && $type($one) === 'string' && $name !== 'timestamp' && !preg_match('/(?:title|name)$/', $name) && $other->token?->type === 'int' && $other->value() === 0) {
                $this->add('warning', 'warning-text-zero', [$name], $node, [[$other->start, $other->end, '""']]);
            } elseif ($name === '' && $this->lines($one) && $other->isString() && $other->value() !== '' && !str_contains($other->value(), "\n")) {
                $this->add('warning', 'warning-lines-equal', [$this->text($one)], $node);
            }
        }
    }

    /** added_lines as a text, lcase(added_lines) too. it has a line break after every line */
    private function lines(Node $node): bool
    {
        if ($node->type === 'call' && in_array($node->op, ['lcase', 'ucase', 'string', 'ccnorm'], true)) {
            return isset($node->children[0]) && $this->lines($node->children[0]);
        }
        return $node->isVar() && (bool)preg_match('/_lines(?:_pst)?$/', Catalog::deprecated()[$node->name()] ?? $node->name()) && $this->filter->type($node) === 'array';
    }

    /** user_age < 7 is seven seconds */
    private function time(Node $node): void
    {
        if ($node->type !== 'compare' || !in_array($node->op, ['<', '>', '<=', '>='], true)) {
            return;
        }
        foreach ([[0, 1], [1, 0]] as [$a, $b]) {
            [$age, $number] = [$node->children[$a], $node->children[$b]];
            if ($age->isVar() && str_ends_with($age->name(), '_age') && $age->name() !== 'page_last_edit_age' && $number->token?->type === 'int' && $number->value() > 1 && $number->value() < 60) {
                $this->add('hint', 'hint-seconds', [$age->name(), $number->value()], $number, [[$number->start, $number->end, (string)($number->value() * 86400)]]);
            }
        }
    }

    /** ^...$ is about the whole text, (?m) would change that */
    private static function whole(string $plain): bool
    {
        $depth = 0;
        $parts = [''];
        $plain = preg_replace('/^\(\?[a-z]+\)/', '', $plain);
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
            $better ? $this->add('hint', 'hint-regex-upto', [$m[0], $better], $part, $at === false ? null : [[$part->innerStart + $at, $part->innerStart + $at + strlen($m[0]), $better]])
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
            $this->add('warning', 'warning-regex-edge', [], $this->filter->origin($part), $part->isString() && $edits ? $edits : null);
        }
        $misplaced = $this->misplaced($regex, $this->filter->origin($part));
        $list = $text->isVar() && preg_match('/_lines(?:_pst)?$/', $text->name());
        // a redirect like ^#redirect only works at the very start, so ^ is right there
        $lines = $misplaced || str_contains($regex, '(?(DEFINE)') || preg_match('/\(\?[a-z]*m/', $regex) || str_contains($regex, '\A');
        // ^\s* skips the empty lines first, so it is meant for the start of the whole text
        $lines = $lines || preg_match('/^(?:\(\?[a-z]+\))?\^\\\\s\*(?:[^|()\\\\]|\\\\.|(\((?:[^()\\\\]|\\\\.|(?1))*\)))*$/su', $regex);
        // [^x]*$ runs over line breaks, so it is meant for the end of the whole text
        $lines = $lines || preg_match('/\[\^(?:\\\\.|[^\]])+\][*+]\$$/', $regex);
        // (\}\}|$) is a template that is not closed before the text ends
        $lines = $lines || !preg_match('/(?<!\\\\)[\^$]/', preg_replace(['/\((?:\?:)?(?:\\\\?[\]})>])+\|\$\)/', '/\[\^?(?:\\\\.|[^\]])*\]/'], '', $regex));
        // a new page is added as a whole, there ^ is the start of the page
        $lines = $lines || str_starts_with($plain, '^') && !str_contains($plain, '|') && $this->newPage();
        // [^{]{{a in the same filter finds it on the other lines
        $lines = $lines || str_starts_with($regex, '^') && preg_match('/\[\^[^\]]+\]' . preg_quote(substr($regex, 1), '/') . '/', $this->filter->code);
        // ^[^\n]* in the same filter, the writer thought of lines
        $lines = $lines || preg_match('/["\']\^\[\^[^\]]*\\\\n[^\]]*\]/', $this->filter->code);
        // (^|[^=]) and (\s|$) also find a line break, so every line is fine there
        $other = '(?:\[\^[^\]]*\]|\[[^\]]*\\\\[sW][^\]]*\]|\\\\[sW][*+?]?)';
        $left = preg_replace(["/\\((?:\\?[:=])?(?:[\^$]\\|$other|$other\\|[\^$])\\)/u", '/\^(?:\\\\s[*+?]?)*\\\\?#(?:\\\\s[*+?]?)*(?=\(|\p{L})/u'], '', $regex);
        // (?:\b|\W|^) finds a new line too, so its ^ is not needed
        $classes = preg_replace_callback('/\[(\^?)((?:\\\\.|[^\]])*)\]/su', static fn ($m) => $m[1] !== '' && !str_contains($m[2], '\n') && !str_contains($m[2], '\s') || preg_match('/\\\\[sWn]/', $m[2]) && $m[1] === '' ? '\W' : 'x', $left);
        $left = preg_replace_callback('/(?<!\\\\)\(((?:\\\\.|[^()\\\\])*)\)/su', static function ($m) {
            $choices = explode('|', $m[1]);
            return array_intersect(['^', '?:^', '$', '?:$'], $choices) && preg_grep('/^(?:\?:)?\\\\[bsW]$/', $choices) ? '' : $m[0];
        }, $classes);
        // someone who writes (^|\n) in the same filter knows the difference
        $lines = $lines || preg_match('/\((?:\?:)?(?:\^\|\\\\n|\\\\n\|\^)/', $this->filter->code);
        $lines = $lines || !preg_match('/\^|\$/', preg_replace('/\[\^?(?:\\\\.|[^\]])*\]|\\\\./su', '', $left));
        if ($list && !$lines && !self::whole($plain) && (str_starts_with($plain, '^') || preg_match('/\$$|[|(]\^|\$[|)]/', $plain)) && !preg_match('/\\\\[nR]|\n/', $regex)) {
            $this->add('hint', 'hint-lines', [$text->name()], $this->filter->origin($part), $part->isString() ? [[$part->innerStart + 1, $part->innerStart + 1, '(?m)']] : null);
        }
        $this->diff($node, $regex);
    }

    /** the filter only looks at new pages */
    private function newPage(): bool
    {
        foreach ($this->filter->required() as $node) {
            if ($node->type === 'compare' && in_array($node->op, ['=', '==', '==='], true) && $node->children[1]->value() === 0
                && $node->children[0]->isVar() && in_array($node->children[0]->name(), ['old_size', 'page_id', 'article_articleid', 'page_age', 'article_age'], true)
            ) {
                return true;
            }
        }
        return false;
    }

    /** edit_diff has more than what was added */
    private function diff(Node $node, string $regex = ''): void
    {
        if (!in_array($node->type, ['keyword', 'call'], true) || preg_match('/[+@-]|\\\\n/', preg_replace(['/\[\^?(?:\\\\.|[^\]+@])*\]/', '/(?<=[\w)}\].])\+/'], 'x', $regex))) {
            return;
        }
        // "-{{author" in edit_diff looks for a removed line
        if (array_filter($node->children, static fn ($child) => $child->isString() && preg_match('/^[+@-]|\n/', $child->value()))) {
            return;
        }
        foreach ($node->children as $child) {
            if (!in_array($node->op, ['length', 'strlen'], true) && ($child->isVar('edit_diff') || $child->isVar('edit_diff_pst'))) {
                $better = $child->isVar('edit_diff') ? 'added_lines' : 'added_lines_pst';
                $this->add('hint', 'hint-diff', [$child->name(), $better], $child, [[$child->start, $child->end, $better]]);
            }
        }
    }

    /** the highest (1) or the lowest (-1) limit */
    private static function edge(array $limits, int $way): array
    {
        usort($limits, static fn ($a, $b) => $way * ($b[0] <=> $a[0]));
        return $limits[0];
    }

    /** a > 5 & a < 3 is never true, a > 3 | a < 5 always is */
    private function range(Node $node): void
    {
        $limits = [];
        foreach ($node->chain() as $part) {
            if ($part->type !== 'compare' || !in_array($part->op, ['<', '>', '<=', '>='], true)) {
                continue;
            }
            [$left, $right] = $part->children;
            $op = $part->op;
            if ($right->isVar()) {
                [$left, $right, $op] = [$right, $left, strtr($op, '<>', '><')];
            }
            $number = $this->filter->variables($right) || $this->filter->assigned ? null : $this->filter->constant($right);
            if (!$left->isVar() || $this->filter->type($left) !== 'int' || $number?->type !== 'int') {
                continue;
            }
            // whole numbers, so > 5 is the same as >= 6
            $value = $number->number() + (['>' => 1, '<' => -1][$op] ?? 0);
            $limits[$left->name()][$op[0]][] = [$value, $part];
        }
        foreach ($limits as $name => $sides) {
            if (count($sides) < 2) {
                continue;
            }
            $all = $node->op === '&';
            [$from, $first] = $all ? self::edge($sides['>'], 1) : self::edge($sides['>'], -1);
            [$to, $second] = $all ? self::edge($sides['<'], -1) : self::edge($sides['<'], 1);
            if ($all ? $from > $to : $from <= $to + 1) {
                $this->add('warning', $all ? 'warning-no-number' : 'warning-any-number', [$name], $first->start > $second->start ? $first : $second);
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

    /** a number, a text, a list or true and false used as something else */
    private function types(Node $node): void
    {
        $type = fn (Node $part) => $part->type === 'atom' && !$part->isVar() ? '' : $this->filter->type($part);
        $kids = $node->children;
        $math = in_array($node->type, ['mul', 'pow'], true) || in_array($node->type, ['sum', 'unary'], true) && $node->op === '-';
        foreach ($math ? $kids : [] as $part) {
            // a timestamp is a text with only digits
            if ($part->isVar() && $type($part) === 'string' && $part->name() !== 'timestamp') {
                $this->add('warning', 'warning-math-text', [$this->text($part)], $part, [[$part->start, $part->end, 'length(' . $this->text($part) . ')']]);
            }
        }
        if ($node->type === 'index' && $kids[0]->isVar() && in_array($type($kids[0]), ['string', 'int', 'bool'], true)) {
            $this->add('warning', 'warning-index-text', [$this->text($kids[0]), I18n::t('type-' . $type($kids[0]))], $node);
        }
        if ($node->type === 'call' && in_array($node->op, ['length', 'strlen'], true) && count($kids) === 1 && $kids[0]->isVar() && $type($kids[0]) === 'int') {
            $this->add('warning', 'warning-length-number', [$this->text($kids[0])], $node, [[$node->innerStart, $node->innerEnd, $this->text($kids[0])]]);
        }
        if ($node->type === 'keyword' && in_array($node->op, ['in', 'contains'], true)) {
            [$word, $number] = $node->op === 'in' ? $kids : [$kids[1], $kids[0]];
            if ($number->isVar() && $type($number) === 'int' && ($word->token?->type === 'int' || $word->isString() && preg_match('/^(?:0|[1-9]\d{0,17})$/D', $word->value()))) {
                $same = $this->text($number) . ' == ' . $word->value();
                $this->add('warning', 'warning-number-part', [$node->op, $same], $node, [[$node->innerStart, $node->innerEnd, $node->brackets ? $same : "($same)"]]);
            }
        }
        if ($node->type !== 'compare') {
            return;
        }
        $equal = !in_array($node->op, ['<', '>', '<=', '>='], true);
        foreach ([[0, 1], [1, 0]] as [$a, $b]) {
            [$one, $other] = [$kids[$a], $kids[$b]];
            $kind = $type($one);
            $word = $other->token?->type === 'keyword' ? $other->token->value : '';
            if (!$equal || $one->isVar('timestamp')) {
                if ($one->isVar() && ($kind === 'int' || $one->isVar('timestamp')) && $other->isString() && !is_numeric($other->value())) {
                    $this->add('warning', 'warning-number-order', [$this->text($one), $this->text($other)], $other);
                }
            } elseif ($kind === 'bool' && ($one->type !== 'not' || $one->brackets) && ($other->isNumber() && (float)$other->value() !== 1.0 || $other->isString() && !in_array(strtolower($other->value()), ['', '1', 'true', 'false'], true))) {
                $zero = $other->isNumber() && (float)$other->value() === 0.0 || $other->isString() && $other->value() === '0';
                $this->add('warning', 'warning-bool-value', [$this->text($one), $this->text($other)], $node, $zero ? [[$other->start, $other->end, 'false']] : null);
            } elseif ($one->isVar() && ($word === 'true' && in_array($kind, ['string', 'int', 'array'], true) || $word === 'false' && $kind === 'int')) {
                $this->add('warning', 'warning-compare-true', [$this->text($one), $word], $node);
            } elseif ($one->isVar() && in_array($kind, ['string', 'int'], true) && $other->type === 'array' && $other->children) {
                $items = implode(', ', array_map($this->text(...), $other->children));
                $not = in_array($node->op, ['!=', '!=='], true) ? '!' : '';
                $this->add('warning', 'warning-text-list', [$this->text($one)], $node, [[$node->innerStart, $node->innerEnd, "{$not}equals_to_any(" . $this->text($one) . ", $items)"]]);
            }
        }
    }
}
