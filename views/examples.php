<?php

use Ruleforge\I18n;
use Ruleforge\Tester;

require_once __DIR__ . '/parts.php';

// the interesting bit of a made up edit
$short = static function (array $edit): string {
    $lines = Tester::own($edit);
    $text = match ($edit['action'] ?? 'edit') {
        'createaccount' => $edit['user'],
        'move' => I18n::t('action-move'),
        default => '',
    };
    foreach ($text === '' ? ['+' => 'added_lines', '-' => 'removed_lines'] : [] as $sign => $name) {
        $line = array_values(array_filter($lines[$name], static fn ($line) => $line !== ''))[0] ?? '';
        $text .= $line === '' ? '' : ($text === '' ? '' : ' ') . $sign . ' ' . mb_strimwidth($line, 0, 60, '…');
    }
    return $text;
};
?>
<h1><?= I18n::h('nav-examples') ?></h1>
<hr>
<p><?= I18n::h('examples-intro') ?></p>
<?php foreach ($groups as $group => $examples) : ?>
<h2><?= I18n::h("examples-$group") ?></h2>
<ul class="list-group">
<?php foreach ($examples as $name => $example) : ?>
    <li class="list-group-item" id="<?= $name ?>">
        <details>
            <summary><strong><?= I18n::h("template-$name") ?></strong></summary>
            <div class="example">
<?php words($example['rules']) ?>
<?php code($example['rules'], "rules-$name") ?>
<?php foreach (['yes', 'no'] as $side) : ?>
<?php if (isset($example[$side]) && $short($example[$side]) !== '') : ?>
                <p><span class="label label-<?= $side === 'yes' ? 'success' : 'default' ?>"><?= I18n::h("examples-$side") ?></span> <code dir="auto"><?= e($short($example[$side])) ?></code></p>
<?php endif ?>
<?php endforeach ?>
                <form method="post" action="test.php#result" class="buttons">
                    <input type="hidden" name="rules" value="<?= e($example['rules']) ?>">
                    <input type="hidden" name="on" value="own">
                    <a class="btn btn-default" href="make.php?template=<?= $name ?>"><?= I18n::h('to-make') ?></a>
<?php if (isset($example['yes'])) : ?>
                    <input type="hidden" name="run" value="1">
<?php foreach ($example['yes'] as $field => $value) : ?>
                    <input type="hidden" name="<?= e($field) ?>" value="<?= e($value) ?>">
<?php endforeach ?>
<?php endif ?>
                    <button type="submit" class="btn btn-default"><?= I18n::h('to-test') ?></button>
                    <button type="submit" class="btn btn-default" formaction="check.php"><?= I18n::h('make-check') ?></button>
                </form>
            </div>
        </details>
    </li>
<?php endforeach ?>
</ul>
<?php endforeach ?>
