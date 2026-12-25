<?php

namespace Ruleforge;

/**
 * Makes a filter lighter without changing what it matches: light and rare checks
 * go first, repeated searches become one call.
 */
class Optimizer
{
    /** price of reading a variable, by its cost in data/variables.json */
    private const PRICE = [0, 4, 8, 60, 200];

    private Filter $filter;

    /** @return array{code: string, notes: string[], before: array, after: array} */
    public static function run(string $code): array
    {
        $filter = new Filter($code);
        $notes = [];
        // joining first, the order depends on it
        foreach (['join', 'reorder'] as $step) {
            for ($round = 0; $round < 50; $round++) {
                $optimizer = new self();
                $optimizer->filter = new Filter($code);
                $change = $optimizer->$step($optimizer->filter->condition());
                if (!$change) {
                    break;
                }
                [$start, $end, $text, $note] = $change;
                $new = substr_replace($code, $text, $start, $end - $start);
                if ($new === $code) {
                    break;
                }
                $code = $new;
                $notes[$note] = $note;
            }
        }
        return ['code' => $code, 'notes' => array_values($notes), 'before' => self::numbers($filter), 'after' => self::numbers(new Filter($code))];
    }

    private static function numbers(Filter $filter): array
    {
        $first = $filter->required()[0] ?? null;
        return [
            'least' => $filter->leastConditions(),
            'most' => $filter->mostConditions(),
            'first' => $first ? $filter->cost($first) : 0,
        ];
    }

    /** things like a[0] may only run after the check that guards them */
    private function movable(Node $node): bool
    {
        foreach ($node->walk() as $part) {
            if (in_array($part->type, ['assign', 'assignindex', 'append', 'index', 'statements'], true)
                || $part->type === 'mul' && $part->op !== '*'
                || $part->type === 'call' && in_array($part->op, ['set', 'set_var'], true)
            ) {
                return false;
            }
        }
        return true;
    }

    /** groups where only true or false matters. @return \Generator<Node> */
    private function groups(?Node $node): \Generator
    {
        if (!$node) {
            return;
        }
        if ($node->type === 'logic') {
            foreach ($node->op === '^' ? $node->children : $node->chain() as $part) {
                yield from $this->groups($part);
            }
            if ($node->op !== '^') {
                yield $node;
            }
        } elseif ($node->type === 'not') {
            // an own variable that never got a value makes "not" behave differently
            if (!$this->filter->assigned) {
                yield from $this->groups($node->children[0]);
            }
        } elseif ($node->type === 'if') {
            foreach ($node->children as $part) {
                yield from $this->groups($part);
            }
        }
    }

    private function reorder(?Node $root): ?array
    {
        foreach ($this->groups($root) as $group) {
            $parts = $group->chain();
            // a run of parts between two that can't move
            $sorted = [];
            $run = [];
            foreach ([...$parts, null] as $part) {
                if ($part && $this->movable($part)) {
                    $run[] = $part;
                    continue;
                }
                usort($run, fn ($a, $b) => $this->rank($a, $group->op) <=> $this->rank($b, $group->op));
                array_push($sorted, ...$run);
                if ($part) {
                    $sorted[] = $part;
                }
                $run = [];
            }
            if ($sorted === $parts) {
                continue;
            }
            // comments stay with the part they are next to
            $slots = $this->slots($group, $parts);
            $text = '';
            $at = $slots[0][0];
            foreach ($parts as $i => $part) {
                [$from, $to] = $slots[$i];
                $new = $sorted[$i];
                [$newFrom, $newTo] = $slots[array_search($new, $parts, true)];
                $piece = substr($this->filter->code, $newFrom, $newTo - $newFrom);
                if ($new->type === 'logic' && !$new->brackets) {
                    $piece = "($piece)";
                }
                $text .= substr($this->filter->code, $at, $from - $at) . $piece;
                $at = $to;
            }
            return [$slots[0][0], $at, $text, 'note-order'];
        }
        return null;
    }

