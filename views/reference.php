<?php

use Ruleforge\Catalog;
use Ruleforge\Evaluator;
use Ruleforge\Explain;
use Ruleforge\I18n;

$variables = Catalog::variables();
ksort($variables);
$usage = [
    'count' => 'count(word, text)', 'rcount' => 'rcount(pattern, text)', 'ircount' => 'ircount(pattern, text)', 'get_matches' => 'get_matches(pattern, text)',
    'ip_in_range' => 'ip_in_range(ip, range)', 'ip_in_ranges' => 'ip_in_ranges(ip, range, range...)', 'substr' => 'substr(text, start, length)',
    'strpos' => 'strpos(text, word, start)', 'str_replace' => 'str_replace(text, old, new)', 'str_replace_regexp' => 'str_replace_regexp(text, pattern, new)',
    'set' => 'set("name", value)', 'set_var' => 'set_var("name", value)', 'equals_to_any' => 'equals_to_any(value, value, value...)',
];
$signs = [
    '&' => 'and', '|' => 'or', '!' => 'not', '==' => 'equal', '===' => 'strict', '< >' => 'less', 'in' => 'in', 'contains' => 'contains',
    'like' => 'like', 'rlike' => 'rlike', 'irlike' => 'irlike', 'name := value' => 'set', 'if a then b else c end' => 'if', '/* note */' => 'comment',
];
?>
<h1><?= I18n::h('nav-reference') ?></h1>
<div class="form-group">
    <label for="search"><?= I18n::h('reference-search') ?></label>
    <input type="search" class="form-control" id="search" autocapitalize="off" autocorrect="off" spellcheck="false">
</div>
<p id="nothing" class="hidden"><?= I18n::h('reference-none') ?></p>

<h2 class="h3"><?= I18n::h('reference-variables') ?></h2>
<ul class="list-group searchable">
<?php foreach ($variables as $variable) : ?>
    <li class="list-group-item">
        <code><?= e($variable['name']) ?></code>
<?php if ($variable['cost'] >= Catalog::HEAVY) : ?>
        <span class="label label-warning"><?= I18n::h('reference-heavy') ?></span>
<?php endif ?>
<?php if ($variable['protected'] ?? false) : ?>
        <span class="label label-info"><?= I18n::h('reference-protected') ?></span>
<?php endif ?>
        <br><?= e(Explain::variable($variable['name'])) ?>
        <br><small class="text-muted"><?= I18n::h('type-' . $variable['type']) ?><?php
        if ($variable['actions']) {
            echo ' &middot; ' . I18n::h('reference-only', implode(', ', $variable['actions']));
        }
        if (isset($variable['extension'])) {
            echo ' &middot; ' . I18n::h('reference-needs', $variable['extension']);
        }
        ?></small>
    </li>
<?php endforeach ?>
</ul>

<h2 class="h3"><?= I18n::h('reference-functions') ?></h2>
<ul class="list-group searchable">
<?php foreach (Evaluator::ARGS as $function => [$least, $most]) : ?>
    <li class="list-group-item">
        <code><?= e($usage[$function] ?? $function . ($most === INF ? '(text, word, word...)' : '(text)')) ?></code>
        <br><?= I18n::h("func-$function", '`' . (str_contains($usage[$function] ?? '', '(ip') ? 'ip' : (preg_match('/\("?(\w+)/', $usage[$function] ?? '(text', $m) ? $m[1] : 'text')) . '`', '`' . (preg_match('/, (\w+)/', $usage[$function] ?? '', $m) ? $m[1] : 'text') . '`', '`' . (preg_match('/, \w+, (\w+)/', $usage[$function] ?? '', $m) ? $m[1] : '') . '`') ?>
    </li>
<?php endforeach ?>
</ul>

<h2 class="h3"><?= I18n::h('reference-operators') ?></h2>
<ul class="list-group searchable">
<?php foreach ($signs as $sign => $text) : ?>
    <li class="list-group-item"><code><?= e($sign) ?></code><br><?= I18n::h("sign-$text") ?></li>
<?php endforeach ?>
</ul>

<h2 class="h3"><?= I18n::h('reference-old') ?></h2>
<ul class="list-group searchable">
<?php foreach (Catalog::deprecated() as $old => $new) : ?>
    <li class="list-group-item"><code><?= e($old) ?></code> <?= I18n::h('reference-now', $new) ?></li>
<?php endforeach ?>
<?php foreach (['old_text', 'old_html', 'minor_edit'] as $old) : ?>
    <li class="list-group-item"><code><?= $old ?></code> <span class="label label-danger"><?= I18n::h('reference-gone') ?></span></li>
<?php endforeach ?>
</ul>
