<?php

namespace Ruleforge;

/** Shows what the searches of a check found. */
class Found
{
    private const AROUND = 40;

    /**
     * @param array<int, Value> $seen from the evaluator
     * @return array{0: string, 1: string, 2: string}[] text before, the match, text after
     */
    public static function in(Node $check, array $seen, int $limit = 3): array
    {
        $rows = [];
        foreach ($check->walk() as $node) {
            if (!in_array($node->type, ['keyword', 'call'], true) || !($seen[spl_object_id($node)] ?? null)?->bool()) {
                continue;
            }
            $values = array_map(static fn ($kid) => ($seen[spl_object_id($kid)] ?? null)?->string() ?? '', $node->children);
            $place = self::place($node, $values);
            if ($place === null || $place[2] === 0) {
                continue;
            }
            [$text, $start, $length] = $place;
            $row = [
                ($start > self::AROUND ? '…' : '') . mb_scrub(mb_strcut($text, max(0, $start - self::AROUND), min($start, self::AROUND))),
                mb_strimwidth(mb_scrub(substr($text, $start, $length)), 0, 200, '…'),
                mb_scrub(mb_strcut($text, $start + $length, self::AROUND)) . (strlen($text) > $start + $length + self::AROUND ? '…' : ''),
            ];
            $row = array_map(static fn ($part) => str_replace("\n", ' ↵ ', $part), $row);
            if (!in_array($row, $rows, true)) {
                $rows[] = $row;
            }
            if (count($rows) === $limit) {
                break;
            }
        }
        return $rows;
    }

    /** @param string[] $values @return array{0: string, 1: int, 2: int}|null the text, where it starts and how long it is */
    private static function place(Node $node, array $values): ?array
    {
        [$first, $second] = $values + ['', ''];
        switch ($node->op) {
            case 'in':
                return self::word($second, [$first]);
            case 'contains':
            case 'contains_any':
            case 'contains_all':
                return self::word($first, array_slice($values, 1));
            case 'ccnorm_contains_any':
            case 'ccnorm_contains_all':
                return self::word(Evaluator::ccnorm($first), array_map(Evaluator::ccnorm(...), array_slice($values, 1)));
            case 'count':
                return count($values) === 2 ? self::word($second, [$first]) : null;
            case 'rlike':
            case 'regex':
            case 'irlike':
                return self::regex($first, $second, $node->op === 'irlike');
            case 'rcount':
            case 'ircount':
                return count($values) === 2 ? self::regex($second, $first, $node->op === 'ircount') : null;
        }
        return null;
    }

    private static function word(string $text, array $words): ?array
    {
        foreach ($words as $word) {
            $at = $word === '' ? false : strpos($text, $word);
            if ($at !== false) {
                return [$text, $at, strlen($word)];
            }
        }
        return null;
    }

    private static function regex(string $text, string $regex, bool $ignoreCase): ?array
    {
        return @preg_match(Regex::delimit($regex, $ignoreCase), $text, $m, PREG_OFFSET_CAPTURE) ? [$text, $m[0][1], strlen($m[0][0])] : null;
    }
}
