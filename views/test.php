<?php

use Ruleforge\Builder;
use Ruleforge\Catalog;
use Ruleforge\I18n;

require_once __DIR__ . '/parts.php';

$spaces = Builder::subjects()['page']['page_namespace']['values'];

$found = static function (array $rows, bool $label = true): void {
    foreach ($rows as [$before, $match, $after]) {
        echo '<small class="found">' . ($label ? '<span class="text-muted">' . I18n::h('test-found') . '</span> ' : '') . '<bdi>' . e($before) . '<mark>' . e($match) . '</mark>' . e($after) . '</bdi></small>';
    }
};

$group = static fn (array $part) => $part['join'] === '&'
    ? I18n::h($part['not'] ? 'explain-group-not-all' : 'explain-group-all')
    : I18n::h($part['not'] ? 'explain-group-not-any' : 'explain-group-any');

// one row for every check, the ones inside a group are moved in
$checks = function (array $parts, int $depth = 0) use (&$checks, $found, $group): void {
    $reached = true;
    foreach ($parts as $part) {
        if ($depth === 0 && $reached && !$part['needed']) {
            $reached = false;
            echo '<tr class="minor"><td colspan="3" class="text-muted">' . I18n::h('test-not-reached') . "</td></tr>\n";
        }
        $class = $part['result'] === null ? 'skipped' : ($part['result'] ? 'true' : 'false');
        $color = $part['needed'] ? ['true' => 'success', 'false' => 'danger', 'skipped' => 'default'][$class] : 'default';
        echo '<tr class="depth-' . $depth . ($part['decided'] ? '' : ' minor') . ($part['needed'] ? '' : ' not-needed') . '"><td><span class="label label-' . $color . '">' . I18n::h("test-$class") . '</span></td>';
        if ($part['join']) {
            echo '<td colspan="2">' . $group($part) . "</td></tr>\n";
            $checks($part['items'], $depth + 1);
            continue;
        }
        echo '<td><code dir="ltr">' . e($part['code']) . '</code></td><td>';
        if ($part['found']) {
            $found($part['found'], false);
        } else {
            foreach ($part['values'] as [$name, $value]) {
                echo '<small class="found"><bdi>' . ($name === null ? '' : '<span class="text-muted">' . e($name) . ' =</span> ') . ($value === '' ? '<em>' . I18n::h('test-empty') . '</em>' : e($value)) . '</bdi></small>';
            }
        }
        echo "</td></tr>\n";
    }
};

$rates = function (array $parts) use (&$rates, $group): void {
    echo '<ul class="rates">';
    foreach ($parts as $part) {
        $share = $part['known'] ? (int)round($part['true'] * 100 / $part['known']) : 0;
        echo '<li><strong>' . $share . '%</strong> <progress max="100" value="' . $share . '"></progress> ';
        if ($part['join']) {
            echo $group($part);
            $rates($part['items']);
        } else {
            echo '<code dir="ltr">' . e($part['code']) . '</code>';
        }
        echo "</li>\n";
    }
    echo '</ul>';
};

$edits = static function (array $rows) use ($found): void {
    echo '<ul class="list-group">';
    foreach ($rows as $edit) { ?>
        <li class="list-group-item">
            <button type="submit" form="test" name="open" value="<?= isset($edit['log']) ? 'log' : 'edit' ?>:<?= $edit['id'] ?>" class="btn btn-default btn-xs pull-right"><?= I18n::h('test-open') ?></button>
            <a href="<?= e($edit['url']) ?>"><?= e($edit['title']) ?></a>
            <span class="<?= $edit['size'] < 0 ? 'text-danger' : 'text-success' ?>"><?= $edit['size'] > 0 ? '+' : '' ?><?= number_format($edit['size']) ?></span>
<?php if ($edit['new']) : ?>
            <span class="label label-info"><?= I18n::h('test-now') ?></span>
<?php endif ?>
<?php if ($edit['undone']) : ?>
            <span class="label label-default"><?= I18n::h('undone') ?></span>
<?php endif ?>
            <br><small class="text-muted"><bdi><?= e($edit['user']) ?></bdi> &middot; <bdi><?= e(mb_strimwidth($edit['summary'], 0, 140, '…')) ?></bdi></small>
<?php $found($edit['found']) ?>
<?php if ($edit['stopped'] !== null) : ?>
            <br><small><span class="text-muted"><?= I18n::h('test-stopped') ?></span> <code dir="ltr"><?= e(mb_strimwidth($edit['stopped'], 0, 200, '…')) ?></code></small>
<?php endif ?>
        </li>
<?php }
    echo '</ul>';
};
?>
<h1><?= I18n::h('nav-test') ?></h1>
<hr>
<?php $code === '' && loader('test.php', $wiki, $id) ?>
<?php if ($code === '') : ?>
<p class="text-muted"><?= I18n::h('examples-none') ?> <a href="examples.php"><?= I18n::h('nav-examples') ?></a></p>
<?php endif ?>
<?php source($source) ?>
<form action="test.php#result" method="post" id="test">
    <input type="hidden" name="run" value="1">
