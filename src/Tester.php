<?php

namespace Ruleforge;

/** Runs a filter on edits and says which part was true. */
class Tester
{
    /** everything that can be worked out from the old and the new text */
    public static function text(string $old, string $new): array
    {
        $old = str_replace("\r\n", "\n", $old);
        $new = str_replace("\r\n", "\n", $new);
        $lines = Diff::lines($old, $new);
        $pick = static fn (string $sign) => array_values(array_map(static fn ($line) => $line[1], array_filter($lines, static fn ($line) => $line[0] === $sign)));
        $added = $pick('+');
        [$oldLinks, $newLinks] = [self::links($old), self::links($new)];
        return [
            'old_wikitext' => $old,
            'new_wikitext' => $new,
            'old_size' => strlen($old),
            'new_size' => strlen($new),
            'edit_delta' => strlen($new) - strlen($old),
            'edit_diff' => Diff::unified($lines),
            'added_lines' => $added,
            'removed_lines' => $pick('-'),
            'old_links' => $oldLinks,
            'new_links' => $newLinks,
            'added_links' => array_values(array_diff($newLinks, $oldLinks)),
            'removed_links' => array_values(array_diff($oldLinks, $newLinks)),
            // signatures and subst: are not expanded here, close enough for a test
            'new_pst' => $new,
            'added_lines_pst' => $added,
            'edit_diff_pst' => Diff::unified($lines),
        ];
    }

    /** @return string[] */
    private static function links(string $text): array
    {
        preg_match_all('~(?:https?:|ftp:|(?<=\[))//[^\s<>\[\]"{}|]+~i', $text, $m);
        return array_values(array_unique(array_map(static fn ($link) => rtrim($link, '.,;:!?)\''), $m[0])));
    }

    /** one edit in detail */
    public static function one(string $code, array $vars): array
    {
        $filter = new Filter($code);
        $evaluator = new Evaluator($vars, 4.0);
        $error = null;
        $matched = false;
        try {
            $matched = $evaluator->matches($filter->root);
        } catch (SyntaxError $problem) {
            $error = I18n::t($problem->key, ...array_map(strval(...), $problem->params));
        }
        return [
            'matched' => $matched,
            'error' => $error,
            'conditions' => $evaluator->conditions,
            'missing' => array_keys($evaluator->missing),
            'parts' => $filter->condition() ? self::parts($filter, $filter->condition(), $evaluator, 0) : [],
        ];
    }

    /** the tree of checks with what came out. null is "was not needed" */
    private static function parts(Filter $filter, Node $node, Evaluator $evaluator, int $depth): array
    {
        $rows = [];
        $chain = $node->type === 'logic' && $node->op !== '^' ? $node->chain() : [$node];
        foreach ($chain as $part) {
            $value = $evaluator->seen[spl_object_id($part)] ?? null;
            $inner = $part->type === 'not' ? $part->children[0] : $part;
            $group = $inner->type === 'logic' && $inner->op !== '^' && $depth < 5;
            $rows[] = [
                'code' => preg_replace('/\s+/', ' ', $part->source($filter->code)),
                'result' => $value?->bool(),
                'join' => $group ? $inner->op : '',
                'items' => $group ? self::parts($filter, $inner, $evaluator, $depth + 1) : [],
                'values' => $group ? [] : self::values($inner, $evaluator),
            ];
        }
        return $rows;
    }

    /** what the variables of a check were */
    private static function values(Node $node, Evaluator $evaluator): array
    {
        $values = [];
        foreach ($node->walk() as $part) {
            $value = $evaluator->seen[spl_object_id($part)] ?? null;
            if ($value && $part->isVar() && $part->type === 'atom') {
                $native = $value->native();
                $text = is_array($native) ? implode(' ↵ ', array_map(static fn ($item) => is_scalar($item) ? (string)$item : '…', $native)) : var_export($native, true);
                $values[$part->name()] = mb_strimwidth(is_string($native) ? $native : $text, 0, 120, '…');
            }
        }
        return $values;
    }

    /**
     * many edits at once
     * @param array[] $edits from Wiki::recent()
     */
    public static function many(string $code, array $edits): array
    {
        $filter = new Filter($code);
        $required = $filter->required();
        $rates = array_fill(0, count($required), 0);
        $assigned = $filter->assigned !== [];
        $deadline = microtime(true) + 15;
        $result = ['tested' => 0, 'matched' => [], 'errors' => 0, 'error' => null, 'conditions' => 0, 'missing' => [], 'rates' => []];
        foreach ($edits as $edit) {
            if (microtime(true) > $deadline) {
                break;
            }
            $evaluator = new Evaluator($edit['vars'], 1.0);
            try {
                $matched = $evaluator->matches($filter->root);
            } catch (SyntaxError $problem) {
                $result['errors']++;
                $result['error'] = I18n::t($problem->key, ...array_map(strval(...), $problem->params));
                continue;
            }
            $result['tested']++;
            $result['conditions'] += $evaluator->conditions;
            $result['missing'] += $evaluator->missing;
            if ($matched) {
                $result['matched'][] = array_diff_key($edit, ['vars' => 0]) + ['editcount' => $edit['vars']['user_editcount'] ?? null];
            }
            if (!$assigned) {
                foreach ($required as $i => $part) {
                    try {
                        $rates[$i] += (int)(new Evaluator($edit['vars'], 0.5))->matches($part);
                    } catch (SyntaxError) {
                    }
                }
            }
        }
        $tested = max(1, $result['tested']);
        $result['conditions'] = round($result['conditions'] / $tested, 1);
        $result['missing'] = array_keys($result['missing']);
        if (!$assigned && count($required) > 1) {
            foreach ($required as $i => $part) {
                $result['rates'][] = ['code' => preg_replace('/\s+/', ' ', $part->source($code)), 'share' => (int)round($rates[$i] * 100 / $tested)];
            }
        }
        return $result;
    }
}
