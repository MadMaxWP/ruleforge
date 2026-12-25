<?php

namespace Ruleforge;

/** Things to look at when a filter is copied to another wiki. */
class Move
{
    /** @return string[] */
    public static function check(string $code, Wiki $wiki): array
    {
        $filter = new Filter($code);
        $setup = $wiki->setup();
        $notes = [];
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
                foreach ($values as $value) {
                    if ($child->isVar('user_groups') && is_string($value) && !in_array($value, $setup['groups'], true)) {
                        $notes[] = I18n::t('move-group', $value);
                    }
                    if ($child->isVar() && str_ends_with($child->name(), 'namespace') && is_int($value) && !in_array($value, $setup['namespaces'], true)) {
                        $notes[] = I18n::t('move-namespace', (string)$value);
                    }
                    if ($child->isVar() && str_ends_with($child->name(), 'namespace') && is_int($value) && $value > 15 && in_array($value, $setup['namespaces'], true)) {
                        $notes[] = I18n::t('move-namespace-check', (string)$value);
                    }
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