<?php keep($source) ?>
    <div class="form-group">
        <label for="rules"><?= I18n::h('rules') ?></label>
        <textarea class="form-control rules" id="rules" name="rules" rows="<?= min(16, max(5, substr_count($code, "\n") + 2)) ?>" dir="ltr" spellcheck="false" autocapitalize="off" autocorrect="off" placeholder="<?= I18n::h('rules-placeholder') ?>" required><?= e($code) ?></textarea>
        <p class="help-block"><?= I18n::h('not-saved') ?></p>
    </div>

    <fieldset class="choices">
        <legend><?= I18n::h('test-on') ?></legend>
<?php foreach ([...($source ? ['hits'] : []), 'recent', 'edit', 'log', 'own'] as $choice) : ?>
        <label class="radio-inline"><input type="radio" name="on" value="<?= $choice ?>"<?= $on === $choice ? ' checked' : '' ?>> <?= I18n::h("test-$choice") ?></label>
<?php endforeach ?>
    </fieldset>

    <div class="for-own">
        <div class="row">
            <div class="form-group col-sm-6">
                <label for="old"><?= I18n::h('test-old') ?></label>
                <textarea class="form-control" id="old" name="old" rows="5"><?= e($own['old']) ?></textarea>
            </div>
            <div class="form-group col-sm-6">
                <label for="new"><?= I18n::h('test-new') ?></label>
                <textarea class="form-control" id="new" name="new" rows="5"><?= e($own['new']) ?></textarea>
            </div>
        </div>
        <details>
            <summary><?= I18n::h('test-more') ?></summary>
            <div class="row">
<?php foreach (['title', 'summary', 'user', 'groups', 'target'] as $field) : ?>
                <div class="form-group col-sm-6">
                    <label for="<?= $field ?>"><?= I18n::h("test-$field") ?></label>
                    <input type="text" class="form-control" id="<?= $field ?>" name="<?= $field ?>" value="<?= e($own[$field]) ?>">
                </div>
<?php endforeach ?>
<?php foreach (['editcount', 'age'] as $field) : ?>
                <div class="form-group col-xs-6 col-sm-3">
                    <label for="<?= $field ?>"><?= I18n::h("test-$field") ?></label>
                    <input type="number" class="form-control" id="<?= $field ?>" name="<?= $field ?>" value="<?= e($own[$field]) ?>" min="0" step="any">
                </div>
<?php endforeach ?>
                <div class="form-group col-xs-6 col-sm-3">
                    <label for="type"><?= I18n::h('test-user-type') ?></label>
                    <select class="form-control" id="type" name="type">
<?php foreach (['named', 'temp', 'ip'] as $type) : ?>
                        <option value="<?= $type ?>"<?= $own['type'] === $type ? ' selected' : '' ?>><?= I18n::h("user-type-$type") ?></option>
<?php endforeach ?>
                    </select>
                </div>
                <div class="form-group col-xs-6 col-sm-3">
                    <label for="namespace"><?= I18n::h('subject-page_namespace') ?></label>
                    <select class="form-control" id="namespace" name="namespace">
<?php foreach ($spaces as $space) : ?>
                        <option value="<?= $space ?>"<?= $own['namespace'] === (string)$space ? ' selected' : '' ?>><?= I18n::h("namespace-$space") ?></option>
<?php endforeach ?>
                    </select>
                </div>
                <div class="form-group col-xs-12 col-sm-6">
                    <label for="action"><?= I18n::h('subject-action') ?></label>
                    <select class="form-control" id="action" name="action">
<?php foreach (Catalog::ACTIONS as $action) : ?>
                        <option value="<?= $action ?>"<?= $own['action'] === $action ? ' selected' : '' ?>><?= I18n::h("action-$action") ?></option>
