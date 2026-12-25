<?php

use Ruleforge\I18n;
use Ruleforge\Scan;

require_once __DIR__ . '/parts.php';

$levels = ['error' => 'danger', 'warning' => 'warning', 'hint' => 'info'];
?>
<h1><?= I18n::h('nav-scan') ?></h1>
<hr>
<form action="scan.php" method="get" class="busy">
    <div class="form-group">
        <label for="wikis"><?= I18n::h('scan-wikis') ?></label>
        <input type="text" class="form-control" id="wikis" name="wikis" value="<?= e($wikis) ?>" placeholder="<?= I18n::h('wiki-placeholder') ?>" autocapitalize="off" autocorrect="off" spellcheck="false" required>
    </div>
    <p class="help-block"><?= I18n::h('scan-help') ?></p>
    <div class="checkbox"><label><input type="checkbox" name="all" value="1"<?= $all ? ' checked' : '' ?>> <?= I18n::h('scan-all') ?></label></div>
    <p class="buttons"><button type="submit" class="btn btn-primary"><?= I18n::h('scan-button') ?></button></p>
</form>
<?php foreach ($messages as $message) : alert(...$message); endforeach ?>

<?php if ($results) : ?>
<div class="buttons">
    <div class="btn-group" role="group" aria-label="<?= I18n::h('scan-show') ?>">
        <button type="button" class="btn btn-default active" data-show="problems"><?= I18n::h('scan-show-problems') ?></button>
        <button type="button" class="btn btn-default" data-show="all"><?= I18n::h('scan-show-all') ?></button>
    </div>
    <a class="btn btn-default" href="scan.php?<?= e(http_build_query(['wikis' => $wikis, 'format' => 'csv'] + ($all ? ['all' => 1] : []))) ?>"><?= I18n::h('scan-csv') ?></a>
    <button type="button" class="btn btn-default copy" data-copy="wikitext"><?= I18n::h('scan-wikitext') ?></button>
</div>
<textarea id="wikitext" class="hidden" readonly><?= e(implode("\n", array_map(static fn ($result) => "== $result[wiki] ==\n" . Scan::wikitext($result['rows']), $results))) ?></textarea>
<?php endif ?>

<?php foreach ($results as $result) : ?>
<?php $totals = $result['totals'] ?>
<h2><?= e($result['wiki']) ?></h2>
<p>
    <?= I18n::h('scan-summary', $totals['filters'], $result['wiki'], $totals['problems']) ?>
<?php if ($totals['hidden']) : ?>
    <?= I18n::h('scan-hidden', $totals['hidden']) ?>
<?php endif ?>
    <?= I18n::h('scan-total', number_format($totals['least']), number_format($totals['most'])) ?>
</p>
<?php if ($result['globals']) : ?>
<p><?= I18n::h('scan-globals', $result['globals']) ?></p>
<?php endif ?>
<?php if ($result['heavy']) : ?>
<details>
    <summary><?= I18n::h('scan-heavy', implode(', ', array_map(static fn ($name, $ids) => $name . ' (' . count($ids) . ')', array_keys($result['heavy']), $result['heavy']))) ?></summary>
    <ul>
<?php foreach ($result['heavy'] as $name => $ids) : ?>
        <li><?= I18n::h('scan-heavy-item', "`$name`", implode(', ', $ids)) ?></li>
<?php endforeach ?>
    </ul>
</details>
<?php endif ?>
<ul class="list-group scan">
<?php foreach ($result['rows'] as $row) : ?>
    <li class="list-group-item<?= $row['problems'] ? '' : ' fine' ?>">
        <a href="check.php?wiki=<?= e(rawurlencode($row['wiki'])) ?>&amp;id=<?= $row['id'] ?>"><strong><?= $row['id'] ?></strong> <bdi><?= e($row['name']) ?></bdi></a>
<?php if ($row['global']) : ?>
        <span class="label label-primary"><?= I18n::h('global') ?></span>
<?php endif ?>
<?php if (!$row['enabled']) : ?>
        <span class="label label-default"><?= I18n::h('scan-off') ?></span>
<?php endif ?>
        <br><small class="text-muted">
<?php if ($row['hits'] !== null) : ?>
            <?= I18n::h('scan-hits') ?>: <?= number_format($row['hits']) ?>
<?php endif ?>
<?php if ($row['most'] !== null) : ?>
            <?= $row['hits'] !== null ? '&middot;' : '' ?> <?= I18n::h('scan-conditions') ?>: <?= $row['least'] ?>&ndash;<?= $row['most'] ?>
<?php endif ?>
<?php if ($row['actions']) : ?>
            &middot; <?= e(implode(', ', $row['actions'])) ?>
<?php endif ?>
<?php if ($row['lighter']) : ?>
            &middot; <?= I18n::h('scan-lighter') ?>
<?php endif ?>
        </small>
<?php if ($row['problems']) : ?>
        <ul class="list-unstyled problems">
<?php foreach ($row['problems'] as $problem) : ?>
            <li><span class="label label-<?= $levels[$problem['level']] ?>"><?= I18n::h('level-' . $problem['level']) ?></span> <?= $problem['line'] ? I18n::h('line', $problem['line']) . ': ' : '' ?><?= I18n::html($problem['text']) ?></li>
<?php endforeach ?>
        </ul>
<?php endif ?>
    </li>
<?php endforeach ?>
</ul>
<?php if (!$totals['problems']) : ?>
<p class="text-success"><?= I18n::h('scan-good') ?></p>
<?php endif ?>
<?php endforeach ?>
