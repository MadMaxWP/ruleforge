<?php

require __DIR__ . '/../bootstrap.php';

use Ruleforge\{Filter, I18n, Load, SyntaxError, Tester, Wiki, WikiError};

$code = field('rules');
$wiki = field('wiki');
$source = field('source');
$on = in_array(field('on'), ['own', 'edit', 'recent'], true) ? field('on') : 'own';
$data = [
    'on' => $on, 'wiki' => $wiki, 'id' => field('id'), 'message' => null, 'one' => null, 'many' => null, 'edit' => null,
    'own' => [
        'old' => field('old'), 'new' => field('new'), 'title' => field('title', 'Example'), 'namespace' => field('namespace', '0'),
        'summary' => field('summary'), 'user' => field('user', 'Example user'), 'type' => field('type', 'named'),
        'editcount' => field('editcount', '3'), 'age' => field('age', '1'), 'groups' => field('groups', '*, user'), 'action' => field('action', 'edit'),
    ],
    'revision' => field('revision'), 'limit' => max(10, min(100, (int)field('limit', '50'))), 'anon' => field('anon') !== '',
];

try {
    if (strlen($code) > 200_000 || strlen($data['own']['old'] . $data['own']['new']) > 4_000_000) {
        throw new WikiError(I18n::t('too-long'));
    }
    if ($code === '' && $data['id'] !== '') {
        [$from, $loaded] = Load::filter($wiki, $data['id']);
        $code = $loaded['pattern'];
        $source = "$from->host/$loaded[id]";
    } elseif ($code !== '' && field('run') !== '') {
        if (!(new Filter($code))->root) {
            throw new WikiError(I18n::t('error-empty'));
        }
        if ($on === 'own') {
            $own = $data['own'];
            $space = (int)$own['namespace'];
            $vars = [
                'action' => $own['action'],
                'timestamp' => (string)time(),
                'summary' => $own['summary'],
                'page_namespace' => $space,
                'page_title' => $space ? preg_replace('/^[^:]+:/', '', $own['title']) : $own['title'],
                'page_prefixedtitle' => $own['title'],
                'page_id' => $own['old'] === '' ? 0 : 1,
                'page_age' => $own['old'] === '' ? 0 : 31536000,
                'page_first_contributor' => $own['old'] === '' ? $own['user'] : 'Somebody else',
                'page_recent_contributors' => [],
                'new_content_model' => 'wikitext',
                'old_content_model' => 'wikitext',
                'user_name' => $own['user'],
                'user_type' => $own['type'],
                'user_unnamed_ip' => $own['type'] === 'named' ? null : (filter_var($own['user'], FILTER_VALIDATE_IP) ?: '192.0.2.1'),
                'user_editcount' => $own['type'] === 'ip' ? null : (int)$own['editcount'],
                'user_age' => $own['type'] === 'ip' ? 0 : (int)((float)$own['age'] * 86400),
                'user_groups' => array_values(array_filter(array_map(trim(...), explode(',', $own['groups'])))),
                'user_rights' => [],
                'user_mobile' => false,
                'user_app' => false,
            ];
            if (in_array($own['action'], ['edit', 'upload'], true)) {
                $vars += Tester::text($own['old'], $own['new']);
            }
            if (in_array($own['action'], ['createaccount', 'autocreateaccount'], true)) {
                $vars += ['account_name' => $own['user'], 'account_type' => $own['type']];
            }
            $data['one'] = Tester::one($code, $vars);
        } elseif ($on === 'edit') {
            $revision = $data['revision'];
            $from = Wiki::find(preg_match('~^(?:https?:)?//~', $revision) ? $revision : ($wiki ?: 'en.wikipedia.org'));
            $number = preg_match('~[?&]diff=(\d+)~', $revision, $m) || preg_match('~[?&]oldid=(\d+)~', $revision, $m)
                || preg_match('~Special:(?:Diff|PermanentLink)/(?:\d+/)?(\d+)~i', $revision, $m) || preg_match('~(\d+)\D*$~', $revision, $m) ? (int)$m[1] : 0;
            if (!$number) {
                throw new WikiError(I18n::t('wiki-no-edit', $revision));
            }
            $data['edit'] = $from->edit($number);
            $data['wiki'] = $from->host;
            $data['one'] = Tester::one($code, $data['edit']['vars']);
        } else {
            $from = Wiki::find($wiki ?: 'en.wikipedia.org');
            $data['wiki'] = $from->host;
            $data['many'] = Tester::many($code, $from->recent($data['limit'], $data['anon']));
        }
    }
} catch (WikiError $error) {
    $data['message'] = ['danger', I18n::html($error->getMessage())];
} catch (SyntaxError $error) {
    $data['message'] = ['danger', I18n::h($error->key, ...array_map(strval(...), $error->params)) . ' <button type="submit" form="test" formaction="check.php" class="btn btn-default btn-sm">' . I18n::h('make-check') . '</button>'];
}

$data['code'] = $code;
$data['source'] = $code === '' ? null : Load::source($source, $code);
if ($data['source'] && $data['wiki'] === '' || field('run') === '' && $data['source']) {
    $data['wiki'] = $data['source']['host'];
}
page('test', I18n::t('nav-test'), $data);
