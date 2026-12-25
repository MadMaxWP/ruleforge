<?php

require __DIR__ . '/../bootstrap.php';

page('regex', Ruleforge\I18n::t('nav-regex'), ['pattern' => field('pattern'), 'scripts' => ['regex.js', 'pattern.js']]);
