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
        if (preg_match('/\bglobal-\d/', $id)) {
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
        if (preg_match('~/history/\d+/item/(\d+)~', Wiki::title($id), $m)) {
            $filter['pattern'] = $from->version($number, (int)$m[1]) ?? throw new WikiError(I18n::t('wiki-no-version', $m[1], (string)$number));
        }
        $filter['pattern'] = str_replace("\r\n", "\n", $filter['pattern']);
        return [$from, $filter];
    }

    /**
     * the filter some rules came from, so it isn't forgotten while they are edited
     *
     * @param string $source like en.wikipedia.org/79
     * @return array{host: string, id: int, url: string, filter: ?array, changed: bool, global: bool}|null
     */
    public static function source(string $source, string $code): ?array
    {
        if (!preg_match('~^([a-z0-9.-]+)/(\d{1,9})$~', $source, $m)) {
            return null;
        }
        try {
            $wiki = Wiki::find($m[1]);
        } catch (WikiError) {
            return null;
        }
        try {
            $filter = self::filter($wiki->host, $m[2])[1];
        } catch (WikiError) {
            // the wiki can be busy, the number is still right
            $filter = null;
        }
        return [
            'host' => $wiki->host,
            'id' => (int)$m[2],
            'url' => $wiki->url("Special:AbuseFilter/$m[2]"),
            'filter' => $filter,
            'changed' => $filter && trim($filter['pattern']) !== trim($code),
            'global' => $wiki->isMeta() && isset(Wiki::globals()[(int)$m[2]]),
        ];
    }
}
