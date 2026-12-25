<?php

use Ruleforge\I18n;

require_once __DIR__ . '/parts.php';
?>
<h1><?= I18n::h('nav-compare') ?></h1>
<hr>
<form action="compare.php" method="post" class="busy">
    <div class="row">
<?php foreach (['a' => 'compare-first', 'b' => 'compare-second'] as $side => $title) : ?>
        <div class="col-md-6">
            <fieldset>
                <legend><?= I18n::h($title) ?></legend>
                <div class="row">
                    <div class="form-group col-xs-7">
                        <label for="wiki<?= $side ?>"><?= I18n::h('wiki') ?></label>
                        <input type="text" class="form-control clears" id="wiki<?= $side ?>" name="wiki<?= $side ?>" value="<?= e($sides[$side]['wiki']) ?>" data-clears="rules<?= $side ?>" data-with="id<?= $side ?>" placeholder="enwiki" autocapitalize="off" autocorrect="off" spellcheck="false">
                    </div>
                    <div class="form-group col-xs-5">
                        <label for="id<?= $side ?>"><?= I18n::h('filter-number') ?></label>
                        <input type="text" class="form-control clears" id="id<?= $side ?>" name="id<?= $side ?>" value="<?= e($sides[$side]['id']) ?>" data-clears="rules<?= $side ?>" autocapitalize="off">
                    </div>
                </div>
                <div class="form-group">
                    <label for="rules<?= $side ?>"><?= I18n::h('or-paste') ?></label>
                    <textarea class="form-control rules" id="rules<?= $side ?>" name="rules<?= $side ?>" rows="7" dir="ltr" spellcheck="false" autocapitalize="off" autocorrect="off"><?= e($sides[$side]['rules']) ?></textarea>
                </div>
            </fieldset>
        </div>
<?php endforeach ?>
    </div>
    <div class="checkbox"><label><input type="checkbox" name="tidy" value="1"<?= $tidy ? ' checked' : '' ?>> <?= I18n::h('compare-tidy') ?></label></div>
    <p class="buttons"><button type="submit" class="btn btn-primary"><?= I18n::h('compare-button') ?></button></p>

    <h2><?= I18n::h('compare-move') ?></h2>
    <div class="form-group">
        <label for="to"><?= I18n::h('compare-move-to') ?></label>
        <div class="input-group">
            <input type="text" class="form-control" id="to" name="to" value="<?= e($to) ?>" placeholder="<?= I18n::h('wiki-placeholder') ?>" autocapitalize="off" autocorrect="off" spellcheck="false">
            <span class="input-group-btn"><button type="submit" class="btn btn-default"><?= I18n::h('compare-move-check') ?></button></span>
        </div>
    </div>
</form>
<?php foreach ($messages as $message) : alert(...$message); endforeach ?>
<?php $same && alert('success', I18n::h($same)) ?>
<?php if ($lines) : ?>
<h2><?= I18n::h('compare-diff') ?></h2>
<?php difference($lines, false, true) ?>
<?php endif ?>
<?php if ($notes !== null) : ?>
<?php if ($notes) : ?>
<div class="panel panel-default">
    <div class="panel-heading"><h2 class="panel-title"><?= e($target->host) ?></h2></div>
    <ul class="list-group">
<?php foreach ($notes as $note) : ?>
        <li class="list-group-item"><?= I18n::html($note) ?></li>
<?php endforeach ?>
    </ul>
</div>
<?php else : alert('success', I18n::h('compare-move-good', $target->host)); endif ?>
<?php endif ?>