    /** the text of every part with its comments. @return array[] [from, to] */
    private function slots(Node $group, array $parts): array
    {
        $slots = [];
        $code = $this->filter->code;
        $gap = function (int $from, int $to) use ($code): int {
            // the operator between two parts, never one inside a comment
            while ($from < $to) {
                foreach ($this->filter->comments as $comment) {
                    if ($from === $comment->start) {
                        $from = $comment->end;
                        continue 2;
                    }
                }
                if ($code[$from] === '&' || $code[$from] === '|') {
                    return $from;
                }
                $from++;
            }
            return $to;
        };
        $last = count($parts) - 1;
        $start = $group->innerStart;
        // a comment on the same line belongs to the first part, one above is about everything
        foreach (array_reverse($this->filter->comments) as $comment) {
            if ($comment->end <= $start && preg_match('/^[ \t]*$/', substr($code, $comment->end, $start - $comment->end))) {
                $start = $comment->start;
            }
        }
        foreach ($parts as $i => $part) {
            $end = $i === $last ? $part->end : $gap($part->end, $parts[$i + 1]->start);
            $length = strlen(rtrim(substr($code, $start, $end - $start)));
            $slots[] = [$start, $start + $length];
            if ($i < $last) {
                $start = $end + 1 + strspn($code, " \t\n\r", $end + 1);
            }
        }
        return $slots;
    }

    /** cheap and likely to end the search first, so small is better */
    private function rank(Node $node, string $op): float
    {
        $true = $this->chance($node);
        $ends = $op === '&' ? 1 - $true : $true;
        // whole steps, so parts that are about the same stay where they were
        return round(log($this->price($node) / max($ends, 0.02), 3));
    }

    private function price(Node $node): float
    {
        $price = 1.0;
        $seen = [];
        foreach ($node->walk() as $part) {
            if ($part->isVar() && !isset($seen[$part->name()])) {
                $seen[$part->name()] = true;
                $price += self::PRICE[Catalog::variable($part->name())['cost'] ?? 0];
            }
            $price += match (true) {
                $part->type === 'keyword' && in_array($part->op, ['rlike', 'irlike', 'regex'], true) => 3,
                $part->type === 'call' => in_array($part->op, ['equals_to_any', 'length', 'strlen'], true) ? 0.2 : 3,
                default => 0.1,
            };
        }
        return $price;
    }

    /** rough guess how often a check is true on a normal wiki */
    private function chance(Node $node): float
    {
        if ($node->type === 'not') {
            return 1 - $this->chance($node->children[0]);
        }
        if ($node->type === 'logic') {
            $all = array_map($this->chance(...), $node->op === '^' ? $node->children : $node->chain());
            return match ($node->op) {
                '&' => array_product($all),
                '|' => 1 - array_product(array_map(static fn ($chance) => 1 - $chance, $all)),
                default => 0.5,
            };
        }
        $names = array_keys($this->filter->variables($node));
        $not = $node->type === 'compare' && in_array($node->op, ['!=', '!=='], true);
        $source = $node->source($this->filter->code);
        $chance = match ($names) {
            ['action'] => str_contains($source, '"edit"') || str_contains($source, "'edit'") ? 0.9 : 0.05,
            ['page_namespace'] => preg_match('/(?<![\d-])0(?!\d)/', $source) ? 0.7 : 0.12,
            ['user_groups'], ['user_rights'], ['global_user_groups'] => str_contains($source, 'confirmed') ? 0.8 : 0.3,
            ['user_type'] => 0.15,
            ['user_editcount'], ['user_age'] => 0.2,
            ['page_id'], ['page_age'] => 0.1,
            ['user_name'], ['page_title'], ['page_prefixedtitle'] => 0.02,
            default => match (true) {
                in_array($node->type, ['keyword', 'call'], true) => 0.05,
                // two different variables are almost never the same
                $node->type === 'compare' && count($names) > 1 && in_array($node->op, ['=', '==', '===', '!=', '!=='], true) => 0.05,
                default => 0.3,
            },
        };
        return $not ? 1 - $chance : $chance;
    }

