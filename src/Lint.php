<?php

namespace Ruleforge;

/**
 * Looks for mistakes. Levels: error (won't save), warning (does something else
 * than it looks like, or stopped working), hint (can be better).
 */
class Lint
{
    private const LEVELS = ['error' => 0, 'warning' => 1, 'hint' => 2];
    /** names from other languages */
    private const FUNCTIONS = [
        'lower' => 'lcase', 'lowercase' => 'lcase', 'tolower' => 'lcase', 'strtolower' => 'lcase', 'upper' => 'ucase', 'uppercase' => 'ucase',
        'len' => 'length', 'size' => 'length', 'replace' => 'str_replace', 'substring' => 'substr', 'indexof' => 'strpos', 'any' => 'contains_any', 'all' => 'contains_all',
        'includes' => 'contains_any', 'trim' => 'rmwhitespace', 'normalize' => 'norm',
    ];
    private const VARIABLES = [
        'username' => 'user_name', 'user' => 'user_name', 'editcount' => 'user_editcount', 'edit_count' => 'user_editcount', 'user_edits' => 'user_editcount', 'groups' => 'user_groups',
        'title' => 'page_title', 'page' => 'page_title', 'namespace' => 'page_namespace', 'ns' => 'page_namespace', 'comment' => 'summary', 'edit_summary' => 'summary', 'editsummary' => 'summary',
        'text' => 'new_wikitext', 'content' => 'new_wikitext', 'wikitext' => 'new_wikitext', 'newtext' => 'new_wikitext', 'oldtext' => 'old_wikitext', 'added_text' => 'added_lines', 'removed_text' => 'removed_lines',
        'added' => 'added_lines', 'removed' => 'removed_lines', 'links' => 'added_links', 'ip' => 'user_unnamed_ip', 'user_ip' => 'user_unnamed_ip', 'delta' => 'edit_delta', 'size' => 'new_size', 'account_age' => 'user_age',
    ];
    private const NORMALIZED = ['ccnorm', 'norm', 'lcase', 'ucase', 'rmwhitespace', 'rmspecials'];

    private Filter $filter;
    private string $code;
    /** @var array[] */
    private array $problems = [];

    /** what discussion boards (Flow) send as the action */
    private const BOARDS = '/^(?:reply|close-open-topic|(?:undo-)?(?:create|edit|new|delete|hide|suppress|restore|lock|close)-(?:header|post|title|topic|topic-summary))$/';

    /** a wiki doesn't save unknown variables, so for a saved filter it's us who don't know them */
    private string $saved = '';

    /**
     * @param string $saved the rules a wiki accepted already, what these came from
     * @param ?array $setup groups and namespaces of the wiki, from Wiki::setup()
     * @return array[] every problem has level, text, line, column, start, end and maybe a fix
     */
    public static function check(string $code, string $saved = '', ?array $setup = null): array
    {
        $lint = new self();
        $lint->saved = $saved;
        $lint->code = $code;
        try {
            $lint->filter = new Filter($code);
        } catch (SyntaxError $error) {
            $edit = Repair::edit($code, $error);
            $end = $error->token ? $error->token->end : $error->pos + 1;
            [$key, $params] = $edit[4] ?? Extra::why($code, $error->token) ?? [$lint->syntaxKey($error), $error->params];
            $lint->add('error', $key, $params, $error->pos, $end, $edit ? [array_slice($edit, 0, 3)] : null, $edit[3] ?? true);
            return $lint->sorted();
        }
        if (!$lint->filter->root) {
            // a wiki saves a filter with only notes, but not an empty one
            trim($code) === '' ? $lint->add('error', 'error-empty', [], 0, 0) : $lint->add('hint', 'hint-empty', [], 0, 0);
            return $lint->sorted();
        }
        $lint->names($lint->filter->root, []);
        $lint->unused();
        $lint->actions();
        foreach ($lint->filter->nodes() as $node) {
            $lint->variable($node);
            $lint->mixedLogic($node);
            $lint->order($node);
            $lint->listSearch($node);
            $lint->listCompare($node);
            $lint->neverSame($node);
            $lint->accounts($node);
            $lint->calls($node);
            $lint->regex($node);
        }
        foreach ([...Traps::find($lint->filter), ...Nearly::find($lint->filter, $setup)] as [$level, $key, $params, $node, $edits, $safe]) {
            $place = match ($key) {
                // {0,80 without the }, not the {0,80} before it
                'hint-regex-upto', 'warning-regex-braces' => $lint->spot($node, '/(?<!\\\\)' . preg_quote($params[0], '/') . '(?![\d,}])/'),
                'warning-edge-inside', 'warning-edge-sign' => $lint->spot($node, '/' . preg_quote($params[0], '/') . '(?:\\\\b)?/u'),
                'warning-anchor-inside' => $lint->spot($node, '/(?<=[\p{L}\p{N}])\^|(?<=\\\\[^\w\s])\^|(?<!\\\\)\$(?=[\p{L}\p{N}]|\\\\[^\w\s]|\|[^()|]*\)[\p{L}\p{N}])/u'),
                'hint-regex-set-or', 'hint-regex-set-text', 'warning-regex-set-word', 'warning-regex-http' => $lint->spot($node, '/' . preg_quote($params[0], '/') . '/'),
                'warning-regex-set-open' => $lint->spot($node, '/(?<![\\\\\]])\](?:[*+?]|\{\d)/'),
                'hint-lines' => $lint->spot($node, '/(?<![^|("\'])\^|\$(?![^|)"\'])/'),
                default => [$node->start, $node->end],
            };
            $lint->add($level, $key, $params, ...$place, edits: $edits, safe: $safe);
        }
        $lint->repeated();
        $lint->zeros();
        // a tip about a pattern that is wrong anyway only confuses
        foreach ($lint->problems as $key => $problem) {
            foreach ($problem['key'] === 'hint-regex-plain' ? $lint->problems : [] as $other) {
                if (preg_match('/^warning-regex/', $other['key']) && $other['start'] >= $problem['start'] && $other['end'] <= $problem['end']) {
                    unset($lint->problems[$key]);
                }
            }
        }
        $lint->heavyFirst();
        return $lint->sorted();
    }

