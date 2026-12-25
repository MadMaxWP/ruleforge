<?php

use Ruleforge\I18n;

require_once __DIR__ . '/parts.php';
?>
<h1>ruleforge</h1>
<p><?= I18n::h('tagline') ?></p>
<hr>
<div class="panel panel-default">
    <div class="panel-heading"><h2 class="panel-title"><?= I18n::h('home-quick') ?></h2></div>
    <div class="panel-body"><?php loader('check.php', '', '') ?></div>
</div>
<div class="panel panel-default">
    <div class="panel-heading"><h2 class="panel-title"><?= I18n::h('home-tools') ?></h2></div>
    <table class="table">
        <tbody>
<?php foreach (['examples', 'make', 'check', 'test', 'scan', 'regex', 'compare', 'reference', 'help'] as $item) : ?>
            <tr><th scope="row"><a href="<?= $item ?>.php"><?= I18n::h("nav-$item") ?></a></th><td><?= I18n::h("home-$item") ?></td></tr>
<?php endforeach ?>
        </tbody>
    </table>
</div>
