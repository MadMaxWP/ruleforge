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

    /** a condition next to the prices above */
    private const CONDITION = 3;

    /** @var array<int, float> how often a part is true, by object id */
    private array $chances = [];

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

    /** edits like a wiki gets them every day, made up but with the real shares. @return array[] */
    private static function edits(): array
    {
        static $edits = null;
        return $edits ??= json_decode(file_get_contents(__DIR__ . '/../data/edits.json'), true);
    }

    /** what a filter costs for a normal edit */
    private static function weight(string $code): float
    {
        $filter = new Filter($code);
        $used = $filter->variables();
        $sum = 0;
        foreach (self::edits() as $edit) {
            $evaluator = new Evaluator(array_intersect_key($edit, $used));
            try {
                $evaluator->matches($filter->root);
            } catch (SyntaxError) {
                // stopped there, like on the wiki
            }
            $sum += $evaluator->conditions * self::CONDITION;
            foreach ($used as $name => $nodes) {
                foreach ($nodes as $node) {
                    if (isset($evaluator->seen[spl_object_id($node)])) {
                        $sum += self::PRICE[Catalog::variable($name)['cost'] ?? 0];
                        break;
                    }
                }
            }
        }
        return $sum / count(self::edits());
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

    /** things like a[0], or a search for a page title, can stop the filter with an error. they stay where they are */
    private function movable(Node $node): bool
    {
        foreach ($node->walk() as $part) {
            if (in_array($part->type, ['assign', 'assignindex', 'append', 'index', 'statements'], true)
                || $part->type === 'mul' && $part->op !== '*'
                || $part->type === 'call' && in_array($part->op, ['set', 'set_var'], true)
                || $this->risky($part)
            ) {
                return false;
            }
        }
        return true;
    }

    /** a pattern with text from the edit in it, it can be broken */
    private function risky(Node $node): bool
    {
        $pattern = match (true) {
            $node->type === 'keyword' && in_array($node->op, ['rlike', 'irlike', 'regex'], true) => $node->children[1],
            $node->type === 'call' && in_array($node->op, ['rcount', 'ircount', 'get_matches', 'str_replace_regexp'], true) => $node->children[0] ?? null,
            default => null,
        };
        if (!$pattern || str_contains($pattern->source($this->filter->code), 'rescape')) {
            return false;
        }
        // a broken one stops the filter where it stands
        $regex = $this->filter->constant($pattern)?->string();
        if ($regex !== null && Regex::problem($regex) !== null) {
            return true;
        }
        return $this->filter->variables($pattern) !== [];
    }

    /** groups where only true or false matters. @return \Generator<Node> */
    private function groups(?Node $node): \Generator
    {
        if (!$node) {
            return;
        }
        if ($node->type === 'logic') {
            // a | b & c without brackets is hard enough to read, that has to be cleared up first
            foreach ($node->children as $part) {
                if ($part->type === 'logic' && $part->op !== $node->op && !$part->brackets) {
                    return;
                }
            }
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
            $code = $this->filter->code;
            if (self::weight(substr_replace($code, $text, $slots[0][0], $at - $slots[0][0])) > self::weight($code)) {
                continue;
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
        // unless the other parts have one above them too
        $above = '';
        foreach ($this->filter->comments as $comment) {
            if ($comment->start > $parts[0]->end && $comment->end <= $parts[$last]->start && preg_match('/\n[ \t]*\z/', substr($code, 0, $comment->start)) && preg_match('/\G[ \t]*\n/', $code, $m, 0, $comment->end)) {
                $above = '\n?[ \t]*';
            }
        }
        foreach (array_reverse($this->filter->comments) as $comment) {
            if ($comment->end <= $start && preg_match("/^[ \t]*$above\\z/", substr($code, $comment->end, $start - $comment->end))) {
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
        $rank = round(log($this->price($node) / max($ends, 0.01)) * 2);
        // the ones that ask the database or parse the page always wait for the others
        if ($this->filter->cost($node) >= Catalog::HEAVY) {
            return $rank + 100;
        }
        return $this->whole($node) ? $rank + 50 : $rank;
    }

    /** a pattern over the whole page is one condition too, but takes longer */
    private function whole(Node $node): bool
    {
        foreach ($node->walk() as $part) {
            if (in_array($part->op, ['rlike', 'irlike', 'regex', 'rcount', 'ircount', 'get_matches', 'str_replace_regexp', 'ccnorm', 'norm'], true)) {
                foreach (array_keys($this->filter->variables($part)) as $name) {
                    if (preg_match('/_(?:wikitext|html|text|pst)$/', Catalog::deprecated()[$name] ?? $name)) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    /** the price of a part, with the pieces of a group that are not reached left out */
    private function price(Node $node): float
    {
        if ($node->type === 'not') {
            return $this->price($node->children[0]);
        }
        if ($node->type === 'logic' && $node->op !== '^') {
            $price = 0.0;
            $reached = 1.0;
            foreach ($node->chain() as $part) {
                $price += $reached * $this->price($part);
                $reached *= $node->op === '&' ? $this->chance($part) : 1 - $this->chance($part);
            }
            return $price;
        }
        $price = 0.1;
        foreach (array_keys($this->filter->variables($node)) as $name) {
            $price += self::PRICE[Catalog::variable($name)['cost'] ?? 0];
        }
        foreach ($node->walk() as $part) {
            $price += match ($part->type) {
                'compare', 'keyword', 'call' => self::CONDITION,
                default => 0,
            };
            if (in_array($part->op, ['rlike', 'irlike', 'regex', 'rcount', 'ircount', 'get_matches', 'ccnorm', 'norm'], true)) {
                $price += 2;
            }
        }
        return $price;
    }

    /** how often a part is true, counted on normal edits */
    private function chance(Node $node): float
    {
        return $this->chances[spl_object_id($node)] ??= $this->count($node);
    }

    private function count(Node $node): float
    {
        $edits = self::edits();
        $used = $this->filter->variables($node);
        foreach ($node->walk() as $part) {
            // own variables and those of rare extensions have no value here
            if ($part->isVar() && !array_key_exists(Catalog::deprecated()[$part->name()] ?? $part->name(), $edits[0])) {
                return $this->guess($node);
            }
        }
        $true = 0;
        foreach ($edits as $edit) {
            try {
                $true += (new Evaluator(array_intersect_key($edit, $used)))->matches($node) ? 1 : 0;
            } catch (SyntaxError) {
                return $this->guess($node);
            }
        }
        return ($true + 0.5) / (count($edits) + 1);
    }

    private function guess(Node $node): float
    {
        if ($node->type === 'not') {
            return 1 - $this->chance($node->children[0]);
        }
        if ($node->type === 'logic' && $node->op !== '^') {
            $all = array_map($this->chance(...), $node->chain());
            return $node->op === '&' ? array_product($all) : 1 - array_product(array_map(static fn ($chance) => 1 - $chance, $all));
        }
        return in_array($node->type, ['keyword', 'call'], true) ? 0.05 : 0.3;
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
        if (!$kids) {
            return null;
        }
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