<?php endforeach ?>
                    </select>
                </div>
            </div>
        </details>
    </div>

    <div class="row for-edit for-log for-recent for-hits">
        <div class="form-group col-sm-4 for-edit for-log for-recent">
            <label for="test-wiki"><?= I18n::h('wiki') ?></label>
            <input type="text" class="form-control" id="test-wiki" name="wiki" value="<?= e($wiki) ?>" placeholder="<?= I18n::h('wiki-placeholder') ?>" autocapitalize="off" autocorrect="off" spellcheck="false">
        </div>
        <div class="form-group col-sm-8 for-edit">
            <label for="revision"><?= I18n::h('test-revision') ?></label>
            <input type="text" class="form-control" id="revision" name="revision" value="<?= e($revision) ?>" autocapitalize="off">
        </div>
        <div class="form-group col-sm-8 for-log">
            <label for="log"><?= I18n::h('test-log-number') ?></label>
            <textarea class="form-control" id="log" name="log" rows="2" dir="ltr" autocapitalize="off" spellcheck="false"><?= e($log) ?></textarea>
        </div>
        <div class="form-group col-xs-6 col-sm-2 for-recent for-hits">
            <label for="limit"><?= I18n::h('test-limit') ?></label>
            <select class="form-control" id="limit" name="limit">
<?php foreach ([25, 50, 100] as $count) : ?>
                <option<?= $limit === $count ? ' selected' : '' ?>><?= $count ?></option>
<?php endforeach ?>
            </select>
        </div>
    </div>
    <details class="for-recent"<?= $byuser . $bypage . $tag . $until !== '' || $anon ? ' open' : '' ?>>
        <summary><?= I18n::h('test-only') ?></summary>
        <div class="row">
<?php foreach (['byuser', 'bypage', 'tag', 'until'] as $field) : ?>
            <div class="form-group col-xs-6 col-sm-3">
                <label for="<?= $field ?>"><?= I18n::h("test-$field") ?></label>
                <input type="<?= $field === 'until' ? 'date' : 'text' ?>" class="form-control" id="<?= $field ?>" name="<?= $field ?>" value="<?= e($$field) ?>" autocapitalize="off">
            </div>
<?php endforeach ?>
            <div class="checkbox col-sm-12">
                <label><input type="checkbox" name="anon" value="1"<?= $anon ? ' checked' : '' ?>> <?= I18n::h('test-anon') ?></label>
            </div>
        </div>
    </details>

    <div class="form-group for-own for-edit for-log">
        <label for="also"><?= I18n::h('test-also') ?></label>
        <input type="text" class="form-control rules" id="also" name="also" value="<?= e($also) ?>" placeholder="length(added_lines)" dir="ltr" autocapitalize="off" autocorrect="off" spellcheck="false">
    </div>

    <p class="buttons">
        <button type="submit" class="btn btn-primary"><?= I18n::h('test-button') ?></button>
        <button type="submit" class="btn btn-default" formaction="make.php"><?= I18n::h('to-make') ?></button>
        <button type="submit" class="btn btn-default" formaction="check.php"><?= I18n::h('make-check') ?></button>
    </p>
</form>

<div id="result">
<?php $message && alert(...$message) ?>
<?php if ($copy) : ?>
    <p><?= I18n::h('test-log-copy') ?> <a href="<?= e($copy) ?>"><?= I18n::h('test-log-open') ?></a></p>
<?php endif ?>

<?php if ($one) : ?>
<?php if ($edit) : ?>
    <p><?= $edit['url'] === '' ? e($edit['title']) : '<a href="' . e($edit['url']) . '">' . e($edit['title']) . '</a>' ?><?= $edit['user'] === '' ? '' : ' &middot; <bdi>' . e($edit['user']) . '</bdi>' ?><?= $edit['time'] === '' ? '' : ' &middot; ' . e(substr($edit['time'], 0, 10)) ?></p>
<?php endif ?>
<?php $one['error'] ? alert('danger', I18n::html($one['error'])) : alert($one['matched'] ? 'success' : 'info', '<strong>' . I18n::h($one['matched'] ? 'test-matches' : 'test-no-match') . '</strong>') ?>
<?php if ($one['also'] !== null) : ?>
    <p><code dir="ltr"><?= e($also) ?></code> = <bdi class="marked"><?= e($one['also'] === '' ? '""' : $one['also']) ?></bdi></p>
<?php endif ?>
    <div class="panel panel-default">
        <div class="panel-heading"><h2 class="panel-title"><?= I18n::h('test-details') ?></h2></div>
        <div class="details">
<?php if (count($one['parts']) > 1) : ?>
            <div class="checkbox decide"><label><input type="checkbox" class="decided"> <?= I18n::h('test-decided') ?></label></div>
<?php endif ?>
            <table class="table checks">
                <thead><tr><th><?= I18n::h('test-result') ?></th><th><?= I18n::h('test-check') ?></th><th><?= I18n::h('test-looked') ?></th></tr></thead>
                <tbody>
