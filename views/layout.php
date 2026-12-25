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
    <link rel="stylesheet" href="<?= $static ?>/twitter-bootstrap/3.2.0/css/bootstrap-theme.min.css">
    <link rel="stylesheet" href="style.css">
    <link rel="icon" href="icon.svg" type="image/svg+xml">
</head>
<body>
    <nav class="navbar navbar-default navbar-static-top">
        <div class="container">
            <div class="navbar-header">
                <button type="button" class="navbar-toggle collapsed" data-toggle="collapse" data-target="#menu" aria-expanded="false">
                    <span class="sr-only"><?= I18n::h('menu') ?></span>
                    <span class="icon-bar"></span><span class="icon-bar"></span><span class="icon-bar"></span>
                </button>
                <a class="navbar-brand" href="./"><svg viewBox="0 0 32 32" width="20" height="20" aria-hidden="true"><path fill="currentColor" d="M4 2h24l-9 11v5h-6v-5zM1 21h28v4h-7v2l3 3H9l3-3v-2C6 25 2 24 1 21z"/></svg> ruleforge</a>
            </div>
            <button type="button" class="btn btn-default navbar-btn theme-button" title="<?= I18n::h('theme') ?>" aria-label="<?= I18n::h('theme') ?>"><svg viewBox="0 0 16 16" width="14" height="14" aria-hidden="true"><path fill="currentColor" d="M8 0a8 8 0 1 0 0 16A8 8 0 0 0 8 0zm0 14V2a6 6 0 0 1 0 12z"/></svg></button>
            <div class="collapse navbar-collapse" id="menu">
                <ul class="nav navbar-nav">
<?php foreach ($menu as $item) : ?>
                    <li<?= $name === $item ? ' class="active"' : '' ?>><a href="<?= $item ?>.php"><?= I18n::h("nav-$item") ?></a></li>
<?php endforeach ?>
                </ul>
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
