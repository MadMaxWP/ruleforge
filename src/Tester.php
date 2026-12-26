<?php

namespace Ruleforge;

/** Runs a filter on edits and says which part was true. */
class Tester
{
    /** the fields of an edit somebody makes up on the test page */
    public const OWN = [
        'old' => '', 'new' => '', 'title' => 'Example', 'namespace' => '0', 'summary' => '', 'user' => 'Example user',
        'type' => 'named', 'editcount' => '3', 'age' => '1', 'groups' => '*, user', 'action' => 'edit', 'target' => 'New title',
    ];

    /** variables for a made up edit */
    public static function own(array $own): array
    {
        $own += self::OWN;
        $space = (int)$own['namespace'];
        if ($own['groups'] === self::OWN['groups'] && $own['type'] !== 'named') {
            $own['groups'] = $own['type'] === 'temp' ? '*, temp' : '*';
        }
        $page = static fn (string $name, string $title) => [
            "{$name}_namespace" => $space,
            "{$name}_title" => $space ? preg_replace('/^[^:]+:/', '', $title) : $title,
            "{$name}_prefixedtitle" => $title,
        ];
        $vars = [
            'action' => $own['action'],
            'timestamp' => (string)time(),
            'summary' => $own['summary'],
            'user_name' => $own['user'],
            'user_type' => $own['type'],
            'user_unnamed_ip' => $own['type'] === 'named' ? null : (filter_var($own['user'], FILTER_VALIDATE_IP) ?: '192.0.2.1'),
            'user_editcount' => $own['type'] === 'ip' ? null : (int)$own['editcount'],
            'user_age' => $own['type'] === 'ip' ? 0 : (int)((float)$own['age'] * 86400),
            'user_groups' => array_values(array_filter(array_map(trim(...), explode(',', $own['groups'])))),
            'user_rights' => self::rights($own['groups']),
            'user_mobile' => false,
            'user_app' => false,
        ];
        // every action has variables of its own
        if ($own['action'] === 'move') {
            $vars += ['moved_from_id' => 1, 'moved_from_age' => 31536000] + $page('moved_from', $own['title']) + $page('moved_to', $own['target']);
        } elseif (!str_contains($own['action'], 'account')) {
            $old = $own['old'] !== '' || $own['action'] === 'delete';
            $vars += $page('page', $own['title']) + [
                'page_id' => $old ? 1 : 0,
                'page_age' => $old ? 31536000 : 0,
                'page_last_edit_age' => $old ? 86400 : null,
                'page_first_contributor' => $old ? 'Somebody else' : '',
                'page_recent_contributors' => $old ? ['Somebody else'] : [],
            ];
        }
        if (in_array($own['action'], ['edit', 'upload'], true)) {
            $vars += ['new_content_model' => 'wikitext', 'old_content_model' => $own['old'] === '' ? '' : 'wikitext'] + self::text($own['old'], $own['new']);
        }
        if (in_array($own['action'], ['createaccount', 'autocreateaccount'], true)) {
            $vars += ['account_name' => $own['user'], 'account_type' => $own['type']];
        }
        return $vars;
    }

    /** the rights these groups have on most wikis, filters ask for them a lot */
    private static function rights(string $groups): array
    {
        $rights = [
            '*' => ['read', 'edit', 'createpage', 'createtalk'],
            'user' => ['minoredit', 'sendemail', 'editmyoptions'],
            'autoconfirmed' => ['autoconfirmed', 'editsemiprotected', 'move', 'upload', 'skipcaptcha'],
            'confirmed' => ['autoconfirmed', 'editsemiprotected', 'move', 'upload', 'skipcaptcha'],
            'extendedconfirmed' => ['extendedconfirmed'],
            'bot' => ['bot', 'autopatrol', 'noratelimit'],
            'rollbacker' => ['rollback'],
            'sysop' => ['autopatrol', 'block', 'delete', 'editprotected', 'noratelimit', 'patrol', 'protect', 'rollback', 'undelete'],
        ];
        return array_values(array_unique(array_merge(...array_map(static fn ($group) => $rights[trim($group)] ?? [], explode(',', $groups)))));
    }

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

