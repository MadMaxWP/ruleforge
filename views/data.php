<?php

use Ruleforge\Builder;
use Ruleforge\I18n;

// texts and lists the scripts need
$texts = array_filter(I18n::all(), static fn ($key) => preg_match('/^(?:make|op|unit|subject|template|loose|pieces|piece|times|ready|regex-ok|examples|namespace|user-type|action|label|level|words|copy|copied|explain-setup|line)\b/', $key), ARRAY_FILTER_USE_KEY);
if (I18n::language() === 'qqx') {
    $texts = array_combine(array_keys($texts), array_map(static fn ($key) => "($key)", array_keys($texts)));
}
$json = json_encode([
    'texts' => $texts,
    'subjects' => Builder::subjects(),
    'form' => $form ?? null,
    'templates' => array_map(
        static fn ($template) => array_diff_key($template, ['yes' => 0, 'no' => 0]),
        json_decode(file_get_contents(__DIR__ . '/../data/templates.json'), true)
    ),
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
?>
<script type="application/json" id="data"><?= $json ?></script>
