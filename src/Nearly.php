<?php

namespace Ruleforge;

/** Checks that work, but give a slightly different answer than they look like. */
class Nearly
{
    /** user groups on wikimedia wikis that are not a part of any right */
    private const GROUPS = [
        'accountcreator', 'autoeditor', 'autoextendedconfirmed', 'autopatrolled', 'autoreviewed', 'autoreviewer', 'botadmin', 'bureaucrat', 'curator', 'electionadmin', 'eliminator', 'engineer',
        'eventcoordinator', 'event-organizer', 'extendedmover', 'filemover', 'flood', 'founder', 'functioneer', 'image-reviewer', 'interface-admin', 'interface-editor', 'massmessage-sender', 'pagemover',
        'patroller', 'propertycreator', 'researcher', 'reviewer', 'rollbacker', 'steward', 'sysop', 'temporary-account-viewer', 'translationadmin', 'transwiki', 'uploader',
    ];
    /** the other ones, a right has the same word in it */
    private const MORE = ['autoconfirmed', 'extendedconfirmed', 'confirmed', 'bot', 'user', 'editor', 'autoreview', 'checkuser', 'suppress', 'import', 'ipblock-exempt', 'templateeditor', 'trusted', 'named', 'temp', 'abusefilter', 'abusefilter-helper', 'noratelimit', 'mover'];
    /** rights that are not a part of any group */
    private const RIGHTS = [
        'abusefilter-modify', 'abusefilter-view', 'abusefilter-view-private', 'apihighlimits', 'applychangetags', 'autoreviewrestore', 'changetags', 'createaccount', 'createpage', 'createtalk', 'delete',
        'deletedhistory', 'deletedtext', 'editcontentmodel', 'editinterface', 'editprotected', 'editsemiprotected', 'editextendedsemiprotected', 'hideuser', 'managechangetags', 'markbotedits', 'mergehistory',
        'move-rootuserpages', 'move-subpages', 'movefile', 'nuke', 'override-antispoof', 'pagetranslation', 'protect', 'reupload', 'sboverride', 'skipcaptcha', 'stablesettings', 'tboverride', 'translate',
        'undelete', 'userrights', 'validate',
    ];
    private const GLOBAL = [
        'steward', 'staff', 'sysadmin', 'ombuds', 'founder', 'global-sysop', 'global-rollbacker', 'global-bot', 'global-interface-editor', 'global-temporary-account-viewer', 'abusefilter-helper',
        'abusefilter-maintainer', 'vrt-permissions', 'captcha-exempt', 'new-wikis-importer',
    ];
    /** which side of an edit a variable is about */
    private const SIDES = [
        'added_lines' => 'new', 'added_lines_pst' => 'new', 'new_wikitext' => 'new', 'new_pst' => 'new', 'added_links' => 'new',
        'removed_lines' => 'old', 'old_wikitext' => 'old', 'removed_links' => 'old',
    ];
    private const SET = '\[\^?\]?(?:\\\\.|\[:\w+:\]|[^\]\\\\])*\]';

    /** @var array[] [level, key, params, node, edits, safe] */
    private array $found = [];

    /** @param ?array $setup from Wiki::setup(), when the wiki is known */
    private function __construct(private readonly Filter $filter, private readonly ?array $setup)
    {
    }

    /** @return array[] */
    public static function find(Filter $filter, ?array $setup = null): array
    {
        $nearly = new self($filter, $setup);
        foreach ($filter->nodes() as $node) {
            $nearly->compare($node);
            $nearly->names($node);
            $nearly->pattern($node);
            $nearly->sides($node);
        }
        foreach ($filter->chains() as $node) {
            $nearly->alone($node);
        }
        $nearly->backslash();
        return $nearly->found;
    }

    private function add(string $level, string $key, array $params, Node $node, ?array $edits = null): void
    {
        $this->found[] = [$level, $key, $params, $node, $edits, false];
    }

    private function text(Node $node): string
    {
        return $node->source($this->filter->code);
    }

    private static function name(Node $node): string
    {
        return $node->isVar() ? Catalog::deprecated()[$node->name()] ?? $node->name() : '';
    }

