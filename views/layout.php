<?php

use Ruleforge\I18n;

$menu = ['make', 'check', 'test', 'scan', 'regex', 'compare', 'reference'];
$static = 'https://tools-static.wmflabs.org/cdnjs/ajax/libs';
$languages = I18n::languages();
?>
<!DOCTYPE html>
<html lang="<?= e(I18n::language()) ?>" dir="<?= I18n::direction() ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <title><?= e($title === '' ? 'ruleforge' : "$title - ruleforge") ?></title>
    <meta name="description" content="<?= I18n::h('tagline') ?>">
    <script src="theme.js"></script>
    <link rel="stylesheet" href="<?= $static ?>/twitter-bootstrap/3.3.7/css/bootstrap.min.css">
    <link rel="stylesheet" href="style.css">
    <link rel="icon" href="icon.svg" type="image/svg+xml">
    <meta name="theme-color" content="#23527c">
</head>
<body>
    <nav class="navbar navbar-default navbar-static-top">
        <div class="container">
            <div class="navbar-header">
                <button type="button" class="navbar-toggle collapsed" data-toggle="collapse" data-target="#menu" aria-expanded="false">
                    <span class="sr-only"><?= I18n::h('menu') ?></span>
                    <span class="icon-bar"></span><span class="icon-bar"></span><span class="icon-bar"></span>
                </button>
                <button type="button" class="btn btn-default navbar-btn theme-button visible-xs-inline-block" title="<?= I18n::h('theme') ?>" aria-label="<?= I18n::h('theme') ?>">&#9681;</button>
                <a class="navbar-brand" href="./"><img src="icon.svg" alt="" width="28" height="28"> ruleforge</a>
            </div>
            <div class="collapse navbar-collapse" id="menu">
                <ul class="nav navbar-nav">
<?php foreach ($menu as $item) : ?>
                    <li<?= $name === $item ? ' class="active"' : '' ?>><a href="<?= $item ?>.php"><?= I18n::h("nav-$item") ?></a></li>
<?php endforeach ?>
                </ul>
                <button type="button" class="btn btn-default navbar-btn navbar-right theme-button hidden-xs" title="<?= I18n::h('theme') ?>" aria-label="<?= I18n::h('theme') ?>">&#9681;</button>
            </div>
        </div>
    </nav>
    <main class="container">
<?= $content ?>
    </main>
    <footer class="container text-center text-muted">
        <hr>
        <p><?= str_replace('$1', '<a href="https://meta.wikimedia.org/wiki/User:Max">Max</a>', e(I18n::all()['footer-by'])) ?></p>
        <p>
            <a href="https://github.com/MadMaxWP/ruleforge"><?= I18n::h('footer-source') ?></a> &middot;
            <a href="https://github.com/MadMaxWP/ruleforge/issues"><?= I18n::h('footer-issues') ?></a>
<?php if (count($languages) > 1) : ?>
<?php foreach ($languages as $language) : ?>
            &middot; <a href="?uselang=<?= e($language) ?>" lang="<?= e($language) ?>"><?= e(class_exists('Locale') ? Locale::getDisplayLanguage($language, $language) : $language) ?></a>
<?php endforeach ?>
<?php endif ?>
        </p>
    </footer>
    <script src="<?= $static ?>/jquery/3.7.1/jquery.min.js"></script>
    <script src="<?= $static ?>/twitter-bootstrap/3.3.7/js/bootstrap.min.js"></script>
    <script src="app.js"></script>
<?php foreach ($scripts ?? [] as $script) : ?>
    <script src="<?= $script ?>"></script>
<?php endforeach ?>
</body>
</html>
