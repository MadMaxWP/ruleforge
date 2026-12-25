<?php

namespace Ruleforge;

/**
 * Compares data/variables.json with the code of AbuseFilter and the extensions
 * that add variables to it. Used by bin/update.php.
 */
class Upstream
{
    public const EXTENSIONS = [
        'AbuseFilter', 'CentralAuth', 'CheckUser', 'HitCounters', 'IPReputation', 'MobileApp', 'MobileFrontend',
        'OAuth', 'ORES', 'StopForumSpam', 'TorBlock', 'Translate',
    ];

    /** @var array<string, array{extension: string, protected: bool, label: string}> */
    public array $variables = [];
    /** @var array<string, string> */
    public array $deprecated = [];
    /** @var string[] */
    public array $removed = [];
    /** @var array<string, array{0: int, 1: int|float}> */
    public array $functions = [];

    /** @param string $folder has one folder for every extension */
    public function __construct(string $folder)
    {
        foreach (self::EXTENSIONS as $extension) {
            $this->read("$folder/$extension", $extension);
        }
    }

    private function read(string $folder, string $extension): void
    {
        $code = '';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() === 'php' && !preg_match('~/(?:tests|vendor|node_modules|maintenance)/~', $file->getPathname())) {
                $text = file_get_contents($file->getPathname());
                if ($extension === 'AbuseFilter' ? in_array($file->getFilename(), ['KeywordsManager.php', 'FilterEvaluator.php'], true) : stripos($text, 'AbuseFilter') !== false) {
                    $code .= $text;
                }
            }
        }
        $labels = json_decode((string)@file_get_contents("$folder/i18n/en.json"), true) ?: [];
        foreach (glob("$folder/i18n/*/en.json") as $file) {
            $labels += json_decode(file_get_contents($file), true) ?: [];
        }

        $names = [];
        if ($extension === 'AbuseFilter') {
            $names = self::keys(self::between($code, "'vars' => [", "\n\t\t],"));
            $this->removed = self::keys(self::between($code, 'DISABLED_VARS = [', '];'));
            $this->deprecated += self::pairs(self::between($code, 'DEPRECATED_VARS = [', '];'));
            preg_match_all("/'(\w+)' => \[ (\d+), (\d+|INF) \]/", self::between($code, 'FUNC_ARG_COUNT = [', "\n\t];"), $m, PREG_SET_ORDER);
            foreach ($m as [, $name, $least, $most]) {
                $this->functions[$name] = [(int)$least, $most === 'INF' ? INF : (int)$most];
            }
            $settings = json_decode(file_get_contents("$folder/extension.json"), true);
            $protected = $settings['config']['AbuseFilterProtectedVariables']['value'] ?? [];
        } else {
            preg_match_all("/\['vars'\]\['(\w+)'\]\s*=/", $code, $m);
            $names = $m[1];
            preg_match_all("/deprecatedVars\['(\w+)'\]\s*=\s*'(\w+)'/", $code, $m);
            $this->deprecated += array_combine($m[1], $m[2]);
            if (str_contains($code, "['vars'][\$variable]")) {
                // these name them in a list somewhere, always with their own prefix
                preg_match_all("/'(" . strtolower($extension === 'IPReputation' ? 'ip_reputation' : $extension) . "_\w+)'/", $code, $m);
                $names = array_filter($m[1], static fn ($name) => isset($labels[self::label($name)]));
            }
            $protected = str_contains($code, 'function onAbuseFilterCustomProtectedVariables') ? $names : [];
        }
        foreach ($names as $name) {
            $label = $labels[self::label($name)] ?? str_replace('_', ' ', $name);
            $this->variables[$name] = [
                'extension' => $extension,
                'protected' => in_array($name, $protected, true),
                'label' => lcfirst(trim(preg_replace('/\s*\(?\$1\)?/', '', $label))),
            ];
        }
    }

    private static function label(string $name): string
    {
        return 'abusefilter-edit-builder-vars-' . str_replace('_', '-', $name);
    }

    private static function between(string $code, string $start, string $end): string
    {
        $from = strpos($code, $start);
        if ($from === false) {
            // better to stop than to think that everything was removed
            throw new \RuntimeException("Can't find \"$start\", the code of the extension looks different now.");
        }
        $from += strlen($start);
        return substr($code, $from, strpos($code, $end, $from) - $from);
    }

    private static function keys(string $code): array
    {
        preg_match_all("/^\s*'(\w+)' =>/m", $code, $m);
        return $m[1];
    }

    private static function pairs(string $code): array
    {
        preg_match_all("/'(\w+)' => '(\w+)'/", $code, $m);
        return array_combine($m[1], $m[2]);
    }

    /** what a new variable most likely is, going by its name. @return array */
    public static function guess(string $name, array $upstream): array
    {
        $type = match (true) {
            (bool)preg_match('/_(?:groups|rights|links|lines|contributors|types|operators|proxies|behaviors|brands)(?:_pst)?$/', $name) => 'array',
            (bool)preg_match('/(?:_(?:id|age|count|editcount|namespace|size|delta|width|height|views)|^is_)$/', $name) => 'int',
            (bool)preg_match('/(?:_(?:blocked|known|mobile|app|node)|_is_\w+)$/', $name) => 'bool',
            default => 'string',
        };
        $cost = match (true) {
            (bool)preg_match('/_(?:pst|html|risk_level|level)$/', $name) => 4,
            (bool)preg_match('/_(?:links|contributors|contributor)$/', $name) => 3,
            (bool)preg_match('/_(?:age|lines|diff)$/', $name) => 2,
            default => 1,
        };
        [$group, $actions] = match (true) {
            str_starts_with($name, 'moved_from_') => ['moved_from', ['move']],
            str_starts_with($name, 'moved_to_') => ['moved_to', ['move']],
            str_starts_with($name, 'file_') => ['file', ['upload', 'stashupload']],
            str_contains($name, 'account_') => ['account', ['createaccount', 'autocreateaccount']],
            str_starts_with($name, 'page_') => ['page', ['edit', 'upload', 'stashupload', 'delete']],
            (bool)preg_match('/^(?:added|removed|new|old|edit)_/', $name) => ['change', ['edit', 'upload']],
            default => ['user', []],
        };
        return ['name' => $name, 'type' => $type, 'cost' => $cost, 'actions' => $actions, 'group' => $group]
            + ($upstream['extension'] === 'AbuseFilter' ? [] : ['extension' => $upstream['extension']])
            + ($upstream['protected'] ? ['protected' => true] : []);
    }
}
