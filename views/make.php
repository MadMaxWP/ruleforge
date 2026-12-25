<?php

use Ruleforge\I18n;

require_once __DIR__ . '/parts.php';
require __DIR__ . '/data.php';
?>
<h1><?= I18n::h('nav-make') ?></h1>
<hr>
<noscript><p><?= I18n::h('js-needed') ?></p></noscript>

<?php $message && alert(...$message) ?>
<?php if (!$form) : ?>
<div class="form-group">
    <label for="template"><?= I18n::h('make-start') ?></label>
    <select class="form-control" id="template"><option value=""><?= I18n::h('make-blank') ?></option></select>
</div>
<details<?= $message ? ' open' : '' ?>>
    <summary><?= I18n::h('make-load') ?></summary>
<?php loader('make.php', $wiki, $id) ?>
</details>
<?php endif ?>
<?php source($source) ?>
<?php if ($form && $form['notes']) : alert('warning', I18n::h('make-notes-lost')); endif ?>

<h2><?= I18n::h('make-when') ?></h2>
<div id="setup"></div>
<div id="form"></div>

<h2><?= I18n::h('make-then') ?></h2>
<ul id="then" class="list-group"></ul>

<h2><?= I18n::h('make-result') ?></h2>
<div id="empty" class="alert alert-info"><?= I18n::h('make-empty') ?></div>
<div id="output" class="hidden">
    <div id="notes"></div>
    <div class="panel panel-default">
        <div class="panel-heading"><h3 class="panel-title"><?= I18n::h('make-words') ?></h3></div>
        <div class="panel-body" id="words"></div>
    </div>
    <div class="panel panel-default">
        <div class="panel-heading"><h3 class="panel-title"><?= I18n::h('make-code') ?></h3></div>
        <div class="panel-body">
            <div class="code">
                <button type="button" class="btn btn-default btn-sm copy" data-copy="code"><?= I18n::h('copy') ?></button>
                <pre id="code" dir="ltr"></pre>
            </div>
            <form method="post" action="check.php" class="buttons">
                <input type="hidden" name="rules" id="rules">
                <?php keep($source) ?>
                <button type="submit" class="btn btn-default"><?= I18n::h('make-check') ?></button>
                <button type="submit" class="btn btn-default" formaction="test.php"><?= I18n::h('make-test') ?></button>
            </form>
        </div>
    </div>
    <div class="panel panel-default">
        <div class="panel-heading"><h3 class="panel-title"><?= I18n::h('make-import') ?></h3></div>
        <div class="panel-body">
            <div class="form-group">
                <label for="name"><?= I18n::h('make-name') ?></label>
                <input type="text" class="form-control" id="name" value="<?= e($filter) ?>" placeholder="<?= I18n::h('make-name-placeholder') ?>" maxlength="200">
            </div>
            <div class="checkbox"><label><input type="checkbox" id="global"<?= $source['global'] ?? false ? ' checked' : '' ?>> <?= I18n::h('make-global') ?></label></div>
            <ul id="everywhere"></ul>
            <p><?= I18n::h('make-import-help') ?></p>
            <div class="form-group">
                <textarea class="form-control rules" id="import" rows="4" dir="ltr" readonly aria-label="<?= I18n::h('make-import') ?>"></textarea>
            </div>
            <button type="button" class="btn btn-primary copy" data-copy="import"><?= I18n::h('make-import-copy') ?></button>
        </div>
    </div>
</div>
