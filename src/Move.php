<?php

namespace Ruleforge;

/** Things to look at when a filter is copied to another wiki. */
class Move
{
    /** groups and namespaces that nearly every wiki has */
    private const GROUPS = ['*', 'user', 'temp', 'autoconfirmed', 'confirmed', 'bot', 'sysop', 'bureaucrat', 'interface-admin', 'checkuser', 'suppress', 'ipblock-exempt', 'import', 'transwiki', 'steward'];
    private const NAMESPACES = [-1, 0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 828, 829];

    /** what to look at in a global filter. @return string[] */
    public static function everywhere(string $code): array
    {
        $notes = [];
        $filter = new Filter($code);
        foreach (self::pairs($filter) as [$name, $value]) {
            if ($name === 'user_groups' && is_string($value) && !in_array($value, self::GROUPS, true)) {
                $notes[] = I18n::t('global-group', $value);
            }
            if (str_ends_with($name, 'namespace') && is_int($value) && !in_array($value, self::NAMESPACES, true)) {
                $notes[] = I18n::t('global-namespace', (string)$value);
            }
        }
        foreach (array_keys($filter->variables()) as $name) {
            if (str_ends_with($name, 'prefixedtitle')) {
                $notes[] = I18n::t('move-title', $name);
            }
        }
        return array_values(array_unique($notes));
    }

    /** a variable and a value it is compared with. @return \Generator<array{string, mixed}> */
    private static function pairs(Filter $filter): \Generator
    {
        foreach ($filter->nodes() as $node) {
            if (!in_array($node->type, ['compare', 'keyword', 'call'], true) || count($node->children) < 2) {
                continue;
            }
            $values = [];
            foreach ($node->children as $child) {
                foreach ($child->type === 'array' ? $child->children : [$child] as $item) {
                    if ($item->isLiteral()) {
                        $values[] = $item->value();
                    }
                }
            }
            foreach ($node->children as $child) {
                foreach ($child->isVar() ? $values : [] as $value) {
                    yield [Catalog::deprecated()[$child->name()] ?? $child->name(), $value];
                }
            }
        }
    }

    /** @return string[] */
    public static function check(string $code, Wiki $wiki): array
    {
        $filter = new Filter($code);
        $setup = $wiki->setup();
        $notes = [];
        foreach (self::pairs($filter) as [$name, $value]) {
            if ($name === 'user_groups' && is_string($value) && !in_array($value, $setup['groups'], true)) {
                $notes[] = I18n::t('move-group', $value);
            }
            if (str_ends_with($name, 'namespace') && is_int($value)) {
                if (!in_array($value, $setup['namespaces'], true)) {
                    $notes[] = I18n::t('move-namespace', (string)$value);
                } elseif ($value > 15) {
                    $notes[] = I18n::t('move-namespace-check', (string)$value);
                }
            }
        }
        foreach (array_keys($filter->variables()) as $name) {
            $variable = Catalog::variable($name);
            if (isset($variable['extension']) && !in_array($variable['extension'], $setup['extensions'], true) && $variable['extension'] !== 'MobileApp') {
                $notes[] = I18n::t('move-extension', $name, $variable['extension']);
            }
            if (str_ends_with($name, 'prefixedtitle')) {
                $notes[] = I18n::t('move-title', $name);
            }
            if ($name === 'wiki_name' || $name === 'wiki_language') {
                $notes[] = I18n::t('move-wiki', $name, $setup[$name === 'wiki_name' ? 'name' : 'language']);
            }
        }
        return array_values(array_unique($notes));
    }
}