    /** "a" in x | "b" in x becomes contains_any(x, "a", "b"), same for == and rlike */
    private function join(?Node $root): ?array
    {
        foreach ($this->groups($root) as $group) {
            $parts = $group->chain();
            foreach ($parts as $part) {
                if (!$this->movable($part)) {
                    continue 2;
                }
            }
            $found = [];
            foreach ($parts as $i => $part) {
                $search = $this->search($part, $group->op);
                if ($search) {
                    [$kind, $subject, $values] = $search;
                    $found[$kind . $subject->shape()][] = [$i, $kind, $subject, $values];
                }
            }
            foreach ($found as $same) {
                if (count($same) < 2) {
                    continue;
                }
                [$first, $kind, $subject] = $same[0];
                $values = array_merge(...array_column($same, 3));
                $subject = trim($subject->source($this->filter->code));
                $joined = match ($kind) {
                    'contains' => ($group->op === '|' ? 'contains_any' : 'contains_all') . "($subject, " . implode(', ', $values) . ')',
                    'equals' => "equals_to_any($subject, " . implode(', ', $values) . ')',
                    default => "$subject $kind " . Tokenizer::quoteRegex(implode('|', $values)),
                };
                // write the first one, cut out the others with their operator
                $slots = $this->slots($group, $parts);
                if ($this->commentsIn($slots, array_column($same, 0))) {
                    continue;
                }
                $drop = array_slice(array_column($same, 0), 1);
                $keep = [];
                foreach ($parts as $i => $part) {
                    if (in_array($i, $drop, true)) {
                        continue;
                    }
                    $text = $i === $first ? $joined : substr($this->filter->code, $slots[$i][0], $slots[$i][1] - $slots[$i][0]);
                    $before = $i ? substr($this->filter->code, $slots[$i - 1][1], $slots[$i][0] - $slots[$i - 1][1]) : '';
                    $keep[] = ($keep ? $before : '') . ($part->type === 'logic' && !$part->brackets && $i !== $first ? "($text)" : $text);
                }
                // the brackets around it have nothing left to group
                return count($keep) === 1 && $group->brackets
                    ? [$group->start, $group->end, $keep[0], 'note-join']
                    : [$slots[0][0], end($slots)[1], implode('', $keep), 'note-join'];
            }
        }
        return null;
    }

    private function commentsIn(array $slots, array $which): bool
    {
        foreach ($this->filter->comments as $comment) {
            foreach ($which as $i) {
                if ($comment->start >= $slots[$i][0] && $comment->end <= $slots[$i][1]) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @return array{0: string, 1: Node, 2: string[]}|null kind, what is searched, what for */
    private function search(Node $node, string $op): ?array
    {
        $code = $this->filter->code;
        $kids = $node->children;
        if ($node->type === 'keyword' && in_array($node->op, ['in', 'contains'], true)) {
            [$needle, $text] = $node->op === 'in' ? $kids : array_reverse($kids);
            return $needle->isString() && $needle->value() !== '' && !$text->isLiteral() ? ['contains', $text, [$needle->source($code)]] : null;
        }
        if ($node->type === 'call' && $node->op === ($op === '|' ? 'contains_any' : 'contains_all')) {
            $values = array_slice($kids, 1);
            foreach ($values as $value) {
                if (!$value->isString() || $value->value() === '') {
                    return null;
                }
            }
            return ['contains', $kids[0], array_map(static fn ($value) => $value->source($code), $values)];
        }
        if ($op === '|' && $node->type === 'compare' && in_array($node->op, ['=', '==', '==='], true)) {
            [$text, $value] = $kids[0]->isLiteral() ? array_reverse($kids) : $kids;
            // equals_to_any() wants the same type, so only join when it is known
            $type = $this->filter->type($text);
            // a variable without a value is == "" but never one of the values of equals_to_any()
            $fits = $value->isString() && $value->value() !== '' && $type === 'string' || $value->token?->type === 'int' && $type === 'int';
            return $fits ? ['equals', $text, [$value->source($code)]] : null;
        }
        if ($op === '|' && $node->type === 'call' && $node->op === 'equals_to_any') {
            return ['equals', $kids[0], array_map(static fn ($value) => $value->source($code), array_slice($kids, 1))];
        }
        if ($op === '|' && $node->type === 'keyword' && in_array($node->op, ['rlike', 'regex', 'irlike'], true) && $kids[1]->isString()) {
            $regex = $kids[1]->value();
            // groups are numbered and flags leak, so leave those alone
            $safe = $regex !== '' && !preg_match('/\(\?[^:=!<>]|\\\\[1-9gkQ]|\(\*/', $regex) && Regex::problem($regex) === null;
            return $safe ? [$node->op === 'irlike' ? 'irlike' : 'rlike', $kids[0], [$regex]] : null;
        }
        return null;
    }
}