    /** applies every safe fix. @return array{code: string, count: int} */
    public static function fix(string $code, string $saved = ''): array
    {
        $count = 0;
        for ($round = 0; $round < 60; $round++) {
            $edits = [];
            foreach (self::check($code, $saved) as $problem) {
                if ($problem['fix'] && $problem['fix']['safe']) {
                    $edits[] = $problem['fix']['edits'];
                }
            }
            if (!$edits) {
                break;
            }
            $before = $code;
            // later places first, so the earlier ones stay where they are
            usort($edits, static fn ($a, $b) => $b[0][0] <=> $a[0][0]);
            $limit = PHP_INT_MAX;
            foreach ($edits as $group) {
                usort($group, static fn ($a, $b) => $b[0] <=> $a[0]);
                if ($group[0][1] > $limit) {
                    continue;
                }
                $code = self::apply($code, $group);
                $limit = end($group)[0];
                $count++;
            }
            if ($code === $before) {
                break;
            }
        }
        return ['code' => $code, 'count' => $count];
    }

    /** @param array[] $edits [start, end, text] */
    public static function apply(string $code, array $edits): string
    {
        usort($edits, static fn ($a, $b) => $b[0] <=> $a[0]);
        foreach ($edits as [$start, $end, $text]) {
            $code = substr_replace($code, $text, $start, $end - $start);
        }
        return $code;
    }

    private function add(string $level, string $key, array $params, int $start, int $end, ?array $edits = null, bool $safe = true): void
    {
        $before = substr($this->code, 0, $start);
        $line = substr_count($before, "\n") + 1;
        $newline = strrpos($before, "\n");
        $this->problems["$key:$start"] ??= [
            'level' => $level,
            'key' => $key,
            'params' => $params,
            'text' => I18n::t($key, ...array_map(strval(...), $params)),
            'line' => $line,
            'column' => mb_strlen($newline === false ? $before : substr($before, $newline + 1)) + 1,
            'length' => mb_strlen(substr($this->code, $start, $end - $start)),
            'start' => $start,
            'end' => $end,
            'fix' => $edits ? ['safe' => $safe, 'edits' => $edits] : null,
        ];
    }

    /** @return array[] */
    private function sorted(): array
    {
        $problems = array_values($this->problems);
        usort($problems, static fn ($a, $b) => [self::LEVELS[$a['level']], $a['start']] <=> [self::LEVELS[$b['level']], $b['start']]);
        return $problems;
    }

    /**
     * the place of a pattern, or of the piece in it that is meant
     *
     * @return array{int, int}
     */
    private function spot(Node $part, ?string $regex = null): array
    {
        $part = $this->filter->origin($part);
        foreach ($regex === null ? [] : $part->walk() as $node) {
            $node = $this->filter->origin($node);
            if ($node->isString() && preg_match($regex, substr($this->code, $node->innerStart, $node->innerEnd - $node->innerStart), $m, PREG_OFFSET_CAPTURE)) {
                return [$node->innerStart + $m[0][1], $node->innerStart + $m[0][1] + strlen($m[0][0])];
            }
        }
        return [$part->start, $part->end];
    }

    private function text(Node $node): string
    {
        $text = preg_replace(['~/\*.*?\*/~s', '/\s+/'], ['', ' '], $node->source($this->code));
        return mb_strlen($text) > 60 ? mb_substr($text, 0, 57) . '...' : $text;
    }

    private function syntaxKey(SyntaxError $error): string
    {
        if ($error->key !== 'error-unexpected') {
            return $error->key;
        }
        if ($error->token->type === 'id' && strtolower(rtrim(substr($this->code, max(0, $error->pos - 4), 4))) === 'not') {
            return 'error-not-sign';
        }
        $two = substr($this->code, max(0, $error->pos - 1), 2);
        if ($two === '&&' || $two === '||') {
            return 'error-double';
        }
        if ($error->token->is('punct', '(') && preg_match('/[\w)\]"\']\s*$/', substr($this->code, 0, $error->pos))) {
            return 'error-missing-operator';
        }
        return match ($error->token->type) {
            'id' => in_array(strtolower($error->token->value), ['and', 'or', 'xor'], true) ? 'error-word-sign' : 'error-missing-operator',
            'string', 'int', 'float' => 'error-missing-operator',
            'keyword' => $error->token->value === 'if' ? 'error-if-brackets' : (isset(Evaluator::KEYWORDS[$error->token->value]) ? 'error-keyword-between' : $error->key),
            'op' => in_array($error->token->value, ['<', '>', '<=', '>=', '==', '===', '!=', '!=='], true) ? 'error-compare-chain' : $error->key,
            default => $error->key,
        };
    }

