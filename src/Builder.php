<?php

namespace Ruleforge;

/** Turns the form of the "make" page into rules. */
class Builder
{
    private const MAX_DEPTH = 6;

    /**
     * What a check can look at. kind decides which form is shown:
     * text, number, time, choice, group, ip, yesno, delta or pattern
     */
    public static function subjects(): array
    {
        $text = ['kind' => 'text'];
        $number = ['kind' => 'number'];
        $time = ['kind' => 'time'];
        return [
            'user' => [
                'user_type' => ['kind' => 'choice', 'choices' => 'user-type', 'values' => ['ip', 'temp', 'named']],
                'user_groups' => ['kind' => 'group'],
                'user_editcount' => $number,
                'user_age' => $time,
                'user_name' => $text,
                'user_unnamed_ip' => ['kind' => 'ip'],
                'user_mobile' => ['kind' => 'yesno'],
                'account_name' => $text,
            ],
            'page' => [
                'page_namespace' => ['kind' => 'choice', 'choices' => 'namespace', 'values' => [0, 1, 2, 3, 4, 5, 6, 7, 10, 11, 14, 15, 118, 119, 828, 829]],
                'page_prefixedtitle' => $text,
                'page_title' => $text,
                'page_new' => ['kind' => 'yesno'],
                'page_age' => $time,
                'page_last_edit_age' => $time,
                'page_first' => ['kind' => 'yesno'],
            ],
            'change' => [
                'added_lines' => $text,
                'removed_lines' => $text,
                'more_removed' => ['kind' => 'pattern'],
                'more_added' => ['kind' => 'pattern'],
                'edit_delta' => ['kind' => 'delta'],
                'summary' => $text,
                'new_wikitext' => $text,
                'old_wikitext' => $text,
                'new_size' => $number,
                'old_size' => $number,
                'added_links' => $text,
                'file_mime' => $text,
                'file_size' => $number,
                'action' => ['kind' => 'choice', 'choices' => 'action', 'values' => Catalog::ACTIONS],
            ],
            // for what the form can't say
            'code' => [
                'code' => ['kind' => 'code'],
            ],
        ];
    }

    public static function subject(string $name): ?array
    {
        foreach (self::subjects() as $group) {
            if (isset($group[$name])) {
                return $group[$name];
            }
        }
        return null;
    }

    /** @return array{rules: string, empty: int} empty is how many checks were not filled in */
    public static function rules(array $form): array
    {
        $empty = 0;
        $rules = self::group($form, $empty, 0);
        if ($rules === '') {
            return ['rules' => '', 'empty' => $empty];
        }
        $setup = is_string($form['setup'] ?? null) ? rtrim(trim($form['setup']), ';') : '';
        if ($setup !== '') {
            $rules = "$setup;\n$rules";
        }
        $filter = new Filter($rules);
        // things about an edit only make sense for edits. a filter that was opened stays as it was
        $needs = [];
        foreach (empty($form['opened']) && $setup === '' ? array_keys($filter->variables()) : [] as $name) {
            $has = Catalog::variable($name)['actions'];
            $needs = $has ? ($needs ? array_intersect($needs, $has) : $has) : $needs;
        }
        if ($needs && $filter->actions() === null) {
            $action = 'action == "' . (in_array('edit', $needs, true) ? 'edit' : reset($needs)) . '"';
            $or = $filter->condition()->type === 'logic' && $filter->condition()->op !== '&';
            $rules = "$action & " . ($or ? "($rules)" : $rules);
        }
        return ['rules' => self::rename(Formatter::run(Optimizer::run($rules)['code'])), 'empty' => $empty];
    }

    /** old names become the current ones, also when one of ours gets old */
    private static function rename(string $rules): string
    {
        $edits = [];
        foreach ((new Filter($rules))->nodes() as $node) {
            $new = $node->type === 'atom' && $node->isVar() ? Catalog::deprecated()[$node->name()] ?? null : null;
            if ($new) {
                $edits[] = [$node->innerStart, $node->innerEnd, $new];
            }
        }
        return Lint::apply($rules, $edits);
    }

    private static function group(array $form, int &$empty, int $depth): string
    {
        if ($depth > self::MAX_DEPTH) {
            return '';
        }
        $parts = [];
        foreach (array_slice((array)($form['items'] ?? []), 0, 300) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $part = isset($item['items']) ? self::group($item, $empty, $depth + 1) : self::check($item);
            if ($part === '') {
                $empty++;
            } else {
                $parts[] = $part;
            }
        }
        if (!$parts) {
            return '';
        }
        $match = $form['match'] ?? 'all';
        $rules = implode($match === 'all' ? ' & ' : ' | ', $parts);
        if ($match === 'none') {
            return "!($rules)";
        }
        return $depth && count($parts) > 1 ? "($rules)" : $rules;
    }

