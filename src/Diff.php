<?php

namespace Ruleforge;

/** Line by line diff. */
class Diff
{
    /** after this many differences the rest counts as rewritten */
    private const LIMIT = 1500;

    /** @return array[] list of [' ', '-' or '+', line] */
    public static function lines(string $old, string $new): array
    {
        $a = $old === '' ? [] : explode("\n", $old);
        $b = $new === '' ? [] : explode("\n", $new);
        $head = 0;
        while (isset($a[$head], $b[$head]) && $a[$head] === $b[$head]) {
            $head++;
        }
        $tail = 0;
        while (count($a) - $tail > $head && count($b) - $tail > $head && $a[count($a) - $tail - 1] === $b[count($b) - $tail - 1]) {
            $tail++;
        }
        $same = static fn (array $lines) => array_map(static fn ($line) => [' ', $line], $lines);
        return [
            ...$same(array_slice($a, 0, $head)),
            ...self::myers(array_slice($a, $head, count($a) - $head - $tail), array_slice($b, $head, count($b) - $head - $tail)),
            ...$same($tail ? array_slice($a, -$tail) : []),
        ];
    }

    /**
     * which words of a changed line changed
     *
     * @return array{array[], array[]} pieces of the old and of the new line, as [changed, text]
     */
    public static function words(string $old, string $new): array
    {
        $split = static fn ($line) => preg_match_all('/[\p{L}\p{M}\p{N}_]+|\s+|[!=<>:&|]+|./us', $line, $m) ? $m[0] : [];
        $words = self::myers($split($old), $split($new));
        // a space or a comma that stayed between two changes only makes it hard to read
        $steps = [];
        foreach ($words as $i => [$sign, $word]) {
            $between = $sign === ' ' && $i > 0 && isset($words[$i + 1]) && $words[$i - 1][0] !== ' ' && $words[$i + 1][0] !== ' ';
            array_push($steps, ...($between && !preg_match('/[\p{L}\p{N}]/u', $word) ? [['-', $word], ['+', $word]] : [[$sign, $word]]));
        }
        $sides = [[], []];
        $kept = 0;
        foreach ($steps as [$sign, $word]) {
            $kept += $sign === ' ' ? strlen($word) : 0;
            foreach ([['-', 0], ['+', 1]] as [$own, $side]) {
                if ($sign === ' ' || $sign === $own) {
                    $last = count($sides[$side]) - 1;
                    if ($last >= 0 && $sides[$side][$last][0] === ($sign !== ' ')) {
                        $sides[$side][$last][1] .= $word;
                    } else {
                        $sides[$side][] = [$sign !== ' ', $word];
                    }
                }
            }
        }
        // marking nearly everything helps nobody
        return $kept * 4 < max(strlen($old), strlen($new)) ? [[[false, $old]], [[false, $new]]] : $sides;
    }

    /**
     * which removed and added lines belong next to each other, the most alike ones
     *
     * @param string[] $old
     * @param string[] $new
     * @return array{?int, ?int, bool}[] place in both lists and if they are alike
     */
    public static function pairs(array $old, array $new): array
    {
        [$n, $m] = [count($old), count($new)];
        $words = static fn ($line) => preg_match_all('/[\p{L}\p{M}\p{N}_]+/u', $line, $m) ? array_count_values($m[0]) : [];
        $match = [];
        if ($n * $m <= 10_000) {
            [$a, $b] = [array_map($words, $old), array_map($words, $new)];
            $best = array_fill(0, $n + 1, array_fill(0, $m + 1, 0.0));
            $alike = [];
            for ($i = $n - 1; $i >= 0; $i--) {
                for ($j = $m - 1; $j >= 0; $j--) {
                    $both = 0;
                    foreach ($a[$i] as $word => $times) {
                        $both += min($times, $b[$j][$word] ?? 0);
                    }
                    $most = max(array_sum($a[$i]), array_sum($b[$j]));
                    $share = $most ? $both / $most : 0;
                    $alike[$i][$j] = $share >= 0.4 ? $share : 0;
                    $best[$i][$j] = max($best[$i + 1][$j], $best[$i][$j + 1], $alike[$i][$j] ? $alike[$i][$j] + $best[$i + 1][$j + 1] : 0);
                }
            }
            for ($i = $j = 0; $i < $n && $j < $m;) {
                if ($alike[$i][$j] && abs($best[$i][$j] - $alike[$i][$j] - $best[$i + 1][$j + 1]) < 1e-9) {
                    $match[] = [$i++, $j++];
                } elseif ($best[$i + 1][$j] >= $best[$i][$j + 1]) {
                    $i++;
                } else {
                    $j++;
                }
            }
        }
        // what is left fills the rows in between
        $rows = [];
        [$i, $j] = [0, 0];
        foreach ([...$match, [$n, $m]] as [$toI, $toJ]) {
            while ($i < $toI || $j < $toJ) {
                $rows[] = [$i < $toI ? $i++ : null, $j < $toJ ? $j++ : null, false];
            }
            if ($i < $n && $j < $m) {
                $rows[] = [$i++, $j++, true];
            }
        }
        return $rows;
    }

