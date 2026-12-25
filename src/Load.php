<?php

namespace Ruleforge;

/** Gets a filter for a page from ?wiki=...&id=... */
class Load
{
    /** @return array{0: Wiki, 1: array} */
    public static function filter(string $wiki, string $id): array
    {
        // a whole link in the number box is enough
        if (preg_match('~^(?:https?:)?//~', $id)) {
            $wiki = $id;
        }
        $number = Wiki::filterId($id);
        if (str_starts_with($id, 'global-')) {
            $wiki = 'meta';
        }
        $from = Wiki::find($wiki === '' ? 'en.wikipedia.org' : $wiki);
        $filter = $number ? $from->filter($number) : null;
        if (!$filter || (int)$filter['id'] !== $number) {
            throw new WikiError(I18n::t('wiki-no-filter', $id, $from->host));
        }
        if (!isset($filter['pattern'])) {
            throw new WikiError(I18n::t('wiki-private-filter', (string)$number, $from->host));
        }
        $filter['pattern'] = str_replace("\r\n", "\n", $filter['pattern']);
        return [$from, $filter];
    }
}
