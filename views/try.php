<?php

use Ruleforge\I18n;

require_once __DIR__ . '/parts.php';
?>
<h1><?= I18n::h('try-title') ?></h1>
<hr>
<?php source($source) ?>
<?php $message && alert(...$message) ?>
<?php if (!$problem) : ?>
<?php !$message && alert('info', I18n::h('try-none')) ?>
<p><a href="check.php"><?= I18n::h('nav-check') ?></a></p>
<?php else : ?>
<form action="try.php" method="post">
    <input type="hidden" name="rules" value="<?= e($code) ?>">
    <input type="hidden" name="try" value="<?= $number ?>">
<?php keep($source) ?>
    <div class="panel panel-default">
        <div class="panel-body">
            <p><?= I18n::html($problem['text']) ?></p>
            <?php edits($code, $problem['fix']['edits']) ?>
        </div>
    </div>
    <div class="row">
        <div class="form-group col-sm-4">
            <label for="on-wiki"><?= I18n::h('wiki') ?></label>
            <div class="input-group">
                <input type="text" class="form-control" id="on-wiki" name="on-wiki" value="<?= e($wiki) ?>" autocapitalize="off" autocorrect="off" spellcheck="false">
                <span class="input-group-btn"><button type="submit" class="btn btn-default"><?= I18n::h('test-button') ?></button></span>
            </div>
        </div>
    </div>
    <p class="buttons">
        <button type="submit" class="btn btn-primary" formaction="check.php" name="do" value="fix-<?= $number ?>"><?= I18n::h('try-use') ?></button>
        <button type="submit" class="btn btn-default" formaction="check.php"><?= I18n::h('try-back') ?></button>
    </p>
</form>
<?php if ($result) : ?>
<?php if (!$result['tested']) : ?>
<?php alert('info', I18n::h('test-none')) ?>
<?php else : ?>
<p><?= I18n::h($hits ? 'try-on-hits' : 'try-on', $result['tested'], $hits) ?></p>
<table class="table">
    <thead><tr><th><?= I18n::h('try-matches') ?></th><th><?= I18n::h('light-before') ?></th><th><?= I18n::h('light-after') ?></th></tr></thead>
    <tbody>
        <tr><th scope="row"><?= I18n::h('try-whole') ?></th><td><?= $result['whole'][0] ?></td><td><?= $result['whole'][1] ?></td></tr>
<?php foreach ($result['checks'] as $check) : ?>
        <tr><td><code dir="ltr"><?= e(mb_strimwidth($check['after'], 0, 300, '…')) ?></code></td><td><?= $check['counts'][0] ?></td><td><?= $check['counts'][1] ?></td></tr>
<?php endforeach ?>
    </tbody>
</table>
<?php !$result['new'] && !$result['lost'] && !$result['only'] && alert('info', I18n::h('try-same')) ?>
<?php foreach (['new', 'lost', 'only'] as $kind) : ?>
<?php if ($result[$kind]) : ?>
<h2><?= I18n::h("try-$kind", count($result[$kind])) ?></h2>
<?php matches($result[$kind], false) ?>
<?php endif ?>
<?php endforeach ?>
<?php if ($result['missing']) : ?>
<p class="text-muted"><?= I18n::h('test-missing', implode(', ', $result['missing'])) ?></p>
<?php endif ?>
<?php endif ?>
<?php endif ?>
<?php endif ?>
