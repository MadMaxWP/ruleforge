<?php

require __DIR__ . '/../bootstrap.php';

use Ruleforge\{I18n, Lint, Load, SyntaxError, Tester, Wiki, WikiError};

$code = field('rules');
$place = $code === '' ? null : Load::source(field('source'), $code);
$number = (int)field('try');
$data = ['code' => $code, 'wiki' => trim(field('on-wiki')) ?: ($place['host'] ?? 'en.wikipedia.org'), 'source' => $place, 'number' => $number, 'problem' => null, 'result' => null, 'message' => null, 'hits' => 0];

try {
    if (strlen($code) > 200_000) {
        throw new WikiError(I18n::t('too-long'));
    }
    $saved = $place['filter']['enabled'] ?? false ? $place['filter']['pattern'] : '';
    $setup = $place ? (new Wiki($place['host']))->known($code, $place['global']) : null;
    $problem = $code === '' ? null : Lint::check($code, $saved, $setup)[$number] ?? null;
    if ($problem && $problem['fix']) {
        $data['problem'] = $problem;
        $wiki = Wiki::find($data['wiki']);
        $data['wiki'] = $wiki->host;
        $edits = $wiki->recent(100);
        if ($place && $place['host'] === $wiki->host) {
            try {
                $hits = $wiki->hits($place['id'], 50);
                $data['hits'] = count($hits);
                $edits = [...$hits, ...$edits];
            } catch (WikiError) {
            }
        }
        $data['result'] = Tester::fix($code, Lint::apply($code, $problem['fix']['edits']), $edits);
    }
} catch (WikiError $error) {
    $data['message'] = ['danger', I18n::html($error->getMessage())];
} catch (SyntaxError $error) {
    $data['message'] = ['danger', I18n::h($error->key, ...array_map(strval(...), $error->params))];
}

page('try', I18n::t('try-title'), $data);
