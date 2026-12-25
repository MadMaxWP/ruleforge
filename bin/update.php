<?php

// php bin/update.php [folder with the extensions]
// brings data/ up to date with the extensions. github runs it every week
// stops with an error when somebody has to look at it

require __DIR__ . '/../vendor/autoload.php';

use Ruleforge\{Evaluator, Upstream};

$folder = $argv[1] ?? null;
if (!$folder) {
    $folder = sys_get_temp_dir() . '/ruleforge-' . getmypid();
    mkdir($folder);
    foreach (Upstream::EXTENSIONS as $extension) {
        passthru('git clone -q --depth 1 https://github.com/wikimedia/mediawiki-extensions-' . $extension . ' ' . escapeshellarg("$folder/$extension"), $failed);
        if ($failed) {
            fwrite(STDERR, "Could not get $extension.\n");
            exit(1);
        }
    }
    passthru('git clone -q --depth 1 https://github.com/wikimedia/Equivset ' . escapeshellarg("$folder/Equivset"), $failed);
}

$upstream = new Upstream($folder);
$path = __DIR__ . '/../data/variables.json';
$textPath = __DIR__ . '/../i18n/en.json';
$data = json_decode(file_get_contents($path), true);
$texts = json_decode(file_get_contents($textPath), true);
$mine = array_column($data['variables'], null, 'name');
$changes = [];

foreach ($upstream->deprecated as $old => $new) {
    if (($data['deprecated'][$old] ?? null) !== $new) {
        $data['deprecated'][$old] = $new;
        $changes[] = "$old is called $new now";
    }
    // renamed: everything known about it moves to the new name
    if (isset($mine[$old]) && !isset($mine[$new])) {
        $mine[$new] = ['name' => $new] + $mine[$old];
        $texts["var-$new"] ??= $texts["var-$old"] ?? $new;
    }
    unset($mine[$old]);
}
foreach ($upstream->removed as $name) {
    if (!in_array($name, $data['removed'], true)) {
        $data['removed'][] = $name;
        $changes[] = "$name was switched off";
    }
    unset($mine[$name]);
}
foreach ($upstream->variables as $name => $variable) {
    if (!isset($mine[$name])) {
        $mine[$name] = Upstream::guess($name, $variable);
        $changes[] = "$name is new";
        if (!preg_match('/^moved_(?:from|to)_/', $name)) {
            $texts["var-$name"] ??= $variable['label'];
        } else {
            $texts['var-page_' . preg_replace('/^moved_(?:from|to)_/', '', $name)] ??= $variable['label'];
        }
    }
    if ($variable['protected'] !== ($mine[$name]['protected'] ?? false)) {
        $mine[$name]['protected'] = $variable['protected'];
        $changes[] = "$name is " . ($variable['protected'] ? 'protected now' : 'not protected any more');
    }
}

$line = static fn (array $variable) => "\t\t" . preg_replace(['/":/', '/","/', '/,"/'], ['": ', '", "', ', "'], json_encode($variable, JSON_UNESCAPED_SLASHES));
$pretty = static fn (mixed $value) => str_replace('    ', "\t", json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
if ($changes) {
    file_put_contents($path, "{\n\t\"variables\": [\n" . implode(",\n", array_map($line, array_values($mine))) . "\n\t],\n\t\"deprecated\": "
        . str_replace("\n", "\n\t", $pretty($data['deprecated'])) . ",\n\t\"removed\": " . str_replace(',', ', ', json_encode($data['removed'])) . "\n}\n");
    file_put_contents($textPath, $pretty($texts) . "\n");
}

$letters = "$folder/Equivset/dist/equivset.json";
if (is_file($letters)) {
    $map = json_decode(file_get_contents($letters), true);
    unset($map['_readme']);
    $new = str_replace(['": "', '    '], ['":"', ''], json_encode($map, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    if (json_decode(file_get_contents(__DIR__ . '/../data/equivset.json'), true) !== json_decode($new, true)) {
        file_put_contents(__DIR__ . '/../data/equivset.json', $new);
        $changes[] = 'the look-alike letters changed';
    }
}

echo $changes ? implode("\n", $changes) . "\n" : "Nothing new.\n";

// these need code, so they can't be added by a script
$look = [];
foreach ($upstream->functions as $name => $count) {
    if ((Evaluator::ARGS[$name] ?? null) !== $count) {
        $look[] = isset(Evaluator::ARGS[$name]) ? "The function $name takes other values now, see src/Evaluator.php." : "The function $name is new, add it to src/Evaluator.php.";
    }
}
foreach (array_diff_key(Evaluator::ARGS, $upstream->functions) as $name => $count) {
    $look[] = "The function $name is gone, see src/Evaluator.php.";
}
foreach (array_diff_key($mine, $upstream->variables) as $name => $variable) {
    if (in_array($variable['extension'] ?? 'AbuseFilter', Upstream::EXTENSIONS, true)) {
        $look[] = "The variable $name is not in the code any more, see data/variables.json.";
    }
}
if ($look) {
    fwrite(STDERR, implode("\n", $look) . "\n");
    exit(1);
}
