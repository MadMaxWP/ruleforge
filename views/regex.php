<?php

use Ruleforge\I18n;

require __DIR__ . '/data.php';
?>
<h1><?= I18n::h('nav-regex') ?></h1>
<hr>
<p><?= I18n::h('home-regex') ?></p>
<noscript><p><?= I18n::h('js-needed') ?></p></noscript>
<div id="pattern" data-pattern="<?= e($pattern) ?>"></div>
