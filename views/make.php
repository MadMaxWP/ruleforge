<?php

use Ruleforge\I18n;

require __DIR__ . '/data.php';
?>
<h1><?= I18n::h('nav-make') ?></h1>
<noscript><p><?= I18n::h('js-needed') ?></p></noscript>

<div class="form-group">
    <label for="template"><?= I18n::h('make-start') ?></label>
    <select class="form-control" id="template"><option value=""><?= I18n::h('make-blank') ?></option></select>
</div>

<h2 class="h3"><?= I18n::h('make-when') ?></h2>
<div id="form"></div>

<h2 class="h3"><?= I18n::h('make-then') ?></h2>
<div id="then"></div>

<h2 class="h3"><?= I18n::h('make-result') ?></h2>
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
                <button type="button" class="btn btn-default btn-xs copy" data-copy="code"><?= I18n::h('copy') ?></button>
                <pre id="code" dir="ltr"></pre>
            </div>
            <form method="post" action="check.php" class="buttons">
                <input type="hidden" name="rules" id="rules">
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
                <input type="text" class="form-control" id="name" placeholder="<?= I18n::h('make-name-placeholder') ?>" maxlength="200">
            </div>
            <p><?= I18n::h('make-import-help') ?></p>
            <textarea class="form-control rules" id="import" rows="4" dir="ltr" readonly aria-label="<?= I18n::h('make-import') ?>"></textarea>
            <br>
            <button type="button" class="btn btn-primary copy" data-copy="import"><?= I18n::h('make-import-copy') ?></button>
        </div>
    </div>
</div>
