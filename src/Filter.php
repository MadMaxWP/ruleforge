<?php

namespace Ruleforge;

/** Rules that were read into a tree, with answers the other parts need often. */
class Filter
{
    public readonly ?Node $root;
    /** @var Token[] */
    public readonly array $comments;
    /** @var array<string, Node[]> name => every value it gets */
    public readonly array $assigned;

    public function __construct(public readonly string $code)
    {
        $parser = new Parser();
        $this->root = $parser->parse($code);
        $this->comments = $parser->comments;
        $assigned = [];
        foreach ($this->nodes() as $node) {
            if (in_array($node->type, ['assign', 'assignindex', 'append'], true)) {
                $assigned[$node->name()][] = $node;
            } elseif ($node->type === 'call' && in_array($node->op, ['set', 'set_var'], true) && ($node->children[0] ?? null)?->isString()) {
                $assigned[strtolower($node->children[0]->value())][] = $node;
            }
        }
        $this->assigned = $assigned;
    }

    /** @return iterable<Node> */
    public function nodes(): iterable
    {
        return $this->root ? $this->root->walk() : [];
    }

    /** every a & b & c once, not again for a & b. @return Node[] */
    public function chains(): array
    {
        $tops = $inside = [];
        foreach ($this->nodes() as $node) {
            if ($node->type !== 'logic' || $node->op === '^') {
                continue;
            }
            if (!isset($inside[spl_object_id($node)])) {
                $tops[] = $node;
            }
            $left = $node->children[0];
            if ($left->type === 'logic' && $left->op === $node->op && !$left->brackets) {
                $inside[spl_object_id($left)] = true;
            }
        }
        return $tops;
    }

    /** the last statement decides if the filter matches */
    public function condition(): ?Node
    {
        $root = $this->root;
        while ($root?->type === 'statements') {
            $root = end($root->children);
        }
        return $root;
    }

    /** things that all have to be true. @return Node[] */
    public function required(): array
    {
        $condition = $this->condition();
        return $condition ? self::and($condition) : [];
    }

    /** @return Node[] */
    private static function and(Node $node): array
    {
        if ($node->type !== 'logic' || $node->op !== '&') {
            return [$node];
        }
        return array_merge(...array_map(self::and(...), $node->chain()));
    }

    /** value of a piece that has no wiki variables in it, null when it depends on the edit */
    public function constant(Node $node, int $depth = 0): ?Value
    {
        if ($depth > 5) {
            return null;
        }
        $vars = [];
        foreach ($node->walk() as $part) {
            if (in_array($part->type, ['assign', 'assignindex', 'append', 'statements'], true)) {
                return null;
            }
            if ($part->isVar()) {
                $sets = $this->assigned[$part->name()] ?? [];
                if (count($sets) !== 1 || $sets[0]->type !== 'assign') {
                    return null;
                }
                $value = $this->constant($sets[0]->children[0], $depth + 1);
                if (!$value) {
                    return null;
                }
                $vars[$part->name()] = $value->native();
            }
        }
        try {
            return (new Evaluator($vars, 0.2))->run($node);
        } catch (SyntaxError) {
            return null;
        }
    }

    /** where the text of a variable is written, a tip about a pattern belongs there */
    public function origin(Node $node): Node
    {
        for ($i = 0; $i < 5 && $node->isVar(); $i++) {
            $sets = $this->assigned[$node->name()] ?? [];
            if (count($sets) !== 1 || $sets[0]->type !== 'assign') {
                break;
            }
            $node = $sets[0]->children[0];
        }
        return $node;
    }

