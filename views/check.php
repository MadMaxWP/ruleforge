<?php

use Ruleforge\Diff;
use Ruleforge\I18n;

require_once __DIR__ . '/parts.php';

$levels = ['error' => 'danger', 'warning' => 'warning', 'hint' => 'info'];
?>
<h1><?= I18n::h('nav-check') ?></h1>
<hr>
<?php loader('check.php', $wiki, $id) ?>

<?php if ($code === '') : ?>
<p class="text-muted"><?= I18n::h('examples-none') ?> <a href="examples.php"><?= I18n::h('nav-examples') ?></a></p>
<?php endif ?>
<?php source($source, $last) ?>
<form action="check.php" method="post" id="check">
<?php keep($source) ?>
    <div class="form-group">
        <label for="rules"><?= I18n::h('rules') ?></label>
        <textarea class="form-control rules" id="rules" name="rules" rows="<?= min(22, max(8, substr_count($code, "\n") + 2)) ?>" dir="ltr" spellcheck="false" autocapitalize="off" autocorrect="off" placeholder="<?= I18n::h('rules-placeholder') ?>"><?= e($code) ?></textarea>
        <p class="help-block"><?= I18n::h('not-saved') ?></p>
    </div>
    <p class="buttons">
        <button type="submit" class="btn btn-primary"><?= I18n::h('check-button') ?></button>
<?php if ($readable) : ?>
        <button type="submit" class="btn btn-default" name="do" value="tidy" title="<?= I18n::h('tidy-note') ?>"><?= I18n::h('tidy') ?></button>
        <button type="submit" class="btn btn-default" formaction="make.php"><?= I18n::h('to-make') ?></button>
        <button type="submit" class="btn btn-default" formaction="test.php"><?= I18n::h('to-test') ?></button>
<?php endif ?>
<?php if ($source && $source['changed']) : ?>
        <button type="submit" class="btn btn-default" formaction="compare.php"><?= I18n::h('source-compare') ?></button>
<?php endif ?>
        <button type="button" class="btn btn-default copy" data-copy="rules"><?= I18n::h('copy') ?></button>
    </p>

<?php $message && alert(...$message) ?>

<?php if ($before !== null) : ?>
    <div class="panel panel-default" id="changes">
        <div class="panel-heading"><h2 class="panel-title"><?= I18n::h('changes') ?></h2></div>
        <div class="panel-body">
<?php difference(Diff::lines(rtrim($before), rtrim($code))) ?>
            <input type="hidden" name="before" value="<?= e($before) ?>">
            <button type="submit" class="btn btn-default" name="do" value="undo"><?= I18n::h('undo') ?></button>
        </div>
    </div>
<?php endif ?>

<?php if ($problems !== null) : ?>
    <div class="panel panel-default" id="problems">
        <div class="panel-heading"><h2 class="panel-title"><?= $problems ? I18n::h('check-count', count($problems)) : I18n::h('check-good') ?></h2></div>
<?php if ($problems) : ?>
        <ul class="list-group">
<?php foreach ($problems as $i => $problem) : ?>
            <li class="list-group-item problem">
                <div>
                    <span class="label label-<?= $levels[$problem['level']] ?>"><?= I18n::h('level-' . $problem['level']) ?></span>
                    <a href="#rules" class="goto" data-line="<?= $problem['line'] ?>"><?= I18n::h('line', $problem['line']) ?></a>
                    <p><?= I18n::html($problem['text']) ?></p>
<?php if ($problem['fix']) : ?>
                    <?php edits($code, $problem['fix']['edits']) ?>
<?php endif ?>
                </div>
<?php if ($problem['fix']) : ?>
                <div class="fixes">
                    <button type="submit" class="btn btn-default btn-sm" name="do" value="fix-<?= $i ?>"><?= I18n::h($problem['fix']['safe'] ? 'check-fix' : 'check-fix-changes') ?></button>
<?php if (!$problem['fix']['safe'] && $readable) : ?>
                    <button type="submit" class="btn btn-default btn-sm" formaction="try.php" name="try" value="<?= $i ?>"><?= I18n::h('try-button') ?></button>
<?php endif ?>
                </div>
<?php endif ?>
            </li>
<?php endforeach ?>
        </ul>
<?php if (array_filter($problems, static fn ($problem) => $problem['level'] !== 'error')) : ?>
        <div class="panel-body text-muted"><?= I18n::h('check-note') ?></div>
<?php endif ?>
<?php if (count(array_filter($problems, static fn ($problem) => $problem['fix'] && $problem['fix']['safe'])) > 1) : ?>
        <div class="panel-footer">
            <button type="submit" class="btn btn-primary" name="do" value="all"><?= I18n::h('check-fix-all') ?></button>
            <span class="text-muted"><?= I18n::h('check-fix-note') ?></span>
        </div>
<?php endif ?>
<?php endif ?>
    </div>
<?php endif ?>

<?php if ($everywhere) : ?>
    <div class="panel panel-default">
        <div class="panel-heading"><h2 class="panel-title"><?= I18n::h('global-title') ?></h2></div>
        <ul class="list-group">
<?php foreach ($everywhere as $note) : ?>
            <li class="list-group-item"><?= I18n::html($note) ?></li>
<?php endforeach ?>
        </ul>
    </div>
<?php endif ?>

<?php if ($readable) : ?>
    <div class="panel panel-default">
        <div class="panel-heading"><h2 class="panel-title"><?= I18n::h('words-title') ?></h2></div>
        <div class="panel-body"><?php words($code) ?></div>
    </div>

    <div class="panel panel-default">
        <div class="panel-heading"><h2 class="panel-title"><?= I18n::h('light-title') ?></h2></div>
        <div class="panel-body">
<?php if ($light['notes']) : ?>
            <ul>
<?php foreach ($light['notes'] as $note) : ?>
                <li><?= I18n::h($note) ?></li>
<?php endforeach ?>
                <li><?= I18n::h('light-same') ?></li>
            </ul>
<?php difference(Diff::lines($code, $light['code']), true) ?>
            <button type="submit" class="btn btn-default" name="do" value="light"><?= I18n::h('light-use') ?></button>
<?php else : ?>
            <p><?= I18n::h('light-good') ?></p>
<?php endif ?>
        </div>
        <div class="table-responsive">
            <table class="table">
                <thead><tr><th></th><th><?= I18n::h('light-before') ?></th><?php if ($light['notes']) : ?><th><?= I18n::h('light-after') ?></th><?php endif ?></tr></thead>
                <tbody>
<?php foreach (['least' => 'light-first', 'most' => 'light-most', 'first' => 'light-heavy'] as $key => $title) : ?>
                    <tr>
                        <th scope="row"><?= I18n::h($title) ?></th>
<?php foreach ($light['notes'] ? ['before', 'after'] : ['before'] as $side) : ?>
                        <td><?= $key === 'first' ? I18n::h('cost-' . $light[$side][$key]) : $light[$side][$key] ?></td>
<?php endforeach ?>
                    </tr>
<?php endforeach ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif ?>
</form>
