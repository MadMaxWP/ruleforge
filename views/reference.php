<?php

use Ruleforge\Catalog;
use Ruleforge\Evaluator;
use Ruleforge\Explain;
use Ruleforge\Filter;
use Ruleforge\I18n;
use Ruleforge\Tokenizer;

$variables = Catalog::variables();
ksort($variables);
$usage = [
    'count' => 'count(word, text)', 'rcount' => 'rcount(pattern, text)', 'ircount' => 'ircount(pattern, text)', 'get_matches' => 'get_matches(pattern, text)',
    'ip_in_range' => 'ip_in_range(ip, range)', 'ip_in_ranges' => 'ip_in_ranges(ip, range, range...)', 'substr' => 'substr(text, start, length)',
    'strpos' => 'strpos(text, word, start)', 'str_replace' => 'str_replace(text, old, new)', 'str_replace_regexp' => 'str_replace_regexp(text, pattern, new)',
    'set' => 'set("name", value)', 'set_var' => 'set_var("name", value)', 'equals_to_any' => 'equals_to_any(value, value, value...)',
];
$signs = [
    '&' => ['and', 'user_age < 3600 & page_namespace == 0'], '|' => ['or', 'page_namespace == 0 | page_namespace == 2'], '!' => ['not', '!("sysop" in user_groups)'],
    '( )' => ['brackets', '(page_namespace == 0 | page_namespace == 2) & user_age < 3600'],
    '==  !=' => ['equal', 'action != "move"'], '===  !==' => ['strict', 'page_namespace === 0'], '<  >  <=  >=' => ['less', 'user_editcount <= 10'],
    'in' => ['in', '"spam" in summary'], 'contains' => ['contains', 'summary contains "spam"'], 'like' => ['like', 'page_title like "List of *"'],
    'rlike' => ['rlike', 'summary rlike "[0-9]{5}"'], 'irlike' => ['irlike', 'summary irlike "spam|scam"'],
    '+  -  *  /  %  **' => ['math', 'new_size > old_size * 2'], '[ ]' => ['list', 'get_matches("(\\d+) (\\w+)", summary)[1] == "5"'],
    ':=' => ['set', "words := \"spam|scam\";\nadded_lines irlike words"], ';' => ['steps', "a := page_namespace == 0;\nb := user_age < 3600;\na & b"],
    'if then else end' => ['if', "if page_namespace == 0 then\n\tuser_age < 3600\nelse\n\tuser_blocked\nend"], '/* */' => ['comment', '/* new users only */ user_age < 3600'],
];
$calls = json_decode(file_get_contents(__DIR__ . '/../data/examples.json'), true)['functions'];
$result = static function (string $code): string {
    $value = (new Evaluator([]))->run((new Filter($code))->root)->native();
    return is_array($value) ? '[' . implode(', ', array_map(static fn ($item) => Tokenizer::quote((string)$item), $value)) . ']' : (is_string($value) ? Tokenizer::quote($value) : var_export($value, true));
};
?>
<h1><?= I18n::h('nav-reference') ?></h1>
<hr>
<div class="form-group">
    <label for="search"><?= I18n::h('reference-search') ?></label>
    <input type="search" class="form-control" id="search" autocapitalize="off" autocorrect="off" spellcheck="false">
</div>
<p id="nothing" class="hidden"><?= I18n::h('reference-none') ?></p>

<h2><?= I18n::h('reference-variables') ?></h2>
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
        <br><code class="sample" dir="ltr"><?= e(Catalog::example($variable['name'])) ?></code>
    </li>
<?php endforeach ?>
</ul>

<h2><?= I18n::h('reference-functions') ?></h2>
<ul class="list-group searchable">
<?php foreach (Evaluator::ARGS as $function => [$least, $most]) : ?>
    <li class="list-group-item">
        <code><?= e($usage[$function] ?? $function . ($most === INF ? '(text, word, word...)' : '(text)')) ?></code>
        <br><?= I18n::h("func-$function", '`' . (str_contains($usage[$function] ?? '', '(ip') ? 'ip' : (preg_match('/\("?(\w+)/', $usage[$function] ?? '(text', $m) ? $m[1] : 'text')) . '`', '`' . (preg_match('/, (\w+)/', $usage[$function] ?? '', $m) ? $m[1] : 'text') . '`', '`' . (preg_match('/, \w+, (\w+)/', $usage[$function] ?? '', $m) ? $m[1] : '') . '`') ?>
<?php if (isset($calls[$function]) && !str_starts_with($function, 'set')) : ?>
        <br><code class="sample" dir="ltr"><?= e($calls[$function]) ?></code> <?= I18n::h('reference-gives') ?> <code dir="ltr"><?= e($result($calls[$function])) ?></code>
<?php elseif (isset($calls[$function])) : ?>
        <br><code class="sample" dir="ltr"><?= e($calls[$function]) ?></code>
<?php endif ?>
    </li>
<?php endforeach ?>
</ul>

<h2><?= I18n::h('reference-operators') ?></h2>
<ul class="list-group searchable">
<?php foreach ($signs as $sign => [$text, $example]) : ?>
    <li class="list-group-item">
        <code><?= e($sign) ?></code>
        <br><?= I18n::h("sign-$text") ?>
        <br><code class="sample" dir="ltr"><?= e($example) ?></code>
    </li>
<?php endforeach ?>
</ul>

<h2><?= I18n::h('reference-old') ?></h2>
<ul class="list-group searchable">
<?php foreach (Catalog::deprecated() as $old => $new) : ?>
    <li class="list-group-item"><code><?= e($old) ?></code> <?= I18n::h('reference-now', $new) ?></li>
<?php endforeach ?>
<?php foreach (['old_text', 'old_html', 'minor_edit'] as $old) : ?>
    <li class="list-group-item"><code><?= $old ?></code> <span class="label label-danger"><?= I18n::h('reference-gone') ?></span></li>
<?php endforeach ?>
</ul>