    /**
     * unknown functions and variables, wrong number of arguments
     * @param array<string, true> $known own variables that are set by now
     * @return array<string, true>
     */
    private function names(Node $node, array $known): array
    {
        $set = function (string $name, Node $node) use (&$known): void {
            if (Catalog::reserved($name)) {
                $this->add('error', 'error-reserved', [$name], $node->start, $node->token->end);
            }
            $known[$name] = true;
        };

        if ($node->type === 'call') {
            $name = $node->op;
            $place = [$node->start, $node->token->end];
            if (strtolower($name) === 'not') {
                $this->add('error', 'error-not-sign', [], ...$place, edits: [[$node->start, $node->start + 3, '!']]);
            } elseif (!isset(Evaluator::ARGS[$name])) {
                $close = self::FUNCTIONS[strtolower($name)] ?? Catalog::closest(strtolower($name), array_keys(Evaluator::ARGS));
                $this->add('error', $close ? 'error-unknown-function-close' : 'error-unknown-function', [$name, $close ?? ''], ...$place, edits: $close ? [[...$place, $close]] : null);
            } else {
                [$least, $most] = Evaluator::ARGS[$name];
                $count = count($node->children);
                if ($count < $least) {
                    $this->add('error', 'error-few-arguments', [$name, $least, $count], ...$place);
                } elseif ($count > $most) {
                    $this->add('error', 'error-many-arguments', [$name, $most, $count], ...$place);
                }
            }
            if (in_array($name, ['set', 'set_var'], true) && $node->children) {
                foreach (array_slice($node->children, 1) as $child) {
                    $known = $this->names($child, $known);
                }
                if ($node->children[0]->isString()) {
                    $set(strtolower($node->children[0]->value()), $node);
                } else {
                    $this->add('error', 'error-set-name', [], $node->children[0]->start, $node->children[0]->end);
                }
                return $known;
            }
        }
        if ($node->isVar() && $node->type === 'atom') {
            $name = $node->name();
            if (!isset($known[$name]) && !Catalog::variable($name) && !Catalog::removed($name) && preg_match('/\b' . preg_quote($name, '/') . '\b/i', $this->saved)) {
                $this->add('hint', 'hint-unknown-variable', [$node->token->value], $node->innerStart, $node->innerEnd);
                $known[$name] = true;
            } elseif (!isset($known[$name]) && !Catalog::variable($name) && !Catalog::removed($name)) {
                // user-age was meant as one name
                $dash = preg_match('/\G([a-z_]+)-([a-z_]+)/i', $this->code, $m, 0, $node->innerStart) ? strtolower("$m[1]_$m[2]") : '';
                if ($dash !== '' && Catalog::variable($dash)) {
                    $this->add('error', 'error-unknown-variable-close', [$m[0], $dash], $node->innerStart, $node->innerStart + strlen($m[0]), [[$node->innerStart, $node->innerStart + strlen($m[0]), $dash]]);
                    $known += [strtolower($m[1]) => true, strtolower($m[2]) => true];
                    return $known;
                }
                // 7days
                $unit = preg_match('/^(\d+)([a-z]+?)s?$/', $name, $m) ? Repair::UNITS[$m[2]] ?? null : null;
                if ($unit) {
                    $this->add('error', 'error-unit', [substr($node->token->value, strlen($m[1]))], $node->innerStart, $node->innerEnd, [[$node->innerStart, $node->innerEnd, (string)((int)$m[1] * $unit)]]);
                    return $known;
                }
                $quoted = $this->unquoted($node);
                if ($quoted) {
                    $this->add('error', 'error-unquoted', [$node->token->value], $node->innerStart, $node->innerEnd, [[$node->innerStart, $node->innerEnd, Tokenizer::quote($node->token->value)]]);
                    return $known;
                }
                $close = self::VARIABLES[$name] ?? Catalog::closest($name, [...array_keys(Catalog::variables()), ...array_keys($known), 'true', 'false', 'null']);
                $this->add('error', $close ? 'error-unknown-variable-close' : 'error-unknown-variable', [$node->token->value, $close ?? ''], $node->innerStart, $node->innerEnd, $close ? [[$node->innerStart, $node->innerEnd, $close]] : null);
                $known[$name] = true;
            }
            return $known;
        }
        if ($node->type === 'if') {
            $known = $this->names($node->children[0], $known);
            $then = $this->names($node->children[1], $known);
            return $then + ($node->children[2] ? $this->names($node->children[2], $known) : []);
        }
        foreach ($node->children as $child) {
            $known = $child ? $this->names($child, $known) : $known;
        }
        if ($node->type === 'assign') {
            $set($node->name(), $node);
        } elseif (in_array($node->type, ['assignindex', 'append'], true) && !isset($known[$node->name()])) {
            $this->add('error', 'error-unknown-variable', [$node->token->value, ''], $node->start, $node->token->end);
        }
        return $known;
    }

