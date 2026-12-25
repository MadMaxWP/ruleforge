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
        $split = static fn ($line) => preg_match_all('/\w+|\s+|./us', $line, $m) ? $m[0] : [];
        $sides = [[], []];
        $kept = 0;
        foreach (self::myers($split($old), $split($new)) as [$sign, $word]) {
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
        return $kept * 3 < max(strlen($old), strlen($new)) ? [[[false, $old]], [[false, $new]]] : $sides;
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

    /** the text edit_diff has */
    public static function unified(array $lines): string
    {
        $out = '';
        [$old, $new] = [1, 1];
        $count = count($lines);
        for ($i = 0; $i < $count;) {
            if ($lines[$i][0] === ' ') {
                $old++;
                $new++;
                $i++;
                continue;
            }
            $removed = $added = [];
            while ($i < $count && $lines[$i][0] !== ' ') {
                if ($lines[$i][0] === '-') {
                    $removed[] = $lines[$i][1];
                } else {
                    $added[] = $lines[$i][1];
                }
                $i++;
            }
            $out .= sprintf("@@ -%d,%d +%d,%d @@\n", $old, count($removed), $new, count($added))
                . implode('', array_map(static fn ($line) => "-$line\n", $removed))
                . implode('', array_map(static fn ($line) => "+$line\n", $added));
            $old += count($removed);
            $new += count($added);
        }
        return $out;
    }
}
