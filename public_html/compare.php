<?php

require __DIR__ . '/../bootstrap.php';

use Ruleforge\{Diff, Filter, Formatter, I18n, Load, Move, SyntaxError, Wiki, WikiError};

$sides = [];
$history = null;
$messages = [];
// "compare with the wiki" sends the rules and where they came from
if (field('source') !== '' && field('rules') !== '' && ($source = Load::source(field('source'), field('rules')))) {
    $_POST = ['wikia' => $source['host'], 'ida' => (string)$source['id'], 'rulesb' => field('rules')];
}
foreach (['a', 'b'] as $side) {
    $sides[$side] = ['wiki' => field("wiki$side"), 'id' => field("id$side"), 'rules' => field("rules$side")];
    if ($sides[$side]['id'] !== '' && $sides[$side]['rules'] === '') {
        try {
            [$from, $loaded] = Load::filter($sides[$side]['wiki'], $sides[$side]['id']);
            // the link to an old version stays, so it isn't mixed up with the filter of today
            $sides[$side] = ['wiki' => $from->host, 'id' => str_contains($sides[$side]['id'], '/item/') ? $sides[$side]['id'] : (string)$loaded['id'], 'rules' => $loaded['pattern']];
        } catch (WikiError $error) {
            $messages[] = ['danger', I18n::html($error->getMessage())];
        }
    }
}

[$a, $b] = [mb_strcut($sides['a']['rules'], 0, 200_000), mb_strcut($sides['b']['rules'], 0, 200_000)];
$tidy = field('tidy') !== '';
$lines = $same = $notes = null;
if ($a !== '' && $b !== '') {
    try {
        $same = $a === $b ? 'compare-identical' : ((new Filter($a))->root?->shape() === (new Filter($b))->root?->shape() ? 'compare-same' : null);
        [$a, $b] = $tidy ? [Formatter::run($a), Formatter::run($b)] : [$a, $b];
    } catch (SyntaxError) {
        // broken rules can still be compared as text
    }
    $lines = $a === $b ? null : Diff::lines($a, $b);
}

if (preg_match('~^([a-z0-9.-]+)/(\d{1,9})$~', field('history'), $m)) {
    try {
        $of = Wiki::find($m[1]);
        $history = ['wiki' => $of, 'id' => (int)$m[2], 'rows' => $of->versions((int)$m[2])];
        if (!$history['rows']) {
            $messages[] = ['info', I18n::h('compare-no-history', $m[2])];
        }
    } catch (WikiError $error) {
        $messages[] = ['danger', I18n::html($error->getMessage())];
    }
}

$to = field('to');
$target = null;
if ($to !== '' && $a !== '') {
    try {
        $target = Wiki::find($to);
        $notes = strtolower(trim($to)) === 'global' ? Move::everywhere($a) : Move::check($a, $target);
    } catch (WikiError $error) {
        $messages[] = ['danger', I18n::html($error->getMessage())];
    } catch (SyntaxError $error) {
        $messages[] = ['danger', I18n::h($error->key, ...array_map(strval(...), $error->params))];
    }
}

page('compare', I18n::t('nav-compare'), compact('history', 'sides', 'messages', 'lines', 'same', 'tidy', 'to', 'target', 'notes'));