    /** action == edit, where "edit" was meant */
    private function unquoted(Node $node): bool
    {
        $word = $node->name();
        if (in_array($word, Catalog::ACTIONS, true) || in_array($word, ['autoconfirmed', 'extendedconfirmed', 'sysop', 'bot', 'rollbacker', 'bureaucrat', 'temp', 'named'], true)) {
            return true;
        }
        $before = rtrim(substr($this->code, max(0, $node->start - 20), min(20, $node->start)));
        return preg_match('/\b(?:contains|rlike|irlike|like|regex)$/', $before) && !str_contains($word, '_') && !Catalog::closest($word, array_keys(Catalog::variables()));
    }

    private function unused(): void
    {
        $used = [];
        foreach ($this->filter->nodes() as $node) {
            if ($node->type === 'atom' && $node->isVar()) {
                $used[$node->name()] = true;
            }
        }
        foreach ($this->filter->assigned as $name => $places) {
            if (!isset($used[$name]) && count($this->filter->root->children) > 1 && $this->filter->root->type === 'statements') {
                $this->add('hint', 'hint-unused', [$name], $places[0]->start, $places[0]->end);
            }
        }
    }

    private function variable(Node $node): void
    {
        if ($node->type !== 'atom' || !$node->isVar()) {
            return;
        }
        $name = $node->name();
        $place = [$node->innerStart, $node->innerEnd];
        if (Catalog::removed($name)) {
            $this->add('error', 'error-removed-variable', [$name], ...$place);
        } elseif (isset(Catalog::deprecated()[$name])) {
            $new = Catalog::deprecated()[$name];
            $this->add('warning', 'warning-deprecated', [$name, $new], ...$place, edits: [[...$place, $new]]);
        } elseif (Catalog::variable($name)['protected'] ?? false) {
            $this->add('hint', 'hint-protected', [$name], ...$place);
        }
    }

    /** variables the chosen action doesn't have, and sizes checked without an action */
    private function actions(): void
    {
        foreach ($this->filter->nodes() as $node) {
            if (!in_array($node->type, ['compare', 'keyword', 'call'], true)) {
                continue;
            }
            foreach ($node->children as $i => $child) {
                $value = $child->isVar('action') ? $node->children[1 - min($i, 1)] ?? null : null;
                if ($value?->isString() && in_array($node->op, ['=', '==', '===', '!=', '!=='], true) && !in_array($value->value(), Catalog::ACTIONS, true) && !preg_match(self::BOARDS, $value->value())) {
                    $close = Catalog::closest($value->value(), Catalog::ACTIONS);
                    $this->add('warning', 'warning-unknown-action', [$value->value(), implode(', ', Catalog::ACTIONS)], $value->start, $value->end, $close ? [[$value->start, $value->end, "\"$close\""]] : null, false);
                }
            }
        }
        $actions = $this->filter->actions();
        if ($actions !== null) {
            // a variable alone in a row is there to show up in the log
            $shown = [];
            foreach ($this->filter->nodes() as $node) {
                foreach ($node->type === 'statements' ? $node->children : [] as $child) {
                    $shown[spl_object_id($child)] = true;
                }
            }
            foreach ($this->filter->variables() as $name => $nodes) {
                $nodes = array_values(array_filter($nodes, static fn ($node) => !isset($shown[spl_object_id($node)])));
                if (!$nodes) {
                    continue;
                }
                $has = Catalog::variable($name)['actions'];
                if ($actions && $has && !array_intersect($has, $actions)) {
                    $this->add('warning', 'warning-wrong-action', [$name, implode(', ', $actions), implode(', ', $has)], $nodes[0]->innerStart, $nodes[0]->innerEnd);
                }
            }
            return;
        }

        $risky = null;
        foreach ($this->filter->required() as $node) {
            // a check like page_namespace == 0 already keeps new accounts and moves out
            $page = array_filter(array_keys($this->filter->variables($node)), static fn ($name) => Catalog::variable($name)['group'] === 'page');
            if ($page && (in_array($node->type, ['keyword', 'call'], true) || in_array($node->op, ['=', '==', '==='], true))) {
                return;
            }
            $edits = array_filter(array_keys($this->filter->variables($node)), static fn ($name) => in_array('edit', Catalog::variable($name)['actions'], true) && !in_array('delete', Catalog::variable($name)['actions'], true));
            if (!$edits) {
                continue;
            }
            [$left, $right] = $node->children + [null, null];
            if ($node->type === 'compare' && ($left->isVar() && in_array($node->op, ['<', '<='], true) && $right->isNumber() || $right->isVar() && in_array($node->op, ['>', '>='], true) && $left->isNumber())) {
                $risky ??= $node;
            } elseif ($node->type !== 'not' && $node->type !== 'logic') {
                // something else already needs an edit
                return;
            }
        }
        if ($risky) {
            $first = $this->filter->condition();
            $or = $first->type === 'logic' && $first->op !== '&' && !$first->brackets;
            $edits = $or
                ? [[$first->start, $first->start, 'action == "edit" & ('], [$first->end, $first->end, ')']]
                : [[$first->start, $first->start, "action == \"edit\" &\n"]];
            $this->add('warning', 'warning-no-action', [$this->text($risky)], $risky->start, $risky->end, $edits, false);
        }
    }

