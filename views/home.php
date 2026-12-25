<?php

use Ruleforge\I18n;

require_once __DIR__ . '/parts.php';
?>
<h1 class="hero"><img src="icon.svg" alt="" width="56" height="56"> ruleforge</h1>
<p class="lead"><?= I18n::h('tagline') ?></p>
<div class="list-group">
<?php foreach (['make', 'check', 'test', 'scan', 'regex', 'compare', 'reference'] as $item) : ?>
    <a class="list-group-item" href="<?= $item ?>.php">
        <h2 class="list-group-item-heading"><?= I18n::h("nav-$item") ?></h2>
        <p class="list-group-item-text"><?= I18n::h("home-$item") ?></p>
    </a>
<?php endforeach ?>
</div>
<h2><?= I18n::h('home-quick') ?></h2>
<?php loader('check.php', '', '') ?>