<?php $checks($one['parts']) ?>
                </tbody>
            </table>
        </div>
        <div class="panel-footer text-muted">
            <?= I18n::h('test-conditions', $one['conditions']) ?>
<?php if ($one['missing']) : ?>
            <br><?= I18n::h('test-missing', implode(', ', $one['missing'])) ?>
<?php endif ?>
<?php if (!isset($edit['log'])) : ?>
            <br><?= I18n::h('test-note') ?>
<?php endif ?>
        </div>
    </div>
<?php if ($one['diff'] && $on !== 'own') : ?>
    <h2><?= I18n::h('test-diff') ?></h2>
<?php difference(array_slice($one['diff'], 0, 3000)) ?>
<?php endif ?>
    <details>
        <summary><?= I18n::h('test-vars') ?></summary>
<?php foreach ($one['vars'] as $name => $vars) : ?>
        <div class="panel panel-default">
            <div class="panel-heading"><h3 class="panel-title"><?= I18n::h("vars-$name") ?></h3></div>
            <table class="table vars">
                <tbody>
<?php foreach ($vars['rows'] as $name => [$value, $note]) : ?>
                    <tr>
                        <th scope="row"><code><?= e($name) ?></code></th>
                        <td>
<?php if (mb_strlen($value) > 160 || substr_count($value, "\n") > 3) : ?>
                            <details><summary><bdi><?= e(mb_strimwidth(strtr($value, "\n", ' '), 0, 100, '…')) ?></bdi></summary><div class="marked"><bdi><?= e($value) ?></bdi></div></details>
<?php elseif ($value !== '') : ?>
                            <bdi class="marked"><?= e($value) ?></bdi>
<?php endif ?>
<?php if ($note !== '') : ?>
                            <small class="text-muted"><?= $value === '' ? I18n::html($note) : '(' . I18n::html($note) . ')' ?></small>
<?php endif ?>
                        </td>
                    </tr>
<?php endforeach ?>
                </tbody>
            </table>
<?php if ($vars['empty']) : ?>
            <div class="panel-footer text-muted"><?= I18n::h('test-vars-empty', implode(', ', $vars['empty'])) ?></div>
<?php endif ?>
        </div>
<?php endforeach ?>
    </details>
<?php endif ?>

<?php if ($many) : ?>
<?php
    $matched = $many['matched'];
    $undone = count(array_filter($matched, static fn ($edit) => $edit['undone']));
    $experienced = count(array_filter($matched, static fn ($edit) => ($edit['editcount'] ?? 0) > 500));
    $many['tested'] ? alert($matched ? 'success' : 'info', '<strong>' . I18n::h('test-many', count($matched), $many['tested']) . '</strong>'
        . ($matched && !isset($matched[0]['log']) ? '<br>' . I18n::h('test-undone', $undone) : '')
        . ($experienced ? ' ' . I18n::h('test-experienced', $experienced) : '')) : (!$many['errors'] && alert('info', I18n::h('test-none')));
    $many['errors'] && alert('danger', I18n::h('test-errors', $many['errors'], $many['error']));
?>
<?php $matched && $edits($matched) ?>
<?php if ($many['lost']) : ?>
    <h2><?= I18n::h('test-lost', count($many['lost'])) ?></h2>
<?php $edits($many['lost']) ?>
<?php elseif ($many['compared'] && $matched) : ?>
    <p><?= I18n::h('test-lost-none') ?></p>
<?php endif ?>
<?php if ($many['missed']) : ?>
    <details>
        <summary><?= I18n::h('test-missed', count($many['missed'])) ?></summary>
<?php $edits($many['missed']) ?>
    </details>
<?php endif ?>
<?php if ($many['rates']) : ?>
    <div class="panel panel-default">
        <div class="panel-heading"><h2 class="panel-title"><?= I18n::h('test-rates') ?></h2></div>
        <div class="panel-body">
            <p><?= I18n::h('test-rates-help') ?></p>
<?php $rates($many['rates']) ?>
            <p class="text-muted"><?= I18n::h('test-average', $many['conditions']) ?></p>
<?php if ($many['missing']) : ?>
            <p class="text-muted"><?= I18n::h('test-missing', implode(', ', $many['missing'])) ?></p>
<?php endif ?>
<?php if (!isset([...$matched, ...$many['lost']][0]['log'])) : ?>
            <p class="text-muted"><?= I18n::h('test-note') ?></p>
<?php endif ?>
        </div>
    </div>
<?php endif ?>
<?php endif ?>
</div>