    /** a | b & c runs from left to right, most people expect & to go first */
    private function mixedLogic(Node $node): void
    {
        if ($node->type !== 'logic') {
            return;
        }
        $left = $node->children[0];
        if ($left->type === 'logic' && !$left->brackets && $left->op !== $node->op && $node->op === '&') {
            $this->add('warning', 'warning-mixed-logic', [$this->text($left)], $left->start, $node->children[1]->end, [[$left->start, $left->start, '('], [$left->end, $left->end, ')']]);
        }
    }

    /** ! and "in" go before == and + */
    private function order(Node $node): void
    {
        [$left, $right] = $node->children + [null, null];
        // !page_namespace % 2 == 1
        while ($node->type === 'compare' && in_array($left->type, ['mul', 'sum', 'pow'], true) && !$left->brackets) {
            $left = $left->children[0];
        }
        if ($node->type === 'compare' && $left->type === 'not' && !$left->brackets && !($right->token?->type === 'keyword')) {
            $inside = $left->children[0];
            $this->add('warning', 'warning-not-first', [$this->text($left)], $left->start, $node->innerEnd, [[$inside->start, $inside->start, '('], [$right->end, $right->end, ')']], false);
        }
        $text = $right && $node->type === 'sum' && ($this->filter->type($right) === 'string' || $this->filter->constant($right)?->type === 'string');
        if ($text && $node->op === '+' && $left->type === 'keyword' && !$left->brackets) {
            $value = $left->children[1];
            $this->add('warning', 'warning-plus-after-search', [$left->op, $this->text($right)], $value->start, $right->end, [[$value->start, $value->start, '('], [$right->end, $right->end, ')']], false);
        }
    }

    /** 1 in [10, 11] is true, because lists become text */
    private function listSearch(Node $node): void
    {
        if ($node->type !== 'keyword' || !in_array($node->op, ['in', 'contains'], true)) {
            return;
        }
        [$needle, $list] = $node->op === 'in' ? $node->children : array_reverse($node->children);
        if ($list->type !== 'array' || !$list->children || $needle->isLiteral()) {
            return;
        }
        $type = $this->filter->type($needle);
        $types = array_unique(array_map($this->filter->type(...), $list->children));
        // no kind of user is a part of another one
        if ($type === 'array' || $needle->isVar('user_type')) {
            return;
        }
        if ($type === 'int') {
            // in [2, 3] is safe, nothing shorter fits in there
            $numbers = array_map(static fn ($item) => $item->isLiteral() ? (string)$item->value() : null, $list->children);
            $parts = [];
            foreach ($numbers as $number) {
                for ($at = 0; $at < strlen($number ?? ''); $at++) {
                    for ($length = 1; $length <= strlen($number) - $at; $length++) {
                        $parts[] = substr($number, $at, $length);
                    }
                }
            }
            if (!in_array(null, $numbers, true) && !array_diff($parts, $numbers)) {
                return;
            }
        }
        $same = $types === [$type];
        $items = implode(', ', array_map(fn ($item) => $item->source($this->code), $list->children));
        $edit = [[$node->innerStart, $node->innerEnd, 'equals_to_any(' . $needle->source($this->code) . ", $items)"]];
        $this->add('warning', $type === 'int' ? 'warning-number-in-list' : 'warning-text-in-list', [$this->text($needle)], $node->start, $node->end, $same ? $edit : null, false);
    }