    private function compare(Node $node): void
    {
        if ($node->type !== 'compare') {
            return;
        }
        [$left, $right] = $node->children;
        // x = !0
        if ($right->type === 'not' && $right->children[0]->isNumber() && in_array($node->op, ['=', '=='], true)) {
            $value = $this->text($right->children[0]);
            $this->add('warning', 'warning-not-value', [$this->text($right), "!= $value"], $node, [[$node->innerStart, $node->innerEnd, $this->text($left) . " != $value"]]);
        }
        if (!in_array($node->op, ['<', '>', '<=', '>='], true)) {
            return;
        }
        if ($left->shape() === $right->shape()) {
            $this->add('warning', 'warning-same-sides', [$this->text($left)], $node);
        }
        // removed_lines > 50, but added_links > 0 is fine
        foreach ([[$left, $right], [$right, $left]] as [$text, $number]) {
            $type = $this->filter->type($text);
            if (($type === 'array' || $type === 'string' && self::name($text) !== 'timestamp') && $text->isVar() && $number->isNumber() && $number->value() > 0) {
                // the length of a list is its number of lines
                $length = $type === 'array' ? 'length(string(' . $this->text($text) . '))' : 'length(' . $this->text($text) . ')';
                $this->add('warning', 'warning-text-number', [$this->text($text), $length], $node, [[$text->start, $text->end, $length]]);
            }
        }
        if (preg_match('/_(?:size|id|age|editcount)$/', self::name($left)) && $right->isNumber() && $right->value() === 0 && in_array($node->op, ['>=', '<'], true)) {
            $edit = $node->op === '<' ? null : [[$node->innerStart, $node->innerEnd, $this->text($left) . ' > 0']];
            $this->add('warning', $node->op === '<' ? 'warning-below-zero' : 'warning-from-zero', [$this->text($left)], $node, $edit);
        }
    }

    /** page_namespace == 0 | page_namespace | page_namespace == 10 */
    private function alone(Node $node): void
    {
        $parts = $node->chain();
        foreach ($parts as $part) {
            $name = self::name($part);
            if ($node->op !== '|' || (Catalog::variable($name)['type'] ?? '') !== 'int') {
                continue;
            }
            foreach ($parts as $other) {
                if ($other->type === 'compare' && self::name($other->children[0]) === $name && $other->children[1]->isNumber()) {
                    $this->add('warning', 'warning-number-alone', [$this->text($part)], $part);
                    break;
                }
            }
        }
    }

    /** groups, rights and namespaces that don't exist */
    private function names(Node $node): void
    {
        $words = $node->children;
        if (in_array($node->type, ['compare', 'keyword'], true) && count($words) === 2) {
            $about = $node->op === 'in' ? array_pop($words) : array_shift($words);
        } elseif ($node->type === 'call' && in_array($node->op, ['contains_any', 'contains_all', 'equals_to_any'], true)) {
            $about = array_shift($words);
        }
        $name = isset($about) ? self::name($about) : '';
        if (str_ends_with($name, 'namespace') && $this->setup) {
            $words = array_merge(...array_map(static fn ($word) => $word->type === 'array' ? $word->children : [$word], $words));
            foreach ($words as $word) {
                $number = $word->isLiteral() && is_numeric($word->value()) ? (int)$word->value() : 0;
                if ($number > 0 && !in_array($number, $this->setup['namespaces'], true)) {
                    $this->add('hint', 'hint-no-namespace', [$number, $this->setup['host']], $word);
                }
            }
            // page_namespace in [2, 3]
        } elseif ($this->setup && $node->op === 'in' && $words[0]->isVar() && str_ends_with(self::name($words[0]), 'namespace') && $about->type === 'array') {
            foreach ($about->children as $word) {
                if ($word->isNumber() && $word->value() > 0 && !in_array($word->value(), $this->setup['namespaces'], true)) {
                    $this->add('hint', 'hint-no-namespace', [$word->value(), $this->setup['host']], $word);
                }
            }
        }
        $exact = in_array($node->op, ['in', 'contains', 'contains_any', 'contains_all'], true);
        if (!$exact || !in_array($name, ['user_groups', 'user_rights', 'global_user_groups'], true)) {
            return;
        }
        foreach ($words as $word) {
            $value = $word->isString() ? $word->value() : '';
            if (!preg_match('/^[\w -]+$/', $value)) {
                continue;
            }
            $change = count($words) === 1 ? [[$about->start, $about->end, $name === 'user_rights' ? 'user_groups' : 'user_rights']] : null;
            $close = $name === 'user_rights' ? null : self::close($value, $name);
            if ($name === 'user_rights' && in_array($value, self::GROUPS, true)) {
                $this->add('warning', 'warning-group-right', [$value], $word, $change);
            } elseif ($name === 'user_groups' && in_array($value, self::RIGHTS, true)) {
                $this->add('warning', 'warning-right-group', [$value], $word, $change);
            } elseif ($close !== null) {
                $this->add('warning', 'warning-group-typo', [$value, $close], $word, [[$word->start, $word->end, Tokenizer::quote($close)]]);
            } elseif ($name === 'user_groups' && $this->setup && $value === strtolower($value) && !in_array($value, ['admin', 'admins', 'administrator', 'administrators'], true)
                && !array_filter($this->setup['groups'], static fn ($group) => str_contains($group, $value))
            ) {
                $this->add('hint', 'hint-no-group', [$value, $this->setup['host']], $word);
            }
        }
    }