    private static function myers(array $a, array $b): array
    {
        [$n, $m] = [count($a), count($b)];
        $rewritten = [...array_map(static fn ($line) => ['-', $line], $a), ...array_map(static fn ($line) => ['+', $line], $b)];
        if (!$n || !$m) {
            return $rewritten;
        }
        $v = [1 => 0];
        $trace = [];
        for ($d = 0; $d <= min($n + $m, self::LIMIT); $d++) {
            $trace[] = $v;
            for ($k = -$d; $k <= $d; $k += 2) {
                $x = $k === -$d || $k !== $d && $v[$k - 1] < $v[$k + 1] ? $v[$k + 1] : $v[$k - 1] + 1;
                $y = $x - $k;
                while ($x < $n && $y < $m && $a[$x] === $b[$y]) {
                    $x++;
                    $y++;
                }
                $v[$k] = $x;
                if ($x >= $n && $y >= $m) {
                    return self::back($a, $b, $trace);
                }
            }
        }
        return $rewritten;
    }

    private static function back(array $a, array $b, array $trace): array
    {
        [$x, $y] = [count($a), count($b)];
        $out = [];
        for ($d = count($trace) - 1; $d >= 0; $d--) {
            $v = $trace[$d];
            $k = $x - $y;
            $from = $k === -$d || $k !== $d && $v[$k - 1] < $v[$k + 1] ? $k + 1 : $k - 1;
            $fromX = $v[$from];
            $fromY = $fromX - $from;
            while ($x > $fromX && $y > $fromY && $x > 0 && $y > 0) {
                $out[] = [' ', $a[--$x]];
                $y--;
            }
            if ($d > 0) {
                $out[] = $x === $fromX ? ['+', $b[$fromY]] : ['-', $a[$fromX]];
                [$x, $y] = [$fromX, $fromY];
            }
        }
        return array_reverse($out);
    }

    /** the text edit_diff has, with two lines around every change like MediaWiki does */
    public static function unified(array $lines): string
    {
        $out = '';
        $near = 2;
        $count = count($lines);
        $next = static function (int $from) use ($lines, $count): int {
            while ($from < $count && $lines[$from][0] === ' ') {
                $from++;
            }
            return $from;
        };
        [$at, $old, $new] = [0, 1, 1];
        while (($change = $next($at)) < $count) {
            $start = max($at, $change - $near);
            $old += $start - $at;
            $new += $start - $at;
            // changes that are close share one block
            for ($end = $change; $end < $count;) {
                while ($end < $count && $lines[$end][0] !== ' ') {
                    $end++;
                }
                $again = $next($end);
                if ($again === $count || $again - $end > 2 * $near) {
                    $end = $again === $count && $count - $end <= 2 * $near ? $count : min($count, $end + $near);
                    break;
                }
                $end = $again;
            }
            $block = array_slice($lines, $start, $end - $start);
            $text = '';
            $size = ['-' => 0, '+' => 0];
            foreach (self::grouped($block) as [$sign, $line]) {
                $text .= "$sign$line\n";
                $size['-'] += $sign === '+' ? 0 : 1;
                $size['+'] += $sign === '-' ? 0 : 1;
            }
            $out .= "@@ -$old,{$size['-']} +$new,{$size['+']} @@\n$text";
            $old += $size['-'];
            $new += $size['+'];
            $at = $end;
        }
        return $out;
    }

    /** removed lines come before the added ones that replace them */
    private static function grouped(array $lines): array
    {
        $out = $added = [];
        foreach ($lines as $line) {
            if ($line[0] === '+') {
                $added[] = $line;
                continue;
            }
            if ($line[0] === ' ') {
                array_push($out, ...$added);
                $added = [];
            }
            $out[] = $line;
        }
        return [...$out, ...$added];
    }
}
