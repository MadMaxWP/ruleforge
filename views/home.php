<?php

use Ruleforge\I18n;

require_once __DIR__ . '/parts.php';
?>
<h1>ruleforge</h1>
<p><?= I18n::h('tagline') ?></p>
<hr>
<div class="panel panel-default">
    <div class="panel-heading"><h2 class="panel-title"><?= I18n::h('home-quick') ?></h2></div>
    <div class="panel-body">
        <form action="check.php" method="post">
            <div class="form-group">
                <label for="rules"><?= I18n::h('rules') ?></label>
                <textarea class="form-control rules" id="rules" name="rules" rows="6" dir="ltr" spellcheck="false" autocapitalize="off" autocorrect="off" placeholder="<?= I18n::h('rules-placeholder') ?>" required></textarea>
                <p class="help-block"><?= I18n::h('not-saved') ?></p>
            </div>
            <p><button type="submit" class="btn btn-primary"><?= I18n::h('check-button') ?></button></p>
        </form>
        <hr>
        <p><strong><?= I18n::h('home-load') ?></strong></p>
        <?php loader('check.php', '', '') ?>
    </div>
</div>
<div class="panel panel-default">
    <div class="panel-heading"><h2 class="panel-title"><?= I18n::h('home-tools') ?></h2></div>
    <table class="table">
        <tbody>
<?php foreach (['check', 'scan', 'test', 'compare', 'examples', 'reference', 'make', 'regex', 'help'] as $item) : ?>
            <tr><th scope="row"><a href="<?= $item ?>.php"><?= I18n::h("nav-$item") ?></a></th><td><?= I18n::h("home-$item") ?></td></tr>
<?php endforeach ?>
        </tbody>
    </table>
</div>
