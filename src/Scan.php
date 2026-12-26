<?php

namespace Ruleforge;

/** Goes through every public filter of a wiki. */
class Scan
{
    /** @param bool $global only the global filters, for meta */
    public static function run(Wiki $wiki, bool $all = false, bool $global = false): array
    {
        $shapes = [];
        $globals = $wiki->runsGlobals() ? Wiki::globals() : null;
        if ($globals && !$wiki->isMeta()) {
            try {
                foreach (Wiki::find('global')->filters() as $filter) {
                    if (isset($globals[$filter['id']]) && !empty($filter['pattern']) && ($shape = self::shape($filter['pattern']))) {
                        $shapes[$shape] ??= 'global-' . $filter['id'];
                    }
                }
            } catch (WikiError) {
                // the scan is still useful without it
            }
        }

        $rows = [];
        $totals = ['filters' => 0, 'hidden' => 0, 'problems' => 0, 'least' => 0, 'most' => 0, 'levels' => ['error' => 0, 'warning' => 0, 'hint' => 0]];
        $heavy = [];
        foreach ($wiki->filters($all) as $filter) {
            if ($global && $globals && !isset($globals[$filter['id']])) {
                continue;
            }
            if (!isset($filter['pattern'])) {
                $totals['hidden']++;
                continue;
            }
            $code = $filter['pattern'];
            $problems = Lint::check($code, $filter['enabled'] ?? true ? $code : '', $wiki->known($code, $wiki->isMeta() && isset($globals[$filter['id']])));
            $row = [
                'wiki' => $wiki->host,
                'id' => $filter['id'],
                'name' => $filter['description'] ?? '',
                'enabled' => (bool)($filter['enabled'] ?? true),
                'global' => $wiki->isMeta() && isset($globals[$filter['id']]),
                'actions' => is_array($filter['actions'] ?? null) ? $filter['actions'] : array_filter(explode(',', (string)($filter['actions'] ?? ''))),
                'hits' => $filter['hits'] ?? null,
                'edited' => substr($filter['lastedittime'] ?? '', 0, 10),
                'least' => null,
                'most' => null,
                'lighter' => false,
                'same' => null,
            ];
            try {
                $parsed = new Filter($code);
                $row['least'] = $parsed->leastConditions();
                $row['most'] = $parsed->mostConditions();
                $row['lighter'] = Optimizer::run($code)['notes'] !== [];
                foreach (array_keys($parsed->variables()) as $name) {
                    if (Catalog::variable($name)['cost'] >= Catalog::HEAVY && $row['enabled']) {
                        $heavy[$name][] = $filter['id'];
                    }
                }
                $shape = self::shape($code);
                $row['same'] = $shapes[$shape] ?? null;
                $shapes[$shape] ??= (string)$filter['id'];
            } catch (SyntaxError) {
            }
            // filters that never matched in half a year
            if ($row['hits'] === 0 && $row['enabled'] && $row['edited'] !== '' && $row['edited'] < date('Y-m-d', time() - 183 * 86400)) {
                $problems[] = ['level' => 'hint', 'key' => 'hint-never-matched', 'text' => I18n::t('hint-never-matched', $row['edited']), 'line' => null, 'fix' => null];
            }
            if ($row['same'] !== null) {
                $problems[] = ['level' => 'hint', 'key' => 'hint-same-filter', 'text' => I18n::t('hint-same-filter', $row['same']), 'line' => null, 'fix' => null];
            }
            $row['problems'] = self::merge($problems);
            $totals['filters']++;
            $totals['problems'] += $problems ? 1 : 0;
            if ($row['enabled']) {
                $totals['least'] += $row['least'] ?? 0;
                $totals['most'] += $row['most'] ?? 0;
            }
            foreach (array_unique(array_column($problems, 'level')) as $level) {
                $totals['levels'][$level]++;
            }
            $rows[] = $row;
        }
        uasort($heavy, static fn ($a, $b) => count($b) <=> count($a));
        // these run there too and share the condition limit
        $also = $wiki->isMeta() ? 0 : count(array_filter($globals ?? []));
        return ['wiki' => $wiki->host, 'globals' => $also, 'rows' => $rows, 'totals' => $totals, 'heavy' => $heavy];
    }

    /** the same problem on several lines is one row. @param array[] $problems @return array[] */
    private static function merge(array $problems): array
    {
        $rows = [];
        foreach ($problems as $problem) {
            $rows[$problem['level'] . $problem['text']] ??= $problem + ['lines' => []];
            $rows[$problem['level'] . $problem['text']]['lines'][] = $problem['line'];
        }
        foreach ($rows as &$row) {
            $row['line'] = implode(', ', array_unique(array_filter($row['lines'])));
            unset($row['lines']);
        }
        return array_values($rows);
    }

    private static function shape(string $code): ?string
    {
        try {
            return hash('xxh128', (new Filter($code))->root?->shape() ?? '');
        } catch (SyntaxError) {
            return null;
        }
    }

    /** @param array[] $rows */
    public static function csv(array $rows): string
    {
        $out = fopen('php://memory', 'r+');
        fputcsv($out, ['wiki', 'filter', 'name', 'enabled', 'hits', 'last edit', 'conditions', 'level', 'line', 'problem'], ',', '"', '');
        // a cell that starts with = would run as a formula in a spreadsheet
        $safe = static fn (string $text) => preg_match('/^[=+\-@\t]/', $text) ? "'$text" : $text;
        foreach ($rows as $row) {
            foreach ($row['problems'] ?: [['level' => '', 'line' => '', 'text' => '']] as $problem) {
                fputcsv($out, [$row['wiki'], $row['id'], $safe($row['name']), $row['enabled'] ? 'yes' : 'no', $row['hits'], $row['edited'], $row['most'], $problem['level'], $problem['line'], $safe(str_replace('`', '', $problem['text']))], ',', '"', '');
            }
        }
        rewind($out);
        return stream_get_contents($out);
    }

    /** @param array[] $rows */
    public static function wikitext(array $rows): string
    {
        $out = "{| class=\"wikitable sortable\"\n! " . I18n::t('scan-filter') . ' !! ' . I18n::t('scan-hits') . ' !! ' . I18n::t('scan-problems') . "\n";
        foreach ($rows as $row) {
            if (!$row['problems']) {
                continue;
            }
            $lines = array_map(static fn ($problem) => '* ' . ($problem['line'] ? I18n::t('line', $problem['line']) . ': ' : '') . preg_replace('/`([^`]+)`/', '<code><nowiki>$1</nowiki></code>', str_replace(['<', '{{', '|'], ['&lt;', '&#123;&#123;', '&#124;'], $problem['text'])), $row['problems']);
            $out .= "|-\n| [[Special:AbuseFilter/$row[id]|$row[id]]] <nowiki>" . str_replace('<', '&lt;', $row['name']) . "</nowiki>\n| " . ($row['hits'] ?? '') . "\n|\n" . implode("\n", $lines) . "\n";
        }
        return $out . "|}\n";
    }
}
