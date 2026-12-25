<?php

require __DIR__ . '/../bootstrap.php';

use Ruleforge\{Diff, Filter, Formatter, I18n, Load, Move, SyntaxError, Wiki, WikiError};

$sides = [];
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
            $sides[$side] = ['wiki' => $from->host, 'id' => (string)$loaded['id'], 'rules' => $loaded['pattern']];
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

page('compare', I18n::t('nav-compare'), compact('sides', 'messages', 'lines', 'same', 'tidy', 'to', 'target', 'notes'));
