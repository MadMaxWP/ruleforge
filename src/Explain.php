<?php

namespace Ruleforge;

/**
 * Says in plain words what a filter does.
 * A line is ['text' => ..., 'items' => [...], 'regex' => null or a pattern, 'label' => user, page or change].
 */
class Explain
{
    private const NEGATIVE = ['==' => '!=', '=' => '!=', '===' => '!==', '!=' => '==', '!==' => '===', '<' => '>=', '>' => '<=', '<=' => '>', '>=' => '<'];
    private const MIRROR = ['<' => '>', '>' => '<', '<=' => '>=', '>=' => '<='];
    private const TIMES = ['year' => 31536000, 'month' => 2592000, 'day' => 86400, 'hour' => 3600, 'minute' => 60];

    private Filter $filter;

    /** @return array{setup: array[], head: string, lines: array[]} */
    public static function run(string $code): array
    {
        $explain = new self();
        $explain->filter = new Filter($code);
        $setup = [];
        $root = $explain->filter->root;
        while ($root?->type === 'statements') {
            foreach (array_slice($root->children, 0, -1) as $statement) {
                $setup[] = $explain->line($statement);
            }
            $root = end($root->children);
        }
        if (!$root) {
            return ['setup' => [], 'head' => '', 'lines' => []];
        }
        $any = $root->type === 'logic' && $root->op === '|';
        $parts = $root->type === 'logic' && $root->op !== '^' ? $root->chain() : [$root];
        $head = count($parts) === 1 ? 'explain-one' : ($any ? 'explain-any' : 'explain-all');
        return ['setup' => $setup, 'head' => I18n::t($head), 'lines' => array_map(static fn ($part) => $explain->line($part), $parts)];
    }

    private function line(Node $node, bool $not = false): array
    {
        $line = $this->describe($node, $not);
        $line['text'] = preg_replace_callback('/^\p{Ll}/u', static fn ($m) => mb_strtoupper($m[0]), $line['text']);
        return $line;
    }

    private function describe(Node $node, bool $not): array
    {
        $line = ['text' => '', 'items' => [], 'regex' => null, 'label' => $this->label($node)];
        $kids = $node->children;
        switch ($node->type) {
            case 'logic':
                if ($node->op === '^') {
                    $line['text'] = I18n::t($not ? 'explain-not-xor' : 'explain-xor');
                    $line['items'] = array_map(fn ($part) => $this->line($part), $kids);
                    return $line;
                }
                // not (a or b) reads better as: none of these
                $line['text'] = I18n::t(($not ? 'explain-group-not' : 'explain-group') . ($node->op === '&' ? '-all' : '-any'));
                $line['items'] = array_map(fn ($part) => $this->line($part), $node->chain());
                return $line;
            case 'not':
                return $this->describe($kids[0], !$not);
            case 'if':
                $line['text'] = I18n::t($not ? 'explain-not-if' : 'explain-if');
                $line['items'][] = ['text' => I18n::t('explain-when'), 'items' => [$this->line($kids[0])]];
                $line['items'][] = ['text' => I18n::t('explain-then'), 'items' => [$this->line($kids[1])]];
                if ($kids[2]) {
                    $line['items'][] = ['text' => I18n::t('explain-else'), 'items' => [$this->line($kids[2])]];
                }
                return $line;
            case 'statements':
                $line['text'] = I18n::t('explain-steps');
                $line['items'] = array_map(fn ($part) => $this->line($part), $kids);
                return $line;
            case 'assign':
                $value = $kids[0];
                $line['label'] = null;
                if ($this->filter->type($value) === 'bool' || $value->type === 'logic') {
                    $line['text'] = I18n::t('explain-set-check', $node->token->value);
                    $line['items'] = [$this->line($value)];
                } else {
                    $line['text'] = I18n::t('explain-set', $node->token->value, $this->thing($value));
                    $line['regex'] = $this->usedAsRegex($node->name()) ? $this->filter->constant($value)?->string() : null;
                }
                return $line;
            case 'append':
                $line['text'] = I18n::t('explain-append', $node->token->value, $this->thing($kids[0]));
                return $line;
            case 'compare':
                $line['text'] = $this->compare($node, $not);
                return $line;
            case 'keyword':
                return ['text' => $this->keyword($node, $not), 'regex' => $this->pattern($node)] + $line;
            case 'call':
                $line['text'] = $this->call($node, $not);
                return $line;
        }
        $line['text'] = I18n::t($not ? 'explain-is-empty' : 'explain-is-true', $this->thing($node));
        if ($node->token?->type === 'keyword' || $node->isLiteral()) {
            $line['text'] = I18n::t((bool)$node->value() !== $not ? 'explain-always' : 'explain-never');
        }
        return $line;
    }

    private function usedAsRegex(string $name): bool
    {
        foreach ($this->filter->nodes() as $node) {
            $regex = $node->type === 'keyword' && in_array($node->op, ['rlike', 'irlike', 'regex'], true) ? $node->children[1]
                : ($node->type === 'call' && in_array($node->op, ['rcount', 'ircount', 'get_matches'], true) ? $node->children[0] ?? null : null);
            if ($regex?->isVar($name)) {
                return true;
            }
        }
        return false;
    }

