<?php

namespace Ruleforge;

/**
 * Turns rules into the form of the "make" page. Every check is written back and
 * compared, so what the form can't say stays as rules and nothing changes its meaning.
 */
class Opener
{
    private const DEPTH = 4;
    private const UNITS = [31536000, 2592000, 86400, 3600, 60];

    private Filter $filter;

    public static function form(string $code): array
    {
        $opener = new self();
        $opener->filter = new Filter($code);
        $root = $opener->filter->root;
        $condition = $opener->filter->condition();
        if (!$root || !$condition) {
            return ['match' => 'all', 'items' => [], 'notes' => $opener->filter->comments !== []];
        }
        // everything before the last statement is kept as it is
        $setup = $condition === $root ? '' : trim(substr($code, $root->innerStart, $condition->start - $root->innerStart));
        $form = $opener->group($condition, 0) ?? ['match' => 'all', 'items' => [$opener->check($condition)]];
        return $form + ['opened' => true, 'setup' => $setup, 'notes' => $opener->filter->comments !== []];
    }

    private function group(Node $node, int $depth): ?array
    {
        $none = $node->type === 'not' && $node->children[0]->type === 'logic' && $node->children[0]->op === '|';
        $logic = $none ? $node->children[0] : $node;
        if ($logic->type !== 'logic' || $logic->op === '^' || $depth > self::DEPTH) {
            return null;
        }
        $items = array_map(fn ($part) => $this->group($part, $depth + 1) ?? $this->check($part), $logic->chain());
        return ['match' => $none ? 'none' : ($logic->op === '&' ? 'all' : 'any'), 'items' => $items];
    }

    private function check(Node $node): array
    {
        $source = trim($node->source($this->filter->code));
        foreach ($this->guesses($node) as $item) {
            // choices are a list, everything else is one text
            if ((Builder::subject($item['subject'])['kind'] ?? '') === 'choice' xor is_array($item['value'] ?? '')) {
                continue;
            }
            $rules = Builder::check($item);
            if ($rules !== '' && self::shape((new Filter($rules))->root) === self::shape($node)) {
                return $item;
            }
        }
        return ['subject' => 'code', 'op' => '', 'value' => $source];
    }

    /** different ways to write the same thing get the same shape */
    private static function shape(Node $node): string
    {
        $kids = $node->children;
        $list = static fn (array $nodes) => implode(',', array_map(self::shape(...), $nodes));
        if ($node->type === 'keyword' && in_array($node->op, ['in', 'contains'], true)) {
            [$needle, $text] = $node->op === 'in' ? $kids : array_reverse($kids);
            return 'has(' . self::shape($text) . ',' . self::shape($needle) . ')';
        }
        if ($node->type === 'keyword' && $node->op === 'regex') {
            return 'keywordrlike(' . $list($kids) . ')';
        }
        if ($node->type === 'call' && $node->op === 'contains_any' && count($kids) === 2 && $kids[1]->isString()) {
            return 'has(' . $list($kids) . ')';
        }
        if ($node->type === 'call' && $node->op === 'ip_in_range') {
            return 'callip_in_ranges(' . $list($kids) . ')';
        }
        if ($node->type === 'not' && $kids[0]->type === 'not') {
            return self::shape($kids[0]->children[0]);
        }
        if (!$kids) {
            return $node->isVar() ? 'var:' . (Catalog::deprecated()[$node->name()] ?? $node->name()) : $node->shape();
        }
        $op = $node->op === '=' ? '==' : $node->op;
        return $node->type . $op . ($node->type === 'assign' ? $node->name() : '') . '(' . $list($kids) . ')';
    }

    /** @return array[] */
    private function guesses(Node $node): array
    {
        $not = $node->type === 'not';
        $node = $not ? $node->children[0] : $node;
        [$left, $right] = $node->children + [null, null];
        if ($node->type === 'atom' && $node->isVar()) {
            return [['subject' => $node->name(), 'op' => $not ? 'no' : 'yes']];
        }
        if ($node->type === 'compare') {
            return $this->compare($node, $not, $left, $right);
        }
        if ($node->type === 'keyword' && in_array($node->op, ['rlike', 'regex', 'irlike'], true) && $right->isString()) {
            $guesses = [['op' => $not ? 'not_regex' : 'regex', 'value' => $right->value(), 'loose' => $node->op === 'irlike' ? 'case' : 'exact'] + self::text($left)];
            // ^word and word$ have a choice of their own
            if (preg_match('/^(?:\(\?m\))?(\^?)(?:\(\?:(.+)\)|(.+?))(\$?)$/s', $right->value(), $m) && ($m[1] !== '' || $m[4] !== '')) {
                $words = stripslashes(implode("\n", preg_split('/(?<!\\\\)\|/', $m[2] !== '' ? $m[2] : $m[3])));
                $op = $m[1] === '' ? 'ends' : ($m[4] === '' ? 'starts' : ($not ? 'isnot' : 'is'));
                if (!$not || $op === 'isnot') {
                    array_unshift($guesses, ['op' => $op, 'value' => $words] + self::text($left));
                }
            }
            return $guesses;
        }
        if ($node->type === 'keyword' && in_array($node->op, ['in', 'contains'], true)) {
            [$needle, $text] = $node->op === 'in' ? [$left, $right] : [$right, $left];
            if (!$needle->isString()) {
                return [];
            }
            if ($text->isVar('user_groups')) {
                return [['subject' => 'user_groups', 'op' => $not ? 'not' : 'in', 'value' => $needle->value()]];
            }
            return [['op' => $not ? 'none' : 'any', 'value' => $needle->value()] + self::text($text)];
        }
        if ($node->type === 'call' && $left) {
            $values = array_slice($node->children, 1);
            foreach ($values as $value) {
                if (!$value->isLiteral()) {
                    return [];
                }
            }
            $values = array_map(static fn ($value) => $value->value(), $values);
            $lines = implode("\n", array_map(strval(...), $values));
            return match ($node->op) {
                'contains_any' => $left->isVar('user_groups') ? [['subject' => 'user_groups', 'op' => $not ? 'not' : 'in', 'value' => $lines]] : [['op' => $not ? 'none' : 'any', 'value' => $lines] + self::text($left)],
                'contains_all' => [['op' => 'all', 'value' => $lines] + self::text($left)],
                'equals_to_any' => [
                    ['subject' => self::name($left), 'op' => $not ? 'not' : 'is', 'value' => $values],
                    ['op' => $not ? 'isnot' : 'is', 'value' => $lines] + self::text($left),
                ],
                'ip_in_range', 'ip_in_ranges' => [['subject' => self::name($left), 'op' => $not ? 'not' : 'in', 'value' => $lines]],
                default => [],
            };
        }
        return [];
    }