    /** type of the value a piece gives, '' when it can't be told */
    public function type(Node $node): string
    {
        return match ($node->type) {
            'atom' => $node->isVar() ? (Catalog::variable($node->name())['type'] ?? '') : Value::from($node->value())->type,
            'array' => 'array',
            'compare', 'keyword', 'not' => 'bool',
            'logic' => array_unique(array_map($this->type(...), $node->children)) === ['bool'] ? 'bool' : '',
            'call' => match ($node->op) {
                'length', 'strlen', 'count', 'rcount', 'ircount', 'strpos', 'int' => 'int',
                'float', 'specialratio' => 'float',
                'get_matches' => 'array',
                'set', 'set_var' => '',
                default => str_contains($node->op, 'contains') || in_array($node->op, ['bool', 'equals_to_any', 'ip_in_range', 'ip_in_ranges'], true) ? 'bool' : 'string',
            },
            default => '',
        };
    }

    /** built-in variables that are used, by their current name. @return array<string, Node[]> */
    public function variables(?Node $in = null): array
    {
        $found = [];
        foreach ($in ? $in->walk() : $this->nodes() as $node) {
            if ($node->isVar() && Catalog::variable($node->name())) {
                $found[Catalog::deprecated()[$node->name()] ?? $node->name()][] = $node;
            }
        }
        return $found;
    }

    /** actions the filter can match on, null when it doesn't say. @return string[]|null */
    public function actions(): ?array
    {
        $actions = null;
        foreach ($this->required() as $node) {
            $named = $this->namedActions($node);
            if ($named !== null) {
                $actions = $actions === null ? $named : array_values(array_intersect($actions, $named));
            }
        }
        return $actions;
    }

    /** @return string[]|null */
    private function namedActions(Node $node): ?array
    {
        if ($node->type === 'logic' && $node->op === '|') {
            $all = [];
            foreach ($node->chain() as $part) {
                $named = $this->namedActions($part);
                if ($named === null) {
                    return null;
                }
                $all = [...$all, ...$named];
            }
            return array_values(array_unique($all));
        }
        if ($node->type === 'not') {
            $named = $this->namedActions($node->children[0]);
            return $named === null ? null : array_values(array_diff(Catalog::ACTIONS, $named));
        }
        $kids = $node->children;
        if (!in_array($node->type, ['compare', 'keyword', 'call'], true) || count($kids) < 2) {
            return null;
        }
        $vars = array_keys($this->variables($node));
        if ($vars !== ['action'] || !$kids[0]->isVar('action') && !$kids[1]->isVar('action')) {
            return null;
        }
        $matching = [];
        foreach (Catalog::ACTIONS as $action) {
            try {
                if ((new Evaluator(['action' => $action], 0.2))->matches($node)) {
                    $matching[] = $action;
                }
            } catch (SyntaxError) {
                return null;
            }
        }
        return $matching;
    }

    /** heaviest variable that is used in a piece, 0 is free and 4 is the parser */
    public function cost(Node $node): int
    {
        $cost = 0;
        foreach ($node->walk() as $part) {
            if ($part->isVar()) {
                // own variables were worked out before, they are free
                $cost = max($cost, Catalog::variable($part->name())['cost'] ?? 0);
            }
        }
        return $cost;
    }

    /** most conditions the filter can use, calls that repeat count once */
    public function mostConditions(?Node $in = null): int
    {
        $count = 0;
        $calls = [];
        foreach ($in ? $in->walk() : $this->nodes() as $node) {
            if ($node->type === 'compare' || $node->type === 'keyword') {
                $count++;
            } elseif ($node->type === 'call') {
                $calls[$node->shape()] = true;
            }
        }
        return $count + count($calls);
    }

    /** conditions used when the first check already says no */
    public function leastConditions(): int
    {
        $count = 0;
        $root = $this->root;
        while ($root?->type === 'statements') {
            foreach (array_slice($root->children, 0, -1) as $statement) {
                $count += $this->least($statement);
            }
            $root = end($root->children);
        }
        return $root ? $count + $this->least($root) : 0;
    }

    private function least(Node $node): int
    {
        return match ($node->type) {
            'logic' => $node->op === '&' ? $this->least($node->chain()[0]) : $this->mostConditions($node),
            'if' => $this->least($node->children[0]) + min($this->least($node->children[1]), $node->children[2] ? $this->least($node->children[2]) : 0),
            default => $this->mostConditions($node),
        };
    }
}
