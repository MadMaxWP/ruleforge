<?php

require __DIR__ . '/../bootstrap.php';

use Ruleforge\{I18n, Load, Opener, Repair, SyntaxError, WikiError};

$code = field('rules');
$source = field('source');
$data = ['wiki' => field('wiki'), 'id' => field('id'), 'message' => null, 'form' => null, 'scripts' => ['regex.js', 'make.js']];
try {
    if ($code === '' && $data['id'] !== '') {
        [$from, $loaded] = Load::filter($data['wiki'], $data['id']);
        $code = $loaded['pattern'];
        $source = "$from->host/$loaded[id]";
    }
    if ($code !== '') {
        $data['form'] = strlen($code) > 200_000 ? throw new WikiError(I18n::t('too-long')) : Opener::form(Repair::all($code) ?? $code);
    }
} catch (WikiError $error) {
    $data['message'] = ['danger', I18n::html($error->getMessage())];
} catch (SyntaxError $error) {
    $data['message'] = ['danger', I18n::h($error->key, ...array_map(strval(...), $error->params))];
}

$data['source'] = $code === '' ? null : Load::source($source, $code);
$data['filter'] = $data['source']['filter']['description'] ?? '';

page('make', I18n::t('nav-make'), $data);
