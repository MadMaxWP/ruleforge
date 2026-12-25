<?php

require __DIR__ . '/../bootstrap.php';

use Ruleforge\{I18n, Scan, Wiki, WikiError};

$wikis = field('wikis');
$all = field('all') !== '';
$results = [];
$messages = [];
foreach (array_slice(array_unique(preg_split('/[\s,]+/', $wikis, -1, PREG_SPLIT_NO_EMPTY)), 0, 5) as $name) {
    try {
        $results[] = Scan::run(Wiki::find($name), $all, strtolower($name) === 'global');
    } catch (WikiError $error) {
        $messages[] = ['danger', I18n::html($error->getMessage())];
    }
}

if ($results && field('format') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="filters-' . $results[0]['wiki'] . '.csv"');
    echo Scan::csv(array_merge(...array_column($results, 'rows')));
    exit;
}

page('scan', I18n::t('nav-scan'), compact('wikis', 'all', 'results', 'messages'));
