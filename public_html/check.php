<?php

require __DIR__ . '/../bootstrap.php';

use Ruleforge\{Filter, Formatter, I18n, Lint, Load, Move, Optimizer, Repair, SyntaxError, Wiki, WikiError};

$code = field('rules');
$wiki = field('wiki');
$id = field('id');
$source = field('source');
$data = ['wiki' => $wiki, 'id' => $id, 'last' => null, 'message' => null];

if ($code === '' && $id !== '') {
    try {
        [$from, $loaded] = Load::filter($wiki, $id);
        $code = $loaded['pattern'];
        $source = "$from->host/$loaded[id]";
    } catch (WikiError $error) {
        $data['message'] = ['danger', I18n::html($error->getMessage())];
    }
}

if (strlen($code) > 200_000) {
    $data['message'] = ['danger', I18n::h('too-long')];
    $code = '';
}

// a wiki doesn't turn on a filter with variables it doesn't know
$place = $code === '' ? null : Load::source($source, $code);
$from = $place['filter'] ?? null;
$saved = $from['enabled'] ?? false ? $from['pattern'] : '';
$setup = $place ? (new Wiki($place['host']))->known($code, $place['global']) : null;

$do = field('do');
$old = $code;
if ($do === 'undo') {
    $old = $code = field('before');
}
if ($code !== '' && $do === 'all') {
    $count = 0;
    $repaired = Repair::all($code);
    if ($repaired !== null) {
        $count = $repaired === $code ? 0 : 1;
        $fixed = Lint::fix($repaired, $saved);
        $code = $fixed['code'];
        $count += $fixed['count'];
    }
    $data['message'] = $count ? ['success', I18n::h('check-fixed', $count)] : ['warning', I18n::h('check-fix-failed')];
} elseif ($code !== '' && preg_match('/^fix-(\d+)$/', $do, $m)) {
    $problem = Lint::check($code, $saved, $setup)[(int)$m[1]] ?? null;
    if ($problem && $problem['fix']) {
        $code = Lint::apply($code, $problem['fix']['edits']);
        $data['message'] = ['success', I18n::h('check-fixed', 1)];
    }
} elseif ($code !== '' && in_array($do, ['tidy', 'light'], true)) {
    try {
        $code = $do === 'tidy' ? Formatter::run($code) : Optimizer::run($code)['code'];
        $data['message'] = $do === 'tidy' ? ['success', I18n::h($code === $old ? 'tidy-already' : 'tidy-done')] : ['success', I18n::h('light-done')];
    } catch (SyntaxError) {
    }
}

$data['code'] = $code;
$data['before'] = $code === $old ? null : $old;
$data['source'] = $code === '' ? null : Load::source($source, $code);
if ($data['source']) {
    $data['last'] = (new Wiki($data['source']['host']))->lastHit($data['source']['id']);
    $data = ['wiki' => $data['source']['host'], 'id' => (string)$data['source']['id']] + $data;
}
$data['problems'] = $code === '' ? null : Lint::check($code, $saved, $setup);
$data['light'] = null;
$data['everywhere'] = [];
$data['readable'] = false;
if ($code !== '') {
    try {
        $data['readable'] = (new Filter($code))->root !== null;
        $data['light'] = $data['readable'] ? Optimizer::run($code) : null;
        $data['everywhere'] = $data['source']['global'] ?? false ? Move::everywhere($code) : [];
    } catch (SyntaxError) {
    }
}

page('check', I18n::t('nav-check'), $data);