    /** the group that was most likely meant */
    private static function close(string $value, string $name): ?string
    {
        $global = $name === 'global_user_groups';
        $known = $global ? self::GLOBAL : [...self::GROUPS, ...self::MORE];
        $small = strtr(strtolower($value), ' _', '--');
        foreach ($known as $group) {
            // "patrol" is in patroller
            if (str_contains($group, $value)) {
                return null;
            }
        }
        foreach ($known as $group) {
            if ($small === $group || rtrim($small, 's') === $group) {
                // capitals in local groups have a tip already
                return $global || $value === strtolower($value) ? $group : null;
            }
        }
        foreach ($global || $value !== strtolower($value) || strlen($value) < 6 ? [] : $known as $group) {
            if (strlen($group) > 5 && levenshtein($value, $group) <= (strlen($value) > 9 ? 2 : 1)) {
                return $group;
            }
        }
        return null;
    }

    /** the whole pattern, with x for what isn't known before an edit */
    private function guess(Node $node, int $depth = 0): string
    {
        $node = $this->filter->origin($node);
        if ($node->isString()) {
            return $node->value();
        }
        return $node->type === 'sum' && $node->op === '+' && $depth < 200 ? $this->guess($node->children[0], $depth + 1) . $this->guess($node->children[1], $depth + 1) : 'x';
    }