    private function compare(Node $node, bool $not, Node $left, Node $right): array
    {
        $op = $node->op === '=' ? '==' : $node->op;
        if ($left->type === 'call' && in_array($left->op, ['rcount', 'ircount'], true) && $right->isNumber() && $op === '>=' && ($left->children[0] ?? null)?->isString() && isset($left->children[1])) {
            return [['op' => 'times', 'value' => $left->children[0]->value(), 'number' => $right->value(), 'loose' => $left->op === 'ircount' ? 'case' : 'exact'] + self::text($left->children[1])];
        }
        if ($left->type === 'call' && $left->op === 'rcount' && $right->type === 'call' && $right->op === 'rcount' && ($left->children[0] ?? null)?->isString()) {
            return [
                ['subject' => 'more_removed', 'op' => '', 'value' => $left->children[0]->value()],
                ['subject' => 'more_added', 'op' => '', 'value' => $left->children[0]->value()],
            ];
        }
        if ($left->type === 'call' && $left->op === 'length' && $right->isNumber() && in_array($op, ['<', '>'], true)) {
            $text = $left->children[0] ?? $left;
            $text = $text->type === 'call' && $text->op === 'string' ? $text->children[0] ?? $text : $text;
            return [['op' => $op === '>' ? 'longer' : 'shorter', 'value' => $right->value(), 'loose' => 'exact'] + self::text($text)];
        }
        $name = $left->isVar() ? self::name($left) : '';
        $value = $right->value();
        if ($name === 'page_id' && $value === 0) {
            return [['subject' => 'page_new', 'op' => $not ? 'no' : 'yes']];
        }
        if ($name === 'page_first_contributor' && $right->isVar('user_name')) {
            return [['subject' => 'page_first', 'op' => $not ? 'no' : 'yes']];
        }
        if ($name === 'edit_delta') {
            return $not || !is_int($value) ? [] : [
                ['subject' => $name, 'op' => $op === '<' ? 'shrank' : 'grew', 'value' => abs($value)],
                ['subject' => $name, 'op' => 'under', 'value' => $value],
            ];
        }
        $guesses = [];
        if ($right->isString() && $op === '==') {
            $guesses[] = ['op' => $not ? 'isnot' : 'is', 'value' => $value] + self::text($left);
        }
        if ($name === '') {
            return $guesses;
        }
        if ($op === '==') {
            $guesses[] = ['subject' => $name, 'op' => $not ? 'not' : 'is', 'value' => [$value]];
        }
        $sign = ['<' => 'less', '>' => 'more', '==' => 'is', '!=' => 'not'][$op] ?? '';
        if (is_int($value) && !$not && $sign !== '') {
            foreach (str_ends_with($name, '_age') ? self::UNITS : [1] as $unit) {
                if ($value % $unit === 0 && ($value || $unit === 60)) {
                    $guesses[] = ['subject' => $name, 'op' => $sign, 'value' => intdiv($value, $unit), 'unit' => $unit];
                    break;
                }
            }
        }
        return $guesses;
    }

    /** the name the form uses for a variable */
    private static function name(Node $node): string
    {
        $name = Catalog::deprecated()[$node->name()] ?? $node->name();
        foreach (Builder::subject($name) ? [] : array_keys(Catalog::deprecated(), $name, true) as $old) {
            if (Builder::subject($old)) {
                return $old;
            }
        }
        return $name;
    }

    /** which text it is and how loose it is searched */
    private static function text(Node $node): array
    {
        $loose = ['lcase' => 'case', 'ccnorm' => 'lookalike', 'norm' => 'spaced'][$node->type === 'call' ? $node->op : ''] ?? 'exact';
        $var = $loose === 'exact' ? $node : $node->children[0] ?? $node;
        return ['subject' => $var->isVar() ? self::name($var) : '', 'loose' => $loose];
    }
}
