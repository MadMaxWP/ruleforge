<?php

namespace Ruleforge;

/** Reads from the api of one wiki. */
class Wiki
{
    private const AGENT = 'ruleforge/1.0 (https://ruleforge.toolforge.org/)';
    private const PROJECTS = ['wiktionary', 'wikibooks', 'wikinews', 'wikiquote', 'wikisource', 'wikiversity', 'wikivoyage', 'wikimedia'];
    private const SPECIAL = [
        'commons' => 'commons.wikimedia.org', 'meta' => 'meta.wikimedia.org', 'species' => 'species.wikimedia.org',
        'incubator' => 'incubator.wikimedia.org', 'outreach' => 'outreach.wikimedia.org', 'wikidata' => 'www.wikidata.org',
        'mediawiki' => 'www.mediawiki.org', 'wikifunctions' => 'www.wikifunctions.org', 'sources' => 'wikisource.org',
        'global' => 'meta.wikimedia.org',
        'foundation' => 'foundation.wikimedia.org', 'wikimania' => 'wikimania.wikimedia.org', 'testcommons' => 'test-commons.wikimedia.org',
        'testwikidata' => 'test.wikidata.org', 'test' => 'test.wikipedia.org', 'test2' => 'test2.wikipedia.org',
    ];
    private const RENAMED = ['be-x-old' => 'be-tarask'];
    private const HOST = '/^(?:[a-z0-9-]+\.(?:wikipedia|wiktionary|wikibooks|wikinews|wikiquote|wikisource|wikiversity|wikivoyage|wikimedia)'
        . '|(?:www|test)\.wikidata|www\.mediawiki|www\.wikifunctions|wikisource)\.org$/';

    /** global filters from meta run on every public wiki but these */
    private const NO_GLOBALS = ['en.wikipedia.org', 'ja.wikipedia.org'];

    private const LOG = 'ids|user|title|action|result|timestamp|revid|details';

    /** @var (callable(string, array): array)|null for the tests */
    public static $fake = null;

    public function __construct(public readonly string $host)
    {
    }

    /** understands "en.wikipedia.org", "enwiki", "en" and any link to a wiki */
    public static function find(string $text): self
    {
        $text = strtolower(trim($text));
        if (preg_match('~^(?:https?:)?//([^/?#:]+)~', $text, $m)) {
            $text = $m[1];
        }
        $text = preg_replace(['~/.*$~', '/^(.+)\.m\.(?=\w+\.org$)/'], ['', '$1.'], $text);
        $host = $text;
        if (!str_contains($text, '.')) {
            // the names from the database, like be_x_oldwiki
            $text = str_replace('_', '-', $text);
            $name = preg_replace('/wiki$/', '', $text);
            $name = self::RENAMED[$name] ?? $name;
            $host = self::SPECIAL[$name] ?? null;
            foreach (self::PROJECTS as $project) {
                if (str_ends_with($text, $project) && $text !== $project) {
                    $host ??= substr($text, 0, -strlen($project)) . ".$project.org";
                }
            }
            $host ??= "$name.wikipedia.org";
        }
        if (!preg_match(self::HOST, $host)) {
            throw new WikiError(I18n::t('wiki-unknown', $text));
        }
        return new self($host);
    }

    /** the page of a link, also from index.php?title=... */
    public static function title(string $link): string
    {
        $link = trim($link);
        if (preg_match('~^(?:https?:)?//[^?#]*\?(?:[^#]*&)?title=([^&#]+)~', $link, $m)) {
            return urldecode($m[1]);
        }
        return preg_match('~^(?:https?:)?//[^/]+(/[^?#]*)?~', $link, $m) ? rawurldecode($m[1] ?? '') : ltrim(preg_replace('~[?#].*$~', '', ltrim($link, '#')));
    }

    /** number of a filter from "79", "global-79" or a link to it */
    public static function filterId(string $text): int
    {
        $text = self::title($text);
        // history/79/item/5 and history/79/diff/prev/5 are about 79
        return !str_contains($text, '/examine/') && preg_match('~/history/(\d+)|(\d+)\D*$~', $text, $m) ? (int)end($m) : 0;
    }

    public function url(string $title): string
    {
        return "https://$this->host/wiki/" . str_replace(['%2F', '%3A', '%20'], ['/', ':', '_'], rawurlencode($title));
    }