    private function pattern(Node $node): void
    {
        $part = match (true) {
            $node->type === 'keyword' && in_array($node->op, ['rlike', 'irlike', 'regex'], true) => $node->children[1],
            $node->type === 'call' && in_array($node->op, ['rcount', 'ircount', 'get_matches'], true) && count($node->children) === 2 => $node->children[0],
            $node->type === 'call' && $node->op === 'str_replace_regexp' && count($node->children) === 3 => $node->children[1],
            default => null,
        };
        $regex = $part ? $this->guess($part) : '';
        if (!preg_match('/[?\]]/', $regex)) {
            return;
        }
        $part = $this->filter->origin($part);
        $edit = function (string $old, string $new) use ($part): ?array {
            $at = $part->isString() ? strpos($this->text($part), $old) : false;
            return $at === false ? null : [[$part->start + $at, $part->start + $at + strlen($old), $new]];
        };
        if (preg_match('/(?<![\p{L}\\\\])http\?(?=:)/iu', $regex, $m)) {
            $this->add('warning', 'warning-regex-http', [$m[0], substr($m[0], 0, 4) . 's?'], $part, $edit($m[0], substr($m[0], 0, 4) . 's?'));
        }
        // [a|b], [a-z|A-Z]
        $one = '(?:\w-\w|\w)';
        preg_match_all('/\\\\.(*SKIP)(*F)|' . self::SET . '/su', $regex, $sets);
        foreach ($sets[0] as $set) {
            if (preg_match("/^\\[\\^?$one(?:\\|$one)+\\]$/u", $set)) {
                $better = str_replace('|', '', $set);
                $this->add('hint', 'hint-regex-set-or', [$set, $better], $part, $edit($set, $better));
            } elseif (preg_match('/^\[\^?\([^\[\]]*\p{L}{3}[^\[\]]*\)\]$/u', $set)) {
                $this->add('warning', 'warning-regex-set-word', [$set], $part);
            }
        }
        // added [ku] description, the brackets were meant as text
        if (preg_match('/(?<=\p{L}{3} )\[\p{Ll}{2,12}\](?= \p{L}{3})/u', $regex, $m)) {
            $better = '\\[' . substr($m[0], 1, -1) . '\\]';
            $this->add('hint', 'hint-regex-set-text', [$m[0], $better], $part, $edit($m[0], $better));
        }
        // \[\[\s_]* without the [ at the start
        if (preg_match('/(?<!\\\\)\](?:[*+?]|\{\d)/', preg_replace(['/\\\\Q.*?\\\\E/s', '/\\\\./su', '/' . self::SET . '/su'], 'x', $regex)) && !preg_match('/\(\?[a-z]*x/', $regex)) {
            $this->add('warning', 'warning-regex-set-open', [], $part);
        }
    }

    /** rcount("\{\{a", added_lines) > rcount("\{\{b", removed_lines) */
    private function sides(Node $node): void
    {
        [$left, $right] = $node->children + [null, null];
        if ($node->type !== 'compare' || $left->type !== 'call' || $right->type !== 'call' || $left->op !== $right->op
            || !in_array($left->op, ['count', 'rcount', 'ircount'], true) || count($left->children) !== 2 || count($right->children) !== 2
        ) {
            return;
        }
        [$one, $two] = [$left->children[0], $right->children[0]];
        if (!$one->isString() || !$two->isString() || $one->value() === $two->value()) {
            return;
        }
        $places = array_unique([$this->side($left->children[1]), $this->side($right->children[1])]);
        similar_text($one->value(), $two->value(), $same);
        // <ref> and </ref> are different on purpose
        $slash = str_replace('/', '', $one->value()) === str_replace('/', '', $two->value());
        if (count($places) === 2 && !in_array('', $places, true) && $same > 85 && !$slash && strlen($one->value()) > 9) {
            $this->add('hint', 'hint-other-pattern', [$this->text($one), $this->text($two)], $two, [[$two->start, $two->end, $this->text($one)]]);
        }
    }

    private function side(Node $node): string
    {
        foreach ($node->walk() as $part) {
            if (isset(self::SIDES[self::name($part)])) {
                return self::SIDES[self::name($part)];
            }
        }
        return '';
    }

    /** added_lines rlike "\{\{\s*a" & !(removed_lines rlike "\{\{s*a") */
    private function backslash(): void
    {
        $seen = [];
        foreach ($this->filter->nodes() as $node) {
            if ($node->type === 'keyword' && in_array($node->op, ['rlike', 'irlike', 'regex'], true) && $node->children[1]->isString() && $this->side($node->children[0]) !== '') {
                $seen[$this->side($node->children[0])][$node->children[1]->value()] = $node->children[1];
            }
        }
        foreach ($seen['new'] ?? [] as $new => $first) {
            foreach ($seen['old'] ?? [] as $old => $second) {
                $new = (string)$new;
                $old = (string)$old;
                // "\*" and "*" are written for a reason, "\s" and "s" are not
                if ($new !== $old && str_replace('\\', '', $new) === str_replace('\\', '', $old) && preg_replace('/\\\\(?=[^\p{L}\p{N}])/u', '', $new) !== preg_replace('/\\\\(?=[^\p{L}\p{N}])/u', '', $old)) {
                    $this->add('hint', 'hint-other-pattern', [$this->text($first), $this->text($second)], $second);
                }
            }
        }
    }
}