    /** the pattern of an rlike, so the page can explain it too */
    private function pattern(Node $node): ?string
    {
        if (!in_array($node->op, ['rlike', 'irlike', 'regex'], true) || $node->children[1]->isVar()) {
            return null;
        }
        return $this->filter->constant($node->children[1])?->string();
    }

    private function label(Node $node): ?string
    {
        $groups = [];
        foreach (array_keys($this->filter->variables($node)) as $name) {
            $group = Catalog::variable($name)['group'];
            $groups[match ($group) {
                'user', 'account' => 'user',
                'page', 'moved_from', 'moved_to' => 'page',
                'change', 'file' => 'change',
                default => 'action',
            }] = true;
        }
        return count($groups) === 1 ? array_key_first($groups) : null;
    }

    private function compare(Node $node, bool $not): string
    {
        [$left, $right] = $node->children;
        $op = $node->op === '=' ? '==' : $node->op;
        if ($left->isLiteral() && !$right->isLiteral()) {
            [$left, $right] = [$right, $left];
            $op = self::MIRROR[$op] ?? $op;
        }
        if ($not) {
            $op = self::NEGATIVE[$op];
        }
        $equal = in_array($op, ['==', '==='], true);
        $different = in_array($op, ['!=', '!=='], true);
        $value = $right->isLiteral() ? $right->value() : null;
        $name = $left->isVar() ? (Catalog::deprecated()[$left->name()] ?? $left->name()) : '';

        if ($equal || $different) {
            $yes = $equal ? 'yes' : 'no';
            if ($name === 'action' && is_string($value)) {
                return I18n::t("explain-action-$yes", $this->action($value));
            }
            if (str_ends_with($name, 'namespace') && is_int($value)) {
                return I18n::t("explain-namespace-$yes", $this->thing($left), self::space($value));
            }
            if (in_array($name, ['page_id', 'page_age'], true) && $value === 0) {
                return I18n::t("explain-new-page-$yes");
            }
            if (is_bool($value)) {
                return I18n::t($value === $equal ? 'explain-is-true' : 'explain-is-not-true', $this->thing($left));
            }
            if ($right->token?->value === 'null' || $value === '') {
                return I18n::t($equal ? 'explain-is-empty' : 'explain-is-not-empty', $this->thing($left));
            }
            if (is_int($value) && $value === 0 && in_array($this->filter->type($left), ['int'], true) && $left->type === 'call') {
                return I18n::t($equal ? 'explain-is-zero' : 'explain-is-not-zero', $this->thing($left));
            }
            return I18n::t(($left->type === 'call' && $right->type === 'call' ? 'explain-same-' : 'explain-equal-') . $yes, $this->thing($left), $this->thing($right));
        }

        $words = ['<' => 'less', '>' => 'more', '<=' => 'at-most', '>=' => 'at-least'][$op];
        if (is_int($value) || is_float($value)) {
            if ($name === 'edit_delta') {
                $size = number_format(abs($value));
                if ($value < 0 || $value === 0 && in_array($op, ['<', '<='], true)) {
                    return I18n::t(in_array($op, ['<', '<='], true) ? 'explain-shrank' : 'explain-shrank-less', $size);
                }
                return I18n::t(in_array($op, ['>', '>='], true) ? 'explain-grew' : 'explain-grew-less', $size);
            }
            if (str_ends_with($name, '_age')) {
                return I18n::t("explain-$words", $this->thing($left), self::time($value));
            }
            return I18n::t("explain-$words", $this->thing($left), is_int($value) ? number_format($value) : (string)$value);
        }
        // "is ... or less" is hard to read after something long
        $long = $right->type === 'call' && str_starts_with($words, 'at-') ? '-of' : '';
        return I18n::t("explain-$words$long", $this->thing($left), $this->thing($right));
    }

    private function keyword(Node $node, bool $not): string
    {
        [$left, $right] = $node->children;
        $yes = $not ? 'no' : 'yes';
        if ($node->op === 'in') {
            [$left, $right] = [$right, $left];
        }
        if (in_array($node->op, ['in', 'contains'], true)) {
            if ($left->isVar() && $right->isString()) {
                $key = match ($left->name()) {
                    'user_groups', 'global_user_groups' => in_array($right->value(), ['autoconfirmed', 'confirmed'], true) ? 'explain-confirmed' : 'explain-in-group',
                    'user_rights' => 'explain-has-right',
                    default => null,
                };
                if ($key) {
                    return I18n::t("$key-$yes", $right->value());
                }
            }
            if ($left->type === 'array') {
                return I18n::t("explain-one-of-$yes", $this->thing($right), $this->list($left->children, $right));
            }
            return I18n::t("explain-contains-$yes", $this->thing($left), $this->thing($right));
        }
        if (in_array($node->op, ['like', 'matches'], true)) {
            return I18n::t("explain-like-$yes", $this->thing($left), $this->thing($right));
        }
        $case = $node->op === 'irlike' ? '-i' : '';
        return I18n::t("explain-regex-$yes$case", $this->thing($left), $right->isVar() ? $this->thing($right) : '`' . ($this->filter->constant($right)?->string() ?? $right->source($this->filter->code)) . '`');
    }