    public static function check(array $item): string
    {
        $name = self::word($item['subject'] ?? '');
        $subject = self::subject($name);
        $op = self::word($item['op'] ?? '');
        $value = $item['value'] ?? '';
        if (!$subject) {
            return '';
        }
        switch ($subject['kind']) {
            case 'code':
                $code = is_string($value) ? trim($value) : '';
                return $code === '' ? '' : (preg_match('~^\(.*\)$|^[\w.]+$~s', $code) && self::whole($code) ? $code : "($code)");
            case 'yesno':
                $check = ['page_new' => 'page_id == 0', 'page_first' => 'page_first_contributor == user_name', 'user_mobile' => 'user_mobile'][$name];
                return $op === 'no' ? "!($check)" : $check;
            case 'choice':
                $picked = array_map(static fn ($v) => is_numeric($v) ? (int)$v : $v, array_values((array)$value));
                // a wiki can have namespaces of its own
                $picked = array_filter($picked, static fn ($v) => $name === 'page_namespace' ? is_int($v) : in_array($v, $subject['values'], true));
                $picked = array_values($picked);
                if (!$picked) {
                    return '';
                }
                $picked = array_map(static fn ($v) => is_int($v) ? (string)$v : Tokenizer::quote($v), $picked);
                $check = count($picked) === 1 ? "$name == $picked[0]" : "equals_to_any($name, " . implode(', ', $picked) . ')';
                return $op === 'not' ? "!($check)" : $check;
            case 'group':
                $groups = self::words($value);
                if (!$groups) {
                    return '';
                }
                $list = implode(', ', array_map(Tokenizer::quote(...), $groups));
                $check = count($groups) === 1 ? "$list in $name" : "contains_any($name, $list)";
                return $op === 'not' ? "!($check)" : $check;
            case 'ip':
                $ranges = array_filter(self::words($value), static fn ($range) => Ip::range($range) !== null);
                if (!$ranges) {
                    return '';
                }
                $check = "ip_in_ranges($name, " . implode(', ', array_map(Tokenizer::quote(...), $ranges)) . ')';
                return $op === 'not' ? "!$check" : $check;
            case 'number':
            case 'time':
                if (!is_numeric($value)) {
                    return '';
                }
                $number = (int)round($value * ($subject['kind'] === 'time' ? max(1, (int)($item['unit'] ?? 1)) : 1));
                return "$name " . (['less' => '<', 'more' => '>', 'is' => '==', 'not' => '!='][$op] ?? '<') . " $number";
            case 'delta':
                if (!is_numeric($value)) {
                    return '';
                }
                $size = abs((int)$value);
                return match ($op) {
                    'shrank' => "edit_delta < -$size",
                    'under' => 'edit_delta < ' . (int)$value,
                    default => "edit_delta > $size",
                };
            case 'pattern':
                if (!is_string($value) || trim($value) === '') {
                    return '';
                }
                $regex = Tokenizer::quoteRegex($value);
                $sign = $name === 'more_removed' ? '>' : '<';
                return "rcount($regex, removed_lines) $sign rcount($regex, added_lines)";
        }
        return self::text($name, $op, $value, $item);
    }

