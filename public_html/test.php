<?php

require __DIR__ . '/../bootstrap.php';

use Ruleforge\{Filter, I18n, Lint, Load, SyntaxError, Tester, Wiki, WikiError};

$code = field('rules');
$wiki = field('wiki');
$source = field('source');
$on = in_array(field('on'), ['own', 'edit', 'log', 'recent', 'hits'], true) ? field('on') : 'own';
// the details button of an edit in a list
if (preg_match('/^(edit|log):(\d+)$/', field('open'), $m)) {
    [, $on, $_POST[$m[1] === 'edit' ? 'revision' : 'log']] = $m;
}
$data = [
    'on' => $on, 'wiki' => $wiki, 'id' => field('id'), 'message' => null, 'one' => null, 'many' => null, 'edit' => null,
    'own' => array_combine(array_keys(Tester::OWN), array_map(field(...), array_keys(Tester::OWN), Tester::OWN)),
    'revision' => field('revision'), 'limit' => max(10, min(100, (int)field('limit', '50'))), 'anon' => field('anon') !== '',
    'log' => field('log'), 'byuser' => trim(field('byuser')), 'bypage' => trim(field('bypage')), 'tag' => trim(field('tag')), 'copy' => null,
    'until' => preg_match('/^\d{4}-\d\d-\d\d$/', field('until')) ? field('until') : '', 'also' => mb_substr(field('also'), 0, 2000),
];

try {
    if (strlen($code) > 200_000 || strlen($data['own']['old'] . $data['own']['new'] . $data['log']) > 4_000_000) {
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
        // a wiki wouldn't run this at all
        $problem = Lint::check($code, Load::source($source, $code)['filter']['pattern'] ?? '')[0] ?? null;
        if ($problem && $problem['level'] === 'error') {
            throw new SyntaxError($problem['key'], $problem['start'], $problem['params']);
        }
        if ($on === 'own') {
            $data['one'] = Tester::one($code, Tester::own($data['own']), $data['also']);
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
            $data['one'] = Tester::one($code, $data['edit']['vars'], $data['also']);
        } elseif ($on === 'log') {
            $log = trim($data['log']);
            $from = Wiki::find(preg_match('~^(?:https?:)?//~', $log) ? $log : ($wiki ?: 'en.wikipedia.org'));
            $data['wiki'] = $from->host;
            if (str_starts_with($log, '{')) {
                $data['edit'] = Tester::pasted($log, $from) ?? throw new WikiError(I18n::t('test-log-unread'));
            } else {
                $number = preg_match('~(\d+)\D*$~', $log, $m) ? (int)$m[1] : 0;
                $data['copy'] = $number ? $from->logLink($number) : null;
                $data['edit'] = $from->log($number);
                $data['copy'] = null;
            }
            $data['one'] = Tester::one($code, $data['edit']['vars'], $data['also']);
        } else {
            $known = $source === '' ? null : Load::source($source, $code);
            $before = $known && $known['changed'] ? $known['filter']['pattern'] : null;
            if ($on === 'hits') {
                if (!$known) {
                    throw new WikiError(I18n::t('test-hits-none'));
                }
                $from = Wiki::find($known['host']);
                $edits = $from->hits($known['id'], $data['limit']);
            } else {
                $from = Wiki::find($wiki ?: 'en.wikipedia.org');
                $edits = $from->recent($data['limit'], $data['anon'], $data['byuser'], $data['bypage'], $data['tag'], $data['until']);
            }
            $data['wiki'] = $from->host;
            $data['many'] = Tester::many($code, $edits, $before, $on === 'hits');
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
// old hits of a loaded filter are the easiest start, without a filter there are none
if ($data['on'] === 'hits' && !$data['source']) {
    $data['on'] = 'own';
} elseif (field('on') === '' && field('open') === '' && $data['source']) {
    $data['on'] = 'hits';
}
page('test', I18n::t('nav-test'), $data);