    private function call(Node $node, bool $not): string
    {
        $kids = $node->children;
        $yes = $not ? 'no' : 'yes';
        $rest = array_slice($kids, 1);
        $many = fn (string $join) => $this->list($rest, $kids[0], $join);
        return match ($kids ? $node->op : '') {
            'contains_any' => I18n::t("explain-any-$yes", $this->thing($kids[0]), $many('or')),
            'contains_all' => I18n::t("explain-every-$yes", $this->thing($kids[0]), $many('and')),
            'ccnorm_contains_any' => I18n::t("explain-any-$yes", I18n::t('func-ccnorm', $this->thing($kids[0])), $many('or')),
            'ccnorm_contains_all' => I18n::t("explain-every-$yes", I18n::t('func-ccnorm', $this->thing($kids[0])), $many('and')),
            'equals_to_any' => $kids[0]->isVar('action')
                ? I18n::t("explain-action-$yes", $many('or'))
                : I18n::t("explain-one-of-$yes", $this->thing($kids[0]), $many('or')),
            'ip_in_range', 'ip_in_ranges' => I18n::t("explain-range-$yes", $this->thing($kids[0]), $many('or')),
            default => I18n::t($not ? 'explain-is-empty' : 'explain-is-true', $this->thing($node)),
        };
    }

    /** @param Node[] $items */
    private function list(array $items, ?Node $for = null, string $join = 'or'): string
    {
        $name = $for?->isVar() ? $for->name() : '';
        $words = array_map(fn ($item) => match (true) {
            str_ends_with($name, 'namespace') && is_int($item->value()) => self::space($item->value()),
            $name === 'action' && $item->isString() => $this->action($item->value()),
            $name === 'user_type' && $item->isString() => I18n::t('user-type-' . $item->value()),
            default => $this->thing($item),
        }, $items);
        $last = array_pop($words);
        return $words ? I18n::t("list-$join", implode(', ', $words), $last) : (string)$last;
    }

    /** a noun for a piece: "the text that was added" */
    private function thing(Node $node): string
    {
        $kids = $node->children;
        if ($node->isVar() && $node->type === 'atom') {
            $name = Catalog::deprecated()[$node->name()] ?? $node->name();
            return Catalog::variable($name) ? self::variable($name) : "`$name`";
        }
        if ($node->isString()) {
            return '"' . str_replace(["\n", '`'], ['↵', 'ˋ'], $node->value()) . '"';
        }
        if ($node->type === 'call' && isset(Evaluator::ARGS[$node->op]) && $kids) {
            if (in_array($node->op, ['count', 'rcount', 'ircount'], true) && count($kids) === 2) {
                $what = $node->op === 'count' ? $this->thing($kids[0]) : ($kids[0]->isVar() ? $this->thing($kids[0]) : '`' . ($this->filter->constant($kids[0])?->string() ?? '…') . '`');
                return I18n::t('func-' . $node->op, $what, $this->thing($kids[1]));
            }
            if ($node->op === 'count') {
                return I18n::t($kids[0]->isVar() && str_contains($kids[0]->name(), 'lines') ? 'func-count-lines' : 'func-count-items', $this->thing($kids[0]));
            }
            return I18n::t('func-' . $node->op, ...array_map($this->thing(...), $kids));
        }
        return match ($node->type) {
            'sum' => $node->op === '+' ? I18n::t('thing-plus', $this->thing($kids[0]), $this->thing($kids[1])) : I18n::t('thing-minus', $this->thing($kids[0]), $this->thing($kids[1])),
            'array' => $this->list($kids, null, 'and'),
            'index' => I18n::t('thing-item', $kids[1]->isNumber() ? (string)((int)$kids[1]->value() + 1) : $this->thing($kids[1]), $this->thing($kids[0])),
            default => '`' . str_replace('`', 'ˋ', preg_replace('/\s+/', ' ', $node->source($this->filter->code))) . '`',
        };
    }

    public static function variable(string $name): string
    {
        // the moved_ ones are the same words with "before" or "after the move"
        if (preg_match('/^moved_(from|to)_(.+)$/', $name, $m)) {
            return I18n::t("var-moved-$m[1]", I18n::t("var-page_$m[2]"));
        }
        return I18n::t("var-$name");
    }

    private function action(string $action): string
    {
        return in_array($action, Catalog::ACTIONS, true) ? I18n::t("action-$action") : "`$action`";
    }

    private static function space(int $number): string
    {
        return isset(I18n::all()["namespace-$number"]) ? I18n::t("namespace-$number") : I18n::t('namespace-other', (string)$number);
    }

    public static function time(int|float $seconds): string
    {
        foreach (self::TIMES as $unit => $length) {
            if ($seconds >= $length && fmod($seconds, $length) === 0.0) {
                return I18n::t("time-$unit", (string)($seconds / $length));
            }
        }
        return I18n::t('time-second', number_format($seconds));
    }
}
