<?php

use Ruleforge\I18n;

$menu = ['check', 'scan', 'test', 'compare', 'examples', 'reference', 'make', 'regex', 'help'];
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
                <a class="navbar-brand" href="./"><svg viewBox="0 0 32 32" width="20" height="20" aria-hidden="true"><path fill="currentColor" d="M4 2h24l-9 11v5h-6v-5zM1 21h28v4h-7v2l3 3H9l3-3v-2C6 25 2 24 1 21z"/></svg> <?php // the name in zilla slab, as a shape so no font has to load ?><svg class="name" viewBox="0 0 88 20" width="88" height="20" role="img" aria-label="ruleforge"><path fill="currentColor" d="M6.4 5.4Q7.3 5.4 8.1 5.9L8.5 8.9L6.8 9.1L6.4 7.5Q6 7.3 5.7 7.3Q5.1 7.3 4.7 7.8Q4.3 8.2 4.3 9.1V13.3H6.1V15H0.6V13.3H2V7.3H0.5V5.6H4.1V7.3Q4.3 6.5 4.9 6Q5.5 5.4 6.4 5.4ZM21 15H17.3V13.4Q16.4 15.2 14.2 15.2Q12.9 15.2 11.9 14.4Q10.9 13.6 10.9 11.8V7.3H9.5V5.6H13.1V11Q13.1 12.3 13.6 12.9Q14.1 13.4 15 13.4Q16 13.4 16.7 12.7Q17.3 12 17.3 11V7.3H15.6V5.6H19.6V13.3H21ZM26.9 15H21.9V13.3H23.3V2.3H21.8V0.6H25.5V13.3H26.9ZM37 12.1Q36.8 13.4 35.8 14.3Q34.7 15.2 32.7 15.2Q30.7 15.2 29.4 14Q28 12.8 28 10.4Q28 8.3 29.3 6.8Q30.5 5.4 32.6 5.4Q34.6 5.4 35.7 6.5Q36.9 7.7 36.9 9.5Q36.9 10.1 36.8 10.8H30.4Q30.6 13.4 32.9 13.4Q34 13.4 34.5 12.9Q35 12.4 35.1 11.8ZM34.6 9.4Q34.7 8.5 34.2 7.8Q33.7 7 32.6 7Q31.6 7 31.1 7.7Q30.5 8.4 30.4 9.4ZM43.2 0.3Q43.9 0.3 44.6 0.5Q45.2 0.7 45.8 1.1L46.2 3.5L44.5 3.7L44 2.2Q43.6 2.1 43.2 2.1Q41.9 2.1 41.9 3.7V5.6H44.2V7.2H41.9V13.3H43.6V15H38.2V13.3H39.6V7.2H38.4V5.6H39.6V4Q39.6 2.5 40.6 1.4Q41.6 0.3 43.2 0.3ZM55.2 10.3Q55.2 12.5 53.8 13.9Q52.4 15.2 50.2 15.2Q48 15.2 46.7 13.9Q45.4 12.6 45.4 10.4Q45.4 8.3 46.6 6.8Q47.9 5.4 50.3 5.4Q52.7 5.4 54 6.8Q55.2 8.3 55.2 10.3ZM52.9 10.2Q52.9 8.7 52.1 7.9Q51.4 7.1 50.2 7.1Q49 7.1 48.4 8Q47.7 8.8 47.7 10.3Q47.7 11.6 48.3 12.5Q49 13.4 50.2 13.4Q51.5 13.4 52.2 12.6Q52.9 11.7 52.9 10.2ZM62.2 5.4Q63.2 5.4 64 5.9L64.4 8.9L62.7 9.1L62.3 7.5Q61.9 7.3 61.6 7.3Q61 7.3 60.6 7.8Q60.1 8.2 60.1 9.1V13.3H62V15H56.5V13.3H57.9V7.3H56.4V5.6H60V7.3Q60.2 6.5 60.8 6Q61.3 5.4 62.2 5.4ZM76.6 7.3H75.2V14.6Q75.2 16.9 74 18.3Q72.7 19.7 70.2 19.7Q68.8 19.7 67.5 19Q66.2 18.4 65.7 16.9L67.4 15.9Q68.3 17.9 70.3 17.9Q71.5 17.9 72.2 17Q73 16.2 73 14.6V13.2Q72.6 14 71.8 14.5Q71.1 15 69.8 15Q68.1 15 66.9 13.9Q65.7 12.7 65.7 10.5Q65.7 8.5 66.8 6.9Q67.9 5.4 69.9 5.4Q72.1 5.4 73 7V5.6H76.6ZM73 10.5V9.8Q73 8.6 72.3 7.9Q71.6 7.2 70.6 7.2Q69.4 7.2 68.8 8Q68.2 8.9 68.2 10.3Q68.2 11.8 68.8 12.5Q69.4 13.2 70.4 13.2Q71.6 13.2 72.3 12.4Q73 11.6 73 10.5ZM86.5 12.1Q86.4 13.4 85.3 14.3Q84.2 15.2 82.3 15.2Q80.2 15.2 78.9 14Q77.6 12.8 77.6 10.4Q77.6 8.3 78.8 6.8Q80 5.4 82.2 5.4Q84.1 5.4 85.3 6.5Q86.4 7.7 86.4 9.5Q86.4 10.1 86.3 10.8H79.9Q80.1 13.4 82.5 13.4Q83.6 13.4 84 12.9Q84.5 12.4 84.7 11.8ZM84.1 9.4Q84.2 8.5 83.7 7.8Q83.3 7 82.2 7Q81.1 7 80.6 7.7Q80.1 8.4 80 9.4Z"/></svg></a>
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