    /** a list is never equal to a text, and === needs the same type */
    private function listCompare(Node $node): void
    {
        $strict = $node->type === 'compare' && in_array($node->op, ['===', '!=='], true);
        if ($node->type === 'compare' && in_array($node->op, ['=', '==', '!=', '===', '!=='], true)) {
            foreach ([[0, 1], [1, 0]] as [$a, $b]) {
                [$list, $value] = [$node->children[$a], $node->children[$b]];
                // m := get_matches(...) and then m == "x" without the [0]
                $from = $list->isVar() ? $this->filter->assigned[$list->name()] ?? [] : [];
                $matches = $from && array_filter($from, static fn ($set) => $set->type !== 'assign' || $set->children[0]->type !== 'call' || $set->children[0]->op !== 'get_matches') === [];
                $matches = $matches || $list->type === 'call' && $list->op === 'get_matches';
                if ($matches && $this->filter->type($value) === 'string') {
                    $this->add('warning', 'warning-matches-list', [$this->text($list)], $list->start, $list->end, [[$list->innerStart, $list->innerEnd, $list->source($this->code) . '[0]']], false);
                    return;
                }
                if ($this->filter->type($list) === 'array' && $list->isVar() && $value->isString()) {
                    $not = in_array($node->op, ['!=', '!=='], true) ? '!' : '';
                    if ($value->value() === '') {
                        $empty = $list->source($this->code) . ($not ? ' != []' : ' == []');
                        $this->add('warning', 'warning-list-empty', [$list->name()], $node->start, $node->end, [[$node->innerStart, $node->innerEnd, $empty]], false);
                        return;
                    }
                    $this->add('warning', 'warning-list-equals', [$list->name()], $node->start, $node->end, [[$node->innerStart, $node->innerEnd, $not . '(' . $value->source($this->code) . ' in ' . $list->source($this->code) . ')']], false);
                    return;
                }
            }
        }
        if ($strict || $node->type === 'call' && $node->op === 'equals_to_any' && $node->children) {
            $type = $this->filter->type($node->children[0]);
            foreach (array_slice($node->children, 1) as $other) {
                $second = $this->filter->type($other);
                if ($type !== '' && $second !== '' && $second !== 'null' && $type !== 'null' && $type !== $second && !$node->children[0]->isLiteral()) {
                    $number = $type === 'int' && $other->isString() && ctype_digit($other->value());
                    $text = $type === 'string' && $other->isNumber();
                    $edit = $number ? $other->value() : ($text ? '"' . $other->value() . '"' : null);
                    $this->add('warning', 'warning-other-type', [$this->text($node->children[0]), I18n::t("type-$type"), $this->text($other), I18n::t("type-$second")], $other->start, $other->end, $edit === null ? null : [[$other->start, $other->end, $edit]], false);
                }
            }
        }
    }

    /** what rmwhitespace and rmspecials leave of a text */
    private function without(string $call, string $value): string
    {
        return (new Evaluator(['x' => $value]))->run((new Filter("$call(x)"))->root)->string();
    }

    /** ccnorm() gives capitals, so searching it for small letters finds nothing */
    private function neverSame(Node $node): void
    {
        $words = [];
        $regex = false;
        $like = $node->type === 'keyword' && in_array($node->op, ['like', 'matches'], true);
        if ($node->type === 'compare' && in_array($node->op, ['=', '==', '===', '!=', '!=='], true)) {
            [$left, $right] = $node->children;
            [$text, $words] = $left->type === 'call' ? [$left, [$right]] : [$right, [$left]];
        } elseif ($node->type === 'keyword' && in_array($node->op, ['contains', 'in'], true)) {
            // lcase(user_name) in "Some Names" looks for the name, so only this way round
            [$text, $words] = $node->op === 'in' ? [$node->children[1], [$node->children[0]]] : [$node->children[0], [$node->children[1]]];
        } elseif ($like) {
            [$text, $words] = [$node->children[0], [$node->children[1]]];
        } elseif ($node->type === 'keyword' && in_array($node->op, ['rlike', 'regex'], true)) {
            [$text, $words] = [$node->children[0], [$node->children[1]]];
            $regex = true;
        } elseif ($node->type === 'call' && in_array($node->op, ['contains_any', 'contains_all', 'equals_to_any'], true) && count($node->children) > 1) {
            [$text, $words] = [$node->children[0], array_slice($node->children, 1)];
        } elseif ($node->type === 'call' && $node->op === 'rcount' && count($node->children) === 2) {
            [$text, $words] = [$node->children[1], [$node->children[0]]];
            $regex = true;
        }
        if (!$words || $text->type !== 'call' || !in_array($text->op, self::NORMALIZED, true)) {
            return;
        }
        $change = match ($text->op) {
            'ccnorm' => Evaluator::ccnorm(...),
            'norm' => Evaluator::norm(...),
            'lcase' => mb_strtolower(...),
            'rmwhitespace', 'rmspecials' => fn (string $value): string => $this->without($text->op, $value),
            'ucase' => mb_strtoupper(...),
        };
        foreach ($words as $word) {
            $value = $regex ? $this->filter->constant($word)?->string() : ($word->isString() ? $word->value() : null);
            if ($value === null) {
                continue;
            }
            if ($regex && in_array($text->op, ['rmwhitespace', 'rmspecials'], true)) {
                continue;
            }
            if ($regex) {
                // only look at plain letters, a set like [a-zA-Z] or \w is fine
                $letters = preg_replace('/\\\\\\\\|\[(?:\\\\.|[^\]])*\]|\\\\(?:[pPxgkQ](?:\{[^}]*\})?|.)|\(\?[^:=!]*[:=!)]|\[:\w+:\]/u', '', $value);
                // (A|a) and [Aa] are fine
                $letters = preg_replace_callback('/\(([^()|]+)\|([^()|]+)\)/u', static fn ($m) => mb_strtolower($m[1]) === mb_strtolower($m[2]) ? '' : $m[0], $letters);
                if (!str_contains($value, '(?i') && ($text->op === 'lcase' ? preg_match('/\p{Lu}/u', $letters) : preg_match('/\p{Ll}/u', $letters))) {
                    $edit = $word->isString() && Regex::plain($value) && $change($value) !== '' ? [[$word->innerStart, $word->innerEnd, Tokenizer::quote($change($value))]] : null;
                    $this->add('warning', $text->op === 'lcase' ? 'warning-regex-capitals' : 'warning-regex-small', [$text->op], ...$this->spot($word), edits: $edit, safe: false);
                }
            } elseif ($change($like ? preg_replace('/\[[^\]]*\]|[*?]/', '', $value) : $value) !== ($like ? preg_replace('/\[[^\]]*\]|[*?]/', '', $value) : $value) && $change($value) !== '') {
                $this->add('warning', 'warning-never-same', [$this->text($word), $text->op, $change($value)], $word->start, $word->end, [[$word->innerStart, $word->innerEnd, Tokenizer::quote($change($value))]], false);
            }
        }
    }