    private static function text(string $name, string $op, mixed $value, array $item): string
    {
        $loose = self::word($item['loose'] ?? 'case');
        $text = match ($loose) {
            'case' => "lcase($name)",
            'lookalike' => "ccnorm($name)",
            'spaced' => "norm($name)",
            default => $name,
        };
        $change = static fn (string $word) => match ($loose) {
            'case' => mb_strtolower($word),
            'lookalike' => Evaluator::ccnorm($word),
            'spaced' => Evaluator::norm($word),
            default => $word,
        };

        if (in_array($op, ['longer', 'shorter', 'times'], true) && !is_numeric($item['number'] ?? $value)) {
            return '';
        }
        if ($op === 'longer' || $op === 'shorter') {
            // a list counts its lines, so make it a text first
            $length = Catalog::variable($name)['type'] === 'array' ? "length(string($name))" : "length($name)";
            return $length . ($op === 'longer' ? ' > ' : ' < ') . (int)$value;
        }
        if (in_array($op, ['regex', 'not_regex', 'times'], true)) {
            if (!is_string($value) || $value === '') {
                return '';
            }
            $regex = Tokenizer::quoteRegex($value);
            $ignore = $loose !== 'exact';
            if ($op === 'times') {
                return ($ignore ? 'ircount' : 'rcount') . "($regex, $name) >= " . max(1, (int)$item['number']);
            }
            $check = "$name " . ($ignore ? 'irlike' : 'rlike') . " $regex";
            if ($op === 'regex' && !empty($item['fresh']) && $name === 'added_lines') {
                return "$check & !(removed_lines " . ($ignore ? 'irlike' : 'rlike') . " $regex)";
            }
            return $op === 'regex' ? $check : "!($check)";
        }

        $words = array_values(array_filter(array_unique(array_map($change, self::words($value))), static fn ($word) => $word !== ''));
        if (!$words) {
            return '';
        }
        // added lines are a list, so this is about every line. norm() puts them all in one
        $lines = Catalog::variable($name)['type'] === 'array' && $loose !== 'spaced';
        if ($lines && in_array($op, ['is', 'isnot', 'starts', 'ends'], true)) {
            $any = implode('|', array_map(static fn ($word) => preg_quote($word), $words));
            $any = count($words) > 1 ? "(?:$any)" : $any;
            $regex = Tokenizer::quoteRegex('(?m)' . ($op === 'ends' ? '' : '^') . $any . ($op === 'starts' ? '' : '$'));
            return $op === 'isnot' ? "!($text rlike $regex)" : "$text rlike $regex";
        }
        if ($op === 'is' || $op === 'isnot') {
            $list = implode(', ', array_map(Tokenizer::quote(...), $words));
            $check = count($words) === 1 ? "$text == $list" : "equals_to_any($text, $list)";
            return $op === 'is' ? $check : "!($check)";
        }
        if ($op === 'starts' || $op === 'ends') {
            $any = implode('|', array_map(static fn ($word) => preg_quote($word), $words));
            $any = count($words) > 1 ? "(?:$any)" : $any;
            return "$text rlike " . Tokenizer::quoteRegex($op === 'starts' ? "^$any" : "$any\$");
        }
        $list = implode(', ', array_map(Tokenizer::quote(...), $words));
        $find = static fn (string $in, bool $all = false) => count($words) === 1 ? "$in contains $list" : ($all ? 'contains_all' : 'contains_any') . "($in, $list)";
        $check = $find($text, $op === 'all');
        if (!empty($item['fresh']) && $name === 'added_lines' && $op === 'any') {
            return "$check & !(" . $find(str_replace('added_lines', 'removed_lines', $text)) . ')';
        }
        return $op === 'none' ? "!($check)" : $check;
    }

    /** the brackets around it belong together, or it needs none */
    private static function whole(string $code): bool
    {
        $root = (new Filter($code))->root;
        return $root && ($root->brackets > 0 || $root->type === 'atom');
    }

    private static function word(mixed $value): string
    {
        return is_scalar($value) ? (string)$value : '';
    }

    /** one per line. @return string[] */
    private static function words(mixed $value): array
    {
        $words = is_array($value) ? $value : preg_split('/\R/u', (string)$value);
        $words = array_map(static fn ($word) => is_scalar($word) ? trim((string)$word) : '', $words);
        return array_values(array_unique(array_filter($words, static fn ($word) => $word !== '')));
    }

    /** the text for Special:AbuseFilter/import */
    public static function import(string $rules, string $name, string $notes, array $then): string
    {
        $actions = [];
        $list = static fn (string $key) => self::words(str_replace(',', "\n", self::word($then[$key] ?? '')));
        if (!empty($then['tag']) && $list('tags')) {
            $actions['tag'] = $list('tags');
        }
        if (!empty($then['throttle'])) {
            $by = array_values(array_intersect(['user', 'ip', 'page', 'range', 'creationdate', 'editcount', 'site'], array_filter((array)($then['by'] ?? []), is_string(...))));
            $times = max(1, (int)($then['times'] ?? 3));
            $seconds = max(1, (int)($then['seconds'] ?? 60));
            $actions['throttle'] = ['0', "$times,$seconds", $by ? implode(',', $by) : 'user,ip'];
        }
        if (!empty($then['warn'])) {
            $actions['warn'] = ['abusefilter-warning'];
        }
        if (!empty($then['disallow'])) {
            $actions['disallow'] = ['abusefilter-disallowed'];
        }
        if (!empty($then['block'])) {
            $actions['block'] = ['noTalkBlockSet', '31 hours', '31 hours'];
        }
        return json_encode([
            'data' => [
                'rules' => $rules,
                'name' => $name,
                'comments' => $notes,
                'group' => 'default',
                'actions' => array_keys($actions),
                // left off, so it can be looked at before it runs
                'enabled' => false,
                'deleted' => false,
                'privacylevel' => self::protects($rules) ? 2 : 0,
                // only meta looks at this
                'global' => !empty($then['global']),
            ],
            'actions' => $actions ?: new \stdClass(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function protects(string $rules): bool
    {
        foreach (array_keys((new Filter($rules))->variables()) as $name) {
            if (Catalog::variable($name)['protected'] ?? false) {
                return true;
            }
        }
        return false;
    }
}
