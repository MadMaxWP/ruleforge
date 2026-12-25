<?php

require __DIR__ . '/../bootstrap.php';

$groups = [];
foreach (json_decode(file_get_contents(__DIR__ . '/../data/templates.json'), true) as $name => $template) {
    $groups[$template['group']][$name] = $template + ['rules' => Ruleforge\Builder::rules($template)['rules']];
}
page('examples', Ruleforge\I18n::t('nav-examples'), compact('groups'));