    public function get(array $params, int $keep = 300): array
    {
        $params += ['format' => 'json', 'formatversion' => 2, 'errorformat' => 'plaintext', 'maxlag' => 5];
        if (self::$fake) {
            return (self::$fake)($this->host, $params);
        }
        $key = 'ruleforge:' . hash('xxh128', $this->host . json_encode($params));
        $cached = function_exists('apcu_fetch') ? apcu_fetch($key) : false;
        if ($cached !== false) {
            return $cached;
        }
        $curl = curl_init("https://$this->host/w/api.php");
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POSTFIELDS => http_build_query($params),
            CURLOPT_USERAGENT => self::AGENT,
            CURLOPT_ENCODING => '',
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 25,
        ]);
        // the api asks to slow down now and then, one more try is usually enough
        for ($try = 0; $try < 2; $try++) {
            $body = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($status !== 429 && !str_contains(substr((string)$body, 0, 200), '"code":"maxlag"')) {
                break;
            }
            sleep(3);
        }
        if ($status === 429) {
            throw new WikiError(I18n::t('wiki-busy', $this->host));
        }
        $reply = is_string($body) ? json_decode($body, true) : null;
        if (!is_array($reply)) {
            throw new WikiError(I18n::t('wiki-down', $this->host));
        }
        if (isset($reply['errors'])) {
            $error = $reply['errors'][0];
            throw new WikiError(($error['code'] ?? '') === 'maxlag' ? I18n::t('wiki-busy', $this->host) : I18n::t('wiki-says', $this->host, $error['text'] ?? ''));
        }
        if (function_exists('apcu_store') && strlen($body) < 2_000_000) {
            apcu_store($key, $reply, $keep);
        }
        return $reply;
    }

    /** one filter, or null when there is none */
    public function filter(int $id): ?array
    {
        $reply = $this->get([
            'action' => 'query', 'list' => 'abusefilters', 'abfstartid' => $id, 'abfendid' => $id, 'abflimit' => 1,
            'abfprop' => 'id|description|pattern|actions|hits|lastedittime|flags',
        ]);
        return $reply['query']['abusefilters'][0] ?? null;
    }

    public function isMeta(): bool
    {
        return $this->host === 'meta.wikimedia.org';
    }

    public function runsGlobals(): bool
    {
        return !in_array($this->host, self::NO_GLOBALS, true);
    }

    /**
     * the global filters on meta. the api doesn't say which ones are, only the list page does
     *
     * @return array<int, bool>|null id => is it on. null when the page can't be read
     */
    public static function globals(): ?array
    {
        $meta = new self(self::SPECIAL['global']);
        $key = 'ruleforge:globals';
        $found = self::$fake || !function_exists('apcu_fetch') ? false : apcu_fetch($key);
        if ($found !== false) {
            return $found;
        }
        try {
            $html = $meta->page('Special:AbuseFilter');
        } catch (WikiError) {
            $html = '';
        }
        preg_match_all('~_col_af_id"><a[^>]*>(\d+)</a>.*?_col_af_enabled">([^<]*)<~s', $html, $m, PREG_SET_ORDER);
        $found = [];
        foreach ($m as [, $id, $status]) {
            if (str_contains($status, 'Global')) {
                $found[(int)$id] = str_contains($status, 'Enabled');
            }
        }
        $found = $found ?: null;
        if (!self::$fake && function_exists('apcu_store')) {
            apcu_store($key, $found, $found ? 3600 : 120);
        }
        return $found;
    }

    /** when a filter last matched, null when it can't be told */
    public function lastHit(int $id): ?string
    {
        try {
            $reply = $this->get(['action' => 'query', 'list' => 'abuselog', 'aflfilter' => $id, 'afllimit' => 1, 'aflprop' => 'timestamp']);
            return $reply['query']['abuselog'][0]['timestamp'] ?? null;
        } catch (WikiError) {
            return null;
        }
    }

    /** every public filter. @return array[] */
    public function filters(bool $all = false): array
    {
        $params = [
            'action' => 'query', 'list' => 'abusefilters', 'abflimit' => 500,
            'abfshow' => '!private|!deleted' . ($all ? '' : '|enabled'),
            'abfprop' => 'id|description|pattern|actions|hits|lastedittime|flags',
        ];
        $filters = [];
        for ($page = 0; $page < 10; $page++) {
            $reply = $this->get($params, 900);
            array_push($filters, ...$reply['query']['abusefilters'] ?? []);
            if (!isset($reply['continue'])) {
                break;
            }
            $params = $reply['continue'] + $params;
        }
        return $filters;
    }

    /** user groups and namespaces a wiki has */
    public function setup(): array
    {
        $reply = $this->get(['action' => 'query', 'meta' => 'siteinfo', 'siprop' => 'usergroups|namespaces|extensions|general'], 3600);
        return [
            'host' => $this->host,
            'name' => $reply['query']['general']['wikiid'] ?? '',
            'language' => $reply['query']['general']['lang'] ?? '',
            'groups' => array_column($reply['query']['usergroups'] ?? [], 'name'),
            'namespaces' => array_map(intval(...), array_column($reply['query']['namespaces'] ?? [], 'id')),
            'extensions' => array_column($reply['query']['extensions'] ?? [], 'name'),
        ];
    }

    private ?array $known = null;

    /** the setup for tips about some rules, null when it isn't needed or can't be loaded */
    public function known(string $rules, bool $global = false): ?array
    {
        if ($global || !preg_match('/namespace|user_groups/i', $rules)) {
            return null;
        }
        // asked once for a whole scan, also when the wiki doesn't answer
        if ($this->known === null) {
            try {
                $this->known = $this->setup();
            } catch (WikiError) {
                $this->known = [];
            }
        }
        return ($this->known['groups'] ?? []) && ($this->known['namespaces'] ?? []) ? $this->known : null;
    }

    /** @param int[] $ids @return array<int, array> revision by id, with its page */
    private function revisions(array $ids): array
    {
        $found = [];
        foreach (array_chunk(array_unique(array_filter($ids)), 25) as $chunk) {
            $params = [
                'action' => 'query', 'prop' => 'revisions', 'revids' => implode('|', $chunk), 'rvslots' => 'main',
                'rvprop' => 'ids|content|size|timestamp|user|comment|contentmodel|tags',
            ];
            for ($page = 0; $page < 10; $page++) {
                $reply = $this->get($params, 600);
                foreach ($reply['query']['pages'] ?? [] as $one) {
                    foreach ($one['revisions'] ?? [] as $revision) {
                        $found[$revision['revid']] = $revision + ['page' => ['id' => $one['pageid'] ?? 0, 'ns' => $one['ns'], 'title' => $one['title']]];
                    }
                }
                if (!isset($reply['continue'])) {
                    break;
                }
                $params = $reply['continue'] + $params;
            }
        }
        return $found;
    }

    /** @param string[] $names @return array<string, array> */
    private function users(array $names): array
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique($names)), 50) as $chunk) {
            $reply = $this->get(['action' => 'query', 'list' => 'users', 'ususers' => implode('|', $chunk), 'usprop' => 'groups|rights|editcount|registration'], 600);
            foreach ($reply['query']['users'] ?? [] as $user) {
                $found[$user['name']] = $user;
            }
        }
        return $found;
    }

    /** the edit behind a diff link or a revision number, ready for a test */
    public function edit(int $id): array
    {
        $revision = $this->revisions([$id])[$id] ?? null;
        if (!$revision) {
            throw new WikiError(I18n::t('wiki-no-edit', (string)$id));
        }
        $edit = $this->edits([$revision])[0] ?? throw new WikiError(I18n::t('wiki-hidden-edit', (string)$id));
        $first = $this->get(['action' => 'query', 'prop' => 'revisions', 'pageids' => $revision['page']['id'], 'rvprop' => 'user|timestamp', 'rvdir' => 'newer', 'rvlimit' => 1]);
        $first = $first['query']['pages'][0]['revisions'][0] ?? null;
        $time = strtotime($revision['timestamp']);
        if ($first) {
            $edit['vars'] += ['page_first_contributor' => $first['user'] ?? '', 'page_age' => $revision['parentid'] ? $time - strtotime($first['timestamp']) : 0];
        }
        $before = $revision['parentid'] ? $this->get(['action' => 'query', 'prop' => 'revisions', 'pageids' => $revision['page']['id'], 'rvprop' => 'user|timestamp', 'rvstartid' => $revision['parentid'], 'rvlimit' => 50]) : [];
        $before = $before['query']['pages'][0]['revisions'] ?? [];
        $edit['vars'] += [
            'page_recent_contributors' => array_slice(array_values(array_unique(array_column($before, 'user'))), 0, 10),
            'page_last_edit_age' => $before ? $time - strtotime($before[0]['timestamp']) : null,
        ];
        return $edit;
    }

    /** the latest edits, of everybody, one user or one page. newest first. @return array[] */
    public function recent(int $limit, bool $newcomers = false, string $user = '', string $page = '', string $tag = '', string $until = ''): array
    {
        $start = $until === '' ? null : gmdate('Y-m-d\TH:i:s\Z', strtotime("$until 23:59:59 UTC") ?: time());
        if ($page !== '') {
            $reply = $this->get(['action' => 'query', 'prop' => 'revisions', 'titles' => $page, 'rvprop' => 'ids', 'rvlimit' => $limit] + array_filter(['rvuser' => $user, 'rvtag' => $tag, 'rvstart' => $start]), 120);
            $ids = array_column($reply['query']['pages'][0]['revisions'] ?? [], 'revid');
        } elseif ($user !== '') {
            $reply = $this->get(['action' => 'query', 'list' => 'usercontribs', 'ucuser' => $user, 'ucprop' => 'ids', 'uclimit' => $limit] + array_filter(['uctag' => $tag, 'ucstart' => $start]), 120);
            $ids = array_column($reply['query']['usercontribs'] ?? [], 'revid');
        } else {
            $params = ['action' => 'query', 'list' => 'recentchanges', 'rctype' => 'edit|new', 'rcprop' => 'ids', 'rcshow' => '!bot' . ($newcomers ? '|anon' : ''), 'rclimit' => $limit] + array_filter(['rctag' => $tag, 'rcstart' => $start]);
            $ids = array_column($this->get($params, 120)['query']['recentchanges'] ?? [], 'revid');
        }
        return $this->saved($ids);
    }

    /** what a filter matched, newest first. most wikis only show everybody the edits that were saved. @return array[] */
    public function hits(int $filter, int $limit): array
    {
        $params = ['action' => 'query', 'list' => 'abuselog', 'aflfilter' => $filter, 'afllimit' => $limit];
        try {
            $entries = $this->get($params + ['aflprop' => self::LOG], 120)['query']['abuselog'] ?? [];
            return array_values(array_filter(array_map($this->entry(...), $entries)));
        } catch (WikiError) {
            $entries = $this->get($params + ['aflprop' => 'ids|revid'], 120)['query']['abuselog'] ?? [];
            return $this->saved(array_column($entries, 'revid'));
        }
    }

    /** one entry of the abuse log */
    public function log(int $id): array
    {
        try {
            $entry = $this->get($this->logQuery($id), 600)['query']['abuselog'][0] ?? null;
        } catch (WikiError) {
            throw new WikiError(I18n::t('wiki-log-hidden', $this->host));
        }
        return $this->entry($entry ?? []) ?? throw new WikiError(I18n::t('wiki-no-log', (string)$id));
    }

    /** where somebody with more rights can copy the entry from */
    public function logLink(int $id): string
    {
        return "https://$this->host/w/api.php?" . http_build_query($this->logQuery($id) + ['format' => 'json', 'formatversion' => 2]);
    }

    private function logQuery(int $id): array
    {
        return ['action' => 'query', 'list' => 'abuselog', 'afllogid' => $id, 'aflprop' => self::LOG];
    }

    /** a log entry in the form of an edit. @return ?array null when its details are hidden */
    public function entry(array $entry): ?array
    {
        $vars = $entry['details'] ?? null;
        if (!is_array($vars) || !$vars) {
            return null;
        }
        $id = (int)($entry['id'] ?? 0);
        return [
            'id' => $id,
            'log' => true,
            'title' => (string)($entry['title'] ?? $vars['page_prefixedtitle'] ?? $vars['account_name'] ?? ''),
            'user' => (string)($entry['user'] ?? $vars['user_name'] ?? ''),
            'summary' => is_string($vars['summary'] ?? null) ? $vars['summary'] : '',
            'time' => (string)($entry['timestamp'] ?? ''),
            'size' => (int)($vars['edit_delta'] ?? 0),
            'undone' => false,
            'url' => $id ? $this->url("Special:AbuseLog/$id") : '',
            'vars' => $vars,
        ];
    }

    /** the rules of a filter as they were, from its history */
    public function version(int $filter, int $item): ?string
    {
        $html = $this->page("Special:AbuseFilter/history/$filter/item/$item");
        if (preg_match('~<textarea[^>]*\bname="wpFilterRules"[^>]*>(.*?)</textarea>~s', $html, $m)) {
            return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        // it can be private in the past and public now
        if (preg_match('/do not have permission|because it is suppressed/', $html)) {
            throw new WikiError(I18n::t('wiki-private-version', (string)$item, (string)$filter));
        }
        return null;
    }

    /** the saved versions of a filter, newest first. @return array{id: int, time: string, user: string, private: bool}[] */
    public function versions(int $filter): array
    {
        preg_match_all('~<tr[^>]*mw-abusefilter-history-id-(\d+).*?_afh_timestamp">\s*(?:<a[^>]*>)?([^<]*)<.*?_afh_user_text">(.*?)</td>(.*?)</tr>~s', $this->page("Special:AbuseFilter/history/$filter"), $m, PREG_SET_ORDER);
        return array_map(static fn ($row) => [
            'id' => (int)$row[1],
            'time' => html_entity_decode($row[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'user' => preg_match('~<bdi>(.*?)</bdi>~s', $row[3], $user) ? html_entity_decode(strip_tags($user[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8') : '',
            'private' => (bool)preg_match('~_afh_flags[^>]*>[^<]*(?:Hidden|Protected|Suppressed)~', $row[4]),
        ], $m);
    }

    /** a special page, for the few things the api doesn't have */
    private function page(string $title): string
    {
        if (self::$fake) {
            return (self::$fake)($this->host, ['page' => $title])['html'] ?? '';
        }
        $key = "ruleforge:page:$this->host:$title";
        $kept = function_exists('apcu_fetch') ? apcu_fetch($key) : false;
        if ($kept !== false) {
            return $kept;
        }
        $curl = curl_init("https://$this->host/w/index.php?" . http_build_query(['title' => $title, 'limit' => 500, 'uselang' => 'en']));
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_USERAGENT => self::AGENT, CURLOPT_ENCODING => '', CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 20,
            // the name of the page is different on every wiki
            CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS]);
        $html = (string)curl_exec($curl);
        if (curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200) {
            throw new WikiError(I18n::t('wiki-busy', $this->host));
        }
        if (function_exists('apcu_store') && strlen($html) < 1_000_000) {
            apcu_store($key, $html, 300);
        }
        return $html;
    }

    /** @param int[] $ids @return array[] */
    private function saved(array $ids): array
    {
        $revisions = $this->revisions($ids);
        krsort($revisions);
        return $this->edits(array_values($revisions));
    }

    /** @param array[] $revisions */
    private function edits(array $revisions): array
    {
        $old = $this->revisions(array_column($revisions, 'parentid'));
        $users = $this->users(array_filter(array_column($revisions, 'user'), static fn ($name) => !filter_var($name, FILTER_VALIDATE_IP)));
        $setup = $this->setup();
        $edits = [];
        foreach ($revisions as $revision) {
            $new = $revision['slots']['main']['content'] ?? null;
            $before = $revision['parentid'] ? $old[$revision['parentid']]['slots']['main']['content'] ?? null : '';
            if ($new === null || $before === null) {
                // hidden or deleted
                continue;
            }
            $page = $revision['page'];
            $name = $revision['user'] ?? '';
            $user = $users[$name] ?? [];
            $time = strtotime($revision['timestamp']);
            $type = filter_var($name, FILTER_VALIDATE_IP) ? 'ip' : (str_starts_with($name, '~') ? 'temp' : 'named');
            $title = $page['ns'] === 0 ? $page['title'] : preg_replace('/^[^:]+:/', '', $page['title']);
            $vars = Tester::text($before, $new) + [
                'action' => 'edit',
                'timestamp' => (string)$time,
                'summary' => $revision['comment'] ?? '',
                'page_id' => $revision['parentid'] ? $page['id'] : 0,
                'page_namespace' => $page['ns'],
                'page_title' => $title,
                'page_prefixedtitle' => $page['title'],
                'new_content_model' => $revision['slots']['main']['contentmodel'] ?? 'wikitext',
                'old_content_model' => $revision['parentid'] ? $old[$revision['parentid']]['slots']['main']['contentmodel'] ?? 'wikitext' : '',
                'user_name' => $name,
                'user_type' => $type,
                'user_editcount' => $type === 'ip' ? null : $user['editcount'] ?? 0,
                'user_age' => $type === 'ip' ? 0 : (isset($user['registration']) ? max(0, $time - strtotime($user['registration'])) : 157_680_000),
                'user_groups' => $user['groups'] ?? ['*'],
                'user_rights' => $user['rights'] ?? [],
                'user_mobile' => in_array('mobile edit', $revision['tags'] ?? [], true),
                'user_app' => in_array('mobile app edit', $revision['tags'] ?? [], true),
                'wiki_name' => $setup['name'],
                'wiki_language' => $setup['language'],
            ];
            $edits[] = [
                'id' => $revision['revid'],
                'title' => $page['title'],
                'user' => $name,
                'summary' => $revision['comment'] ?? '',
                'time' => $revision['timestamp'],
                'size' => $vars['edit_delta'],
                'undone' => in_array('mw-reverted', $revision['tags'] ?? [], true),
                'url' => "https://$this->host/w/index.php?diff=$revision[revid]",
                'vars' => $vars,
            ];
        }
        return $edits;
    }
}