    /** links the way they end up in added_links: small letters in the host, always a path */
    private static function links(string $text): array
    {
        $text = preg_replace('~<nowiki>.*?</nowiki>|<!--.*?-->~is', '', $text);
        preg_match_all('~(?:https?:|ftp:|(?<=\[))//[^\s<>\[\]"{}|]+~i', $text, $m);
        $links = array_map(static function (string $link): string {
            $link = rtrim($link, '.,;:!?\'' . (str_contains($link, '(') ? '' : ')'));
            preg_match('~^(\w*:?)//([^/?#]*)(.*)$~s', $link, $part);
            $rest = $part[3] === '' || $part[3][0] !== '/' ? "/$part[3]" : $part[3];
            return (strtolower($part[1]) ?: 'https:') . '//' . mb_strtolower($part[2]) . $rest;
        }, $m[0]);
        return array_values(array_unique($links));
    }

    /** a log entry copied from the api, or only its variables. null when it can't be read */
    public static function pasted(string $json, Wiki $wiki): ?array
    {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return null;
        }
        $entry = $data['query']['abuselog'][0] ?? (isset($data['details']) ? $data : ['details' => $data]);
        if (!is_array($entry) || !is_array($entry['details'] ?? null)) {
            return null;
        }
        $vars = [];
        foreach ($entry['details'] as $name => $value) {
            if (is_string($name) && Catalog::variable(Catalog::deprecated()[$name] ?? $name) && (!is_array($value) || array_filter($value, is_scalar(...)) === $value)) {
                $vars[$name] = $value;
            }
        }
        $text = static fn (string $key) => is_scalar($entry[$key] ?? null) ? $entry[$key] : null;
        return $wiki->entry(['details' => $vars] + array_filter(['id' => $text('id'), 'title' => $text('title'), 'user' => $text('user'), 'timestamp' => $text('timestamp')], static fn ($value) => $value !== null));
    }

    /**
     * one edit in detail
     * @param string $also something to work out besides, like length(added_lines)
     */
    public static function one(string $code, array $vars, string $also = ''): array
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
        $conditions = $evaluator->conditions;
        $missing = array_keys($evaluator->missing);
        $extra = null;
        if (trim($also) !== '') {
            try {
                $root = (new Filter($also))->root;
                $extra = $root ? self::short((clone $evaluator)->run($root)->native(), 2000) : null;
            } catch (SyntaxError $problem) {
                $extra = I18n::t($problem->key, ...array_map(strval(...), $problem->params));
            }
        }
        [$old, $new] = [$vars['old_wikitext'] ?? null, $vars['new_wikitext'] ?? null];
        return [
            'matched' => $matched,
            'error' => $error,
            'conditions' => $conditions,
            'missing' => $missing,
            'parts' => $filter->condition() ? self::parts($filter, $filter->condition(), $evaluator, clone $evaluator) : [],
            'vars' => self::shown($vars),
            'also' => $extra,
            'diff' => is_string($old) && is_string($new) && $old !== $new ? Diff::lines($old, $new) : [],
        ];
    }

    /**
     * the tree of checks with what came out
     *
     * @param Evaluator $spare works out the checks that weren't needed
     * @param bool $short leaves out the values and the matches
     */
    private static function parts(Filter $filter, Node $node, Evaluator $evaluator, Evaluator $spare, int $depth = 0, bool $short = false): array
    {
        $rows = [];
        $joined = $node->type === 'logic' && $node->op !== '^';
        $whole = ($evaluator->seen[spl_object_id($node)] ?? null)?->bool();
        foreach ($joined ? $node->chain() : [$node] as $part) {
            $value = $evaluator->seen[spl_object_id($part)] ?? null;
            $other = $value;
            if (!$value) {
                try {
                    $other = $spare->run($part);
                } catch (SyntaxError) {
                }
            }
            $seen = $value ? $evaluator->seen : $spare->seen;
            $inner = $part->type === 'not' ? $part->children[0] : $part;
            $group = $inner->type === 'logic' && $inner->op !== '^' && $depth < 5;
            $rows[] = [
                'code' => preg_replace('/\s+/', ' ', $part->source($filter->code)),
                'result' => $other?->bool(),
                'needed' => $value !== null,
                // in a & b & c that came out false only the false one matters
                'decided' => $value && (!$joined || $whole === ($node->op === '&') || $value->bool() === $whole),
                'join' => $group ? $inner->op : '',
                'not' => $group && $part->type === 'not',
                'items' => $group ? self::parts($filter, $inner, $evaluator, $spare, $depth + 1, $short) : [],
                'values' => $group || $short ? [] : self::values($inner, $seen),
                'found' => $group || $short ? [] : Found::in($inner, $seen),
            ];
        }
        return $rows;
    }

    /**
     * what a check looked at, as short as possible
     * @return array{0: ?string, 1: string}[] name and value. no name when both sides of a comparison are there
     */
    private static function values(Node $node, array $seen): array
    {
        $value = static fn (Node $part) => $seen[spl_object_id($part)] ?? null;
        if ($node->type === 'compare') {
            [$left, $right] = $node->children;
            $sides = [$value($left), $value($right)];
            if ($sides[0] && $sides[1] && !($left->isVar() && $right->isLiteral()) && !($right->isVar() && $left->isLiteral())) {
                $texts = array_map(static fn ($side) => $side->type === 'string' ? '"' . $side->data . '"' : self::short($side->native()), $sides);
                if (max(array_map(mb_strlen(...), $texts)) <= 40) {
                    return [[null, "$texts[0] $node->op $texts[1]"]];
                }
            }
        }
        $values = [];
        foreach ($node->walk() as $part) {
            if ($part->isVar() && $part->type === 'atom' && $value($part)) {
                $values[$part->name()] = [$part->name(), self::short($value($part)->native(), 80, str_contains($part->name(), 'lines') ? ' ↵ ' : ', ')];
            } elseif (in_array($part->op, ['norm', 'ccnorm'], true) && $value($part)) {
                $values["$part->op()"] ??= ["$part->op()", self::short($value($part)->native(), 80)];
            }
        }
        return array_values($values);
    }

    private static function short(mixed $value, int $length = 120, string $between = ' ↵ '): string
    {
        $text = is_array($value) ? implode($between, array_map(static fn ($item) => is_scalar($item) ? (string)$item : '…', $value))
            : (is_string($value) ? $value : strtolower(var_export($value, true)));
        return mb_strimwidth(mb_scrub($text), 0, $length, '…');
    }

    /**
     * every variable of an edit, by group
     * @return array<string, array{rows: array<string, array{0: string, 1: string}>, empty: string[]}> value and a note
     */
    private static function shown(array $vars): array
    {
        $groups = array_fill_keys(['general', 'user', 'page', 'moved_from', 'moved_to', 'account', 'file', 'change'], ['rows' => [], 'empty' => []]);
        $order = array_flip(array_keys(Catalog::variables()));
        uksort($vars, static fn ($a, $b) => ($order[$a] ?? 999) <=> ($order[$b] ?? 999));
        foreach ($vars as $name => $value) {
            $group = Catalog::variable($name)['group'] ?? 'general';
            if ($value === '' || $value === [] || $value === null) {
                $groups[$group]['empty'][] = $name;
                continue;
            }
            $base = $name === 'new_pst' ? 'new_wikitext' : preg_replace('/_pst$/', '', $name);
            $note = match (true) {
                $base !== $name && ($vars[$base] ?? null) === $value => I18n::t('test-same', $base),
                $name === 'timestamp' && is_numeric($value) => gmdate('Y-m-d H:i', (int)$value) . ' UTC',
                str_ends_with($name, '_age') && is_numeric($value) && $value > 0 => self::age((int)$value),
                $name === 'page_namespace' && is_numeric($value) && isset(I18n::all()["namespace-$value"]) => I18n::t("namespace-$value"),
                default => '',
            };
            $text = $base !== $name && $note !== '' ? '' : self::short($value, 3000, str_contains($name, 'lines') ? "\n" : ', ');
            $groups[$group]['rows'][$name] = [$text, $note];
        }
        return array_filter($groups, static fn ($group) => $group['rows'] || $group['empty']);
    }

    private static function age(int $seconds): string
    {
        foreach (['day' => 86400, 'hour' => 3600, 'minute' => 60] as $unit => $length) {
            if ($seconds >= $length) {
                return I18n::t("time-$unit", number_format(intdiv($seconds, $length)));
            }
        }
        return I18n::t('time-second', $seconds);
    }

    /**
     * many edits at once
     * @param array[] $edits from Wiki::recent() or Wiki::hits()
     * @param ?string $before older rules, to see what changed
     * @param bool $caught the filter matched all of these on the wiki
     */
    public static function many(string $code, array $edits, ?string $before = null, bool $caught = false): array
    {
        $filter = new Filter($code);
        $old = null;
        try {
            $old = $before === null || $caught ? null : new Filter($before);
        } catch (SyntaxError) {
        }
        $start = microtime(true);
        $result = ['tested' => 0, 'matched' => [], 'lost' => [], 'missed' => [], 'errors' => 0, 'error' => null, 'conditions' => 0, 'missing' => [], 'rates' => [], 'compared' => $caught || $old?->root];
        foreach ($edits as $edit) {
            if (microtime(true) > $start + 15) {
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
            $did = $caught ?: null;
            if ($old?->root) {
                try {
                    $did = (new Evaluator($edit['vars'], 1.0))->matches($old->root);
                } catch (SyntaxError) {
                }
            }
            $row = array_diff_key($edit, ['vars' => 0]) + ['editcount' => $edit['vars']['user_editcount'] ?? null, 'new' => $matched && $did === false, 'found' => [], 'stopped' => null];
            // looking at every check takes longer than stopping early
            if ($filter->condition() && microtime(true) < $start + 7) {
                $parts = self::parts($filter, $filter->condition(), $evaluator, clone $evaluator, 0, true);
                self::add($result['rates'], $parts);
                $no = array_values(array_filter($parts, static fn ($part) => $part['needed'] && $part['result'] === false));
                $row['stopped'] = !$matched && count($no) === 1 ? $no[0]['code'] : null;
            }
            if ($matched) {
                $result['matched'][] = ['found' => Found::in($filter->root, $evaluator->seen, 2)] + $row;
            } else {
                $result[$did ? 'lost' : 'missed'][] = $row;
            }
        }
        $result['conditions'] = round($result['conditions'] / max(1, $result['tested']), 1);
        $result['missing'] = array_keys($result['missing']);
        if (count($result['rates']) === 1 && !$result['rates'][0]['items']) {
            $result['rates'] = [];
        }
        return $result;
    }

    /**
     * what a fix changes on real edits
     * @param array[] $edits from Wiki::recent() or Wiki::hits()
     */
    public static function fix(string $before, string $after, array $edits): array
    {
        $filters = [new Filter($before), new Filter($after)];
        $start = microtime(true);
        $result = ['tested' => 0, 'whole' => [0, 0], 'new' => [], 'lost' => [], 'checks' => [], 'only' => [], 'missing' => []];
        foreach ($edits as $edit) {
            if (microtime(true) > $start + 20) {
                break;
            }
            $matched = $parts = [];
            try {
                foreach ($filters as $side => $filter) {
                    $evaluator = new Evaluator($edit['vars'], 1.0);
                    $matched[$side] = $evaluator->matches($filter->root);
                    $parts[$side] = $filter->condition() ? self::leaves(self::parts($filter, $filter->condition(), $evaluator, clone $evaluator)) : [];
                    $result['missing'] += $evaluator->missing;
                }
            } catch (SyntaxError) {
                continue;
            }
            $result['tested']++;
            $result['whole'][0] += (int)$matched[0];
            $result['whole'][1] += (int)$matched[1];
            $row = array_diff_key($edit, ['vars' => 0]) + ['new' => false, 'found' => [], 'stopped' => null];
            $changed = false;
            // with brackets in other places the checks can't be put side by side
            foreach (count($parts[0]) === count($parts[1]) ? $parts[0] : [] as $i => $old) {
                $new = $parts[1][$i];
                $result['checks'][$i] ??= ['before' => $old['code'], 'after' => $new['code'], 'counts' => [0, 0], 'changed' => $old['code'] !== $new['code']];
                $result['checks'][$i]['counts'][0] += (int)$old['result'];
                $result['checks'][$i]['counts'][1] += (int)$new['result'];
                if ($old['result'] !== null && $new['result'] !== null && $old['result'] !== $new['result']) {
                    $result['checks'][$i]['changed'] = $changed = true;
                    $row['found'] = $row['found'] ?: ($new['result'] ? $new : $old)['found'];
                }
            }
            if ($matched[0] !== $matched[1]) {
                $result[$matched[1] ? 'new' : 'lost'][] = $row;
            } elseif ($changed) {
                $result['only'][] = $row;
            }
        }
        $result['checks'] = array_values(array_filter($result['checks'], static fn ($check) => $check['changed']));
        $result['missing'] = array_keys($result['missing']);
        return $result;
    }

    /** the single checks, without the groups around them */
    private static function leaves(array $parts): array
    {
        return array_merge(...array_map(static fn ($part) => $part['join'] ? self::leaves($part['items']) : [$part], $parts));
    }

    /** counts how often every check was true */
    private static function add(array &$rates, array $parts): void
    {
        foreach ($parts as $i => $part) {
            $rates[$i] ??= ['code' => $part['code'], 'join' => $part['join'], 'not' => $part['not'], 'true' => 0, 'known' => 0, 'items' => []];
            $rates[$i]['true'] += (int)$part['result'];
            $rates[$i]['known'] += $part['result'] === null ? 0 : 1;
            self::add($rates[$i]['items'], $part['items']);
        }
    }
}
