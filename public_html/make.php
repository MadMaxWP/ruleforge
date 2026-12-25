<?php

require __DIR__ . '/../bootstrap.php';

page('make', Ruleforge\I18n::t('nav-make'), ['scripts' => ['regex.js', 'make.js']]);
