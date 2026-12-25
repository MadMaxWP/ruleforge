<?php

require __DIR__ . '/../bootstrap.php';

use Ruleforge\{Filter, I18n, Lint, Load, SyntaxError, Tester, Wiki, WikiError};

$code = field('rules');
$wiki = field('wiki');
$source = field('source');
$on = in_array(field('on'), ['own', 'edit', 'recent'], true) ? field('on') : 'own';
$data = [
    'on' => $on, 'wiki' => $wiki, 'id' => field('id'), 'message' => null, 'one' => null, 'many' => null, 'edit' => null,
    'own' => array_combine(array_keys(Tester::OWN), array_map(field(...), array_keys(Tester::OWN), Tester::OWN)),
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
        // a wiki wouldn't run this at all
        $problem = Lint::check($code, $source !== '')[0] ?? null;
        if ($problem && $problem['level'] === 'error') {
            throw new SyntaxError($problem['key'], $problem['start'], $problem['params']);
        }
        if ($on === 'own') {
            $data['one'] = Tester::one($code, Tester::own($data['own']));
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
