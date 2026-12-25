<?php

use Ruleforge\I18n;

$menu = ['examples', 'make', 'check', 'test', 'scan', 'regex', 'compare', 'reference', 'help'];
$static = 'https://tools-static.wmflabs.org/cdnjs/ajax/libs';
$languages = I18n::languages();
$named = static fn ($code) => class_exists('Locale') ? Locale::getDisplayLanguage($code, $code) : $code;
?>
<!DOCTYPE html>
<html lang="<?= e(I18n::language()) ?>" dir="<?= I18n::direction() ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <title><?= e($title === '' ? 'ruleforge' : "$title - ruleforge") ?></title>
    <meta name="description" content="<?= I18n::h('tagline') ?>">
    <script src="<?= asset('theme.js') ?>"></script>
    <link rel="stylesheet" href="<?= $static ?>/twitter-bootstrap/3.3.7/css/bootstrap.min.css">
    <link rel="stylesheet" href="<?= $static ?>/twitter-bootstrap/3.2.0/css/bootstrap-theme.min.css">
    <link rel="stylesheet" href="<?= asset('style.css') ?>">
    <link rel="icon" href="<?= asset('icon.svg') ?>" type="image/svg+xml">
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
            <div class="navbar-tools">
                <div class="dropdown">
                    <button type="button" class="btn btn-link" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false" title="<?= I18n::h('language') ?>"><?= e($named(I18n::language())) ?> <span class="caret"></span></button>
                    <ul class="dropdown-menu dropdown-menu-right">
<?php foreach ($languages as $language) : ?>
                        <li<?= $language === I18n::language() ? ' class="active"' : '' ?>><a href="?<?= e(http_build_query(['uselang' => $language] + $_GET)) ?>" lang="<?= e($language) ?>"><?= e($named($language)) ?></a></li>
<?php endforeach ?>
                    </ul>
                </div>
                <button type="button" class="btn btn-link theme-button" title="<?= I18n::h('theme') ?>" aria-label="<?= I18n::h('theme') ?>"><svg class="moon" width="20" height="20" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M11.426 2.525c-1.287 2.085-1.379 4.72 0 6.948 1.385 2.239 3.924 3.522 6.575 3.525l.85 1.525a9.27 9.27 0 01-3.515 3.285c-4.54 2.445-10.375 1.018-13.037-3.283C-.39 10.18 1.24 4.657 5.814 2.191A10 10 0 0110.577 1zm-2.511.644a8 8 0 00-2.153.783C3.137 5.905 1.954 10.166 4 13.472c2.073 3.352 6.726 4.547 10.387 2.575a7.5 7.5 0 001.687-1.236c-2.562-.496-4.916-1.97-6.35-4.286a8.5 8.5 0 01-.81-7.356Z"/></svg><svg class="sun" width="20" height="20" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="m7.866 15.696-2 3.464-1.732-1 2-3.464zm8 2.464-1.732 1-2-3.464 1.732-1zM10 6a4 4 0 110 8 4 4 0 010-8m0 2a2 2 0 100 4 2 2 0 000-4m-6 3H0V9h4zm16 0h-4V9h4zM7.866 4.304l-1.732 1-2-3.464 1.732-1zm8-2.464-2 3.464-1.732-1 2-3.464z"/></svg></button>
            </div>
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
            <a href="https://github.com/MadMaxWP/ruleforge"><?= I18n::h('footer-source') ?></a><?php if ($commit = commit()) : ?> (<a href="https://github.com/MadMaxWP/ruleforge/commit/<?= $commit ?>"><?= substr($commit, 0, 7) ?></a>)<?php endif ?> &middot;
            <a href="https://github.com/MadMaxWP/ruleforge/issues"><?= I18n::h('footer-issues') ?></a>
        </p>
    </footer>
    <script src="<?= $static ?>/jquery/3.7.1/jquery.min.js"></script>
    <script src="<?= $static ?>/twitter-bootstrap/3.3.7/js/bootstrap.min.js"></script>
    <script src="<?= asset('app.js') ?>"></script>
<?php foreach ($scripts ?? [] as $script) : ?>
    <script src="<?= asset($script) ?>"></script>
<?php endforeach ?>
</body>
</html>