    /** user_age == 0 | user_age < 86400, the other part finds temporary accounts too */
    private function covered(Node $node): bool
    {
        foreach ($this->filter->nodes() as $list) {
            $parts = $list->type === 'logic' && $list->op === '|' ? $list->chain() : [];
            if (!in_array($node, $parts, true)) {
                continue;
            }
            foreach ($parts as $part) {
                if ($part->type === 'compare' && in_array($part->op, ['<', '<='], true) && $part->children[0]->isVar() && in_array($part->children[0]->name(), ['user_age', 'user_editcount'], true)
                    || $part->type === 'not' && preg_match('/^\W*(?:["\'](?:auto)?confirmed["\']\s+in\s+user_(?:groups|rights)|user_(?:groups|rights)\s+contains\s+["\'](?:auto)?confirmed["\'])\W*$/i', $this->text($part))
                ) {
                    return true;
                }
            }
        }
        return false;
    }

    /** what changed with temporary accounts */
    private function accounts(Node $node): void
    {
        // who asks for the kind of user or writes about the new variable knows it already
        $known = isset($this->filter->variables()['user_type']) || stripos($this->code, 'user_unnamed_ip') !== false;
        [$left, $right] = $node->children + [null, null];
        if ($node->type === 'call' && in_array($node->op, ['ip_in_range', 'ip_in_ranges'], true) && $left?->isVar('user_name') && !$known) {
            $this->add('warning', 'warning-ip-name', [], $left->start, $left->end, [[$left->innerStart, $left->innerEnd, 'user_unnamed_ip']], false);
        }
        if ($node->type === 'compare' && $left->isVar('user_name') && $right->isString() && filter_var($right->value(), FILTER_VALIDATE_IP) && !$known) {
            $this->add('warning', 'warning-ip-name', [], $left->start, $left->end, [[$left->innerStart, $left->innerEnd, 'user_unnamed_ip']], false);
        }
        if ($node->type === 'compare' && in_array($node->op, ['=', '==', '==='], true)) {
            $zero = $left->isVar('user_age') && $right->value() === 0 || $right->isVar('user_age') && $left->value() === 0;
            $null = $left->isVar('user_editcount') && $right->token?->value === 'null' || $right->isVar('user_editcount') && $left->token?->value === 'null';
            if (($zero || $null) && !isset($this->filter->variables()['user_type']) && !$this->covered($node)) {
                $this->add('warning', 'warning-logged-out', [$this->text($node)], $node->start, $node->end, [[$node->innerStart, $node->innerEnd, 'equals_to_any(user_type, "ip", "temp")']], false);
            }
        }
        if ($node->type === 'keyword' && in_array($node->op, ['rlike', 'irlike', 'regex'], true) && $left->isVar('user_name') && !$known) {
            $regex = $this->filter->constant($right)?->string() ?? '';
            if (preg_match('/\\\\d(?:\+|\{1,3\})\\\\\.|^\^?\d{1,3}\\\\\.\d/', $regex)) {
                $this->add('warning', 'warning-ip-name', [], $left->start, $left->end, [[$left->innerStart, $left->innerEnd, 'user_unnamed_ip']], false);
            }
        }
    }

    private function calls(Node $node): void
    {
        if ($node->type !== 'call') {
            return;
        }
        // length(added_lines) > 500 is about 500 lines, not 500 characters
        $list = $node->children[0] ?? null;
        if (in_array($node->op, ['length', 'strlen'], true) && $list?->isVar() && str_contains($list->name(), '_lines') && $this->bigNumberNear($node)) {
            $this->add('warning', 'warning-length-lines', [$list->name()], $node->start, $node->end, [[$list->innerStart, $list->innerEnd, 'string(' . $list->name() . ')']], false);
        }
        if (count($node->children) === 1 && (in_array($node->op, ['rcount', 'ircount'], true) || $node->op === 'count' && $this->filter->type($list) === 'string')) {
            $this->add('warning', 'warning-count-one', [$node->op], $node->start, $node->end);
        }
        if (in_array($node->op, ['ip_in_range', 'ip_in_ranges'], true)) {
            foreach (array_slice($node->children, 1) as $range) {
                if ($range->isString() && !Ip::range($range->value())) {
                    $this->add('error', 'error-ip-range', [$range->value()], $range->start, $range->end);
                }
            }
        }
    }

    private function bigNumberNear(Node $call): bool
    {
        foreach ($this->filter->nodes() as $node) {
            if ($node->type === 'compare' && in_array($call, $node->children, true)) {
                foreach ($node->children as $other) {
                    if ($other->isNumber() && abs($other->value()) >= 50) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    private function regex(Node $node): void
    {
        $which = match (true) {
            $node->type === 'keyword' && in_array($node->op, ['rlike', 'irlike', 'regex'], true) => 1,
            $node->type === 'call' && in_array($node->op, ['rcount', 'ircount', 'get_matches'], true) && count($node->children) === 2 => 0,
            $node->type === 'call' && $node->op === 'str_replace_regexp' && count($node->children) === 3 => 1,
            default => null,
        };
        if ($which === null) {
            return;
        }
        $part = $node->children[$which];
        $regex = $this->filter->constant($part)?->string();
        if ($regex === null) {
            return;
        }
        $place = $this->spot($part);
        $problem = Regex::problem($regex);
        if ($problem) {
            $set = '/\[(?:\\\\.|[^\]\\\\])*?(\\\\[ABCGKRXzZ])/u';
            if (str_contains($problem['message'], 'invalid in character class') && preg_match($set, $regex, $m)) {
                $this->add('error', 'error-regex-set', [$m[1]], ...$this->spot($part, $set));
                return;
            }
            $sign = match (true) {
                str_contains($problem['message'], 'parenthes') => '\\(',
                str_contains($problem['message'], 'character class') => '\\[',
                str_contains($problem['message'], 'quantifier') => '\\*',
                default => null,
            };
            $this->add('error', $sign ? 'error-bad-regex-sign' : 'error-bad-regex', [$problem['message'], $sign ?? ''], ...$place);
            return;
        }
        if ($node->type === 'keyword' && Regex::always($regex)) {
            $this->add('warning', 'warning-regex-empty', [], ...$place);
            return;
        }
        $reader = new Regex();
        $parts = $reader->parse($regex);
        if ($reader->slow($parts) || $reader->crowded($parts)) {
            $this->add('warning', 'warning-regex-slow', [], ...$place);
        }
        $dot = '/(?<![\\\\\]*+?)])\.(?:com|org|net|info|ru|cn|io|co|xyz|in|top|site)\b/';
        if (preg_match($dot, $regex)) {
            $this->add('hint', 'hint-regex-dot', [], ...$this->spot($part, $dot));
        }
        if (preg_match('/^(?:\.\*\??)[^|]+$|^[^|]*[^|\\\\]\.\*\??$/', $regex) && $node->type === 'keyword') {
            $this->add('hint', 'hint-regex-around', [], ...$place);
        }
        if ($node->op === 'rlike' && $part->isString() && Regex::plain($regex)) {
            $text = $node->children[0]->source($this->code);
            $this->add('hint', 'hint-regex-plain', [], $node->start, $node->end, [[$node->innerStart, $node->innerEnd, "$text contains " . $part->source($this->code)]]);
        }
    }

    /** !(count(a) == count(b)) also throws out edits that have none of both */
    private function zeros(): void
    {
        $counts = static fn (Node $node) => $node->type === 'call' && in_array($node->op, ['count', 'rcount', 'ircount'], true);
        foreach ($this->filter->nodes() as $node) {
            if ($node->type !== 'not') {
                continue;
            }
            $inside = $node->children[0];
            $list = $inside->type === 'logic' && $inside->op === '|';
            $signs = ['=', '==', '==='];
            foreach ($list ? $inside->chain() : [$inside] as $part) {
                if ($part->type === 'compare' && in_array($part->op, $signs, true) && $counts($part->children[0]) && $counts($part->children[1])) {
                    $this->add('hint', 'hint-both-zero', [], $part->start, $part->end);
                }
            }
        }
    }

    private function repeated(): void
    {
        foreach ($this->filter->chains() as $node) {
            $seen = [];
            foreach ($node->chain() as $part) {
                $shape = $part->shape();
                if (isset($seen[$shape])) {
                    $this->add('hint', 'hint-repeated', [$this->text($part)], $part->start, $part->end);
                }
                $seen[$shape] = true;
            }
        }
    }

    /** nothing light stands in front of the heavy variable */
    private function heavyFirst(): void
    {
        $required = $this->filter->required();
        $first = $required[0] ?? null;
        if (!$first || $this->filter->cost($first) < Catalog::HEAVY) {
            return;
        }
        // (a | b) and "if a then b" start with a
        $start = $first;
        while (in_array($start->type, ['logic', 'not', 'if'], true)) {
            $start = $start->children[0];
        }
        if ($this->filter->cost($start) < Catalog::HEAVY) {
            return;
        }
        foreach ($this->filter->variables($start) as $name => $nodes) {
            if (Catalog::variable($name)['cost'] < Catalog::HEAVY) {
                continue;
            }
            $light = str_ends_with($name, '_pst') && Catalog::variable(substr($name, 0, -4)) ? substr($name, 0, -4)
                : ['added_links' => 'added_lines', 'removed_links' => 'removed_lines', 'new_links' => 'new_wikitext', 'old_links' => 'old_wikitext', 'new_text' => 'added_lines', 'new_pst' => 'new_wikitext'][$name] ?? null;
            $this->add('hint', $light ? 'hint-heavy-instead' : 'hint-heavy-first', [$name, $light ?? ''], $nodes[0]->innerStart, $nodes[0]->innerEnd);
        }
    }
}
