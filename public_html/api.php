<?php

require __DIR__ . '/../bootstrap.php';

use Ruleforge\{Builder, Explain, Filter, Formatter, I18n, Lint, Load, Move, Optimizer, Regex, Repair, SyntaxError, Wiki, WikiError};

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit;
}

function reply(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$body = file_get_contents('php://input', false, null, 0, 1_000_000);
$input = str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') ? json_decode($body, true) : null;
$text = static fn (string $name) => is_string($input[$name] ?? null) ? mb_scrub(str_replace("\r\n", "\n", $input[$name])) : field($name);

/** patterns inside the explanation get explained as well */
function patterns(array $lines): array
{
    foreach ($lines as &$line) {
        $regex = $line['regex'] ?? null;
        $line['items'] = patterns($line['items']);
        $line['pattern'] = $regex !== null && !Regex::plain($regex) && Regex::problem($regex) === null ? (new Regex())->explain((new Regex())->parse($regex)) : [];
    }
    return $lines;
}

try {
    $action = $text('action');
    if ($action === 'build') {
        $form = is_array($input['form'] ?? null) ? $input['form'] : [];
        $built = Builder::rules($form);
        if ($built['rules'] === '') {
            reply(['rules' => '', 'empty' => $built['empty']]);
        }
        $words = Explain::run($built['rules']);
        reply([
            'rules' => $built['rules'],
            'empty' => $built['empty'],
            'explain' => ['lines' => patterns($words['lines']), 'setup' => patterns($words['setup'])] + $words,
            'problems' => Lint::check($built['rules']),
            'everywhere' => !empty($input['then']['global']) ? [...Move::everywhere($built['rules']), ...(!empty($input['then']['block']) ? [I18n::t('global-block')] : [])] : [],
            'import' => Builder::import($built['rules'], $text('name') !== '' ? $text('name') : I18n::t('make-name-placeholder'), '', is_array($input['then'] ?? null) ? $input['then'] : []),
        ]);
    }
    if ($action === 'regex') {
        $pattern = $text('pattern');
        $ignore = !in_array($text('ignore'), ['', '0', 'false'], true) || ($input['ignore'] ?? null) === true;
        if (strlen($pattern) > 10_000) {
            reply(['error' => I18n::t('too-long')], 400);
        }
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '300000');
        $problem = $pattern === '' ? null : Regex::problem($pattern);
        if ($pattern === '' || $problem) {
            reply(['problem' => $problem ? I18n::t('error-bad-regex', $problem['message']) : null, 'place' => $problem['place'] ?? null, 'explain' => [], 'example' => null, 'warnings' => [], 'parts' => [], 'count' => 0]);
        }
        $reader = new Regex();
        $tree = $reader->parse($pattern);
        $warnings = [];
        if (Regex::always($pattern)) {
            $warnings[] = I18n::t('warning-regex-empty');
        }
        if ($reader->slow($tree)) {
            $warnings[] = I18n::t('warning-regex-slow');
        }
        // the text cut into pieces: [piece, matched]
        $subject = mb_strcut($text('text'), 0, 50_000);
        $parts = [];
        $count = 0;
        $at = 0;
        if ($subject !== '') {
            if (@preg_match_all(Regex::delimit($pattern, $ignore), $subject, $m, PREG_OFFSET_CAPTURE) === false) {
                $warnings[] = I18n::t('error-regex-slow', $pattern);
            }
            foreach (array_slice($m[0] ?? [], 0, 2000) as [$found, $place]) {
                $count++;
                if ($found !== '') {
                    $parts[] = [substr($subject, $at, $place - $at), false];
                    $parts[] = [$found, true];
                    $at = $place + strlen($found);
                }
            }
            $parts[] = [substr($subject, $at), false];
        }
        reply([
            'problem' => null,
            'explain' => $reader->explain($tree),
            'example' => $reader->example($pattern, $ignore),
            'warnings' => $warnings,
            'parts' => array_values(array_filter($parts, static fn ($part) => $part[0] !== '')),
            'count' => $count,
        ]);
    }

    $rules = $text('rules');
    if ($rules === '' && $text('id') !== '') {
        $rules = Load::filter($text('wiki'), $text('id'))[1]['pattern'];
    }
    if ($rules === '' || strlen($rules) > 200_000) {
        reply(['error' => I18n::t($rules === '' ? 'error-empty' : 'too-long')], 400);
    }
    switch ($action) {
        case 'check':
            // a filter on meta can be for every wiki
            try {
                $wiki = $text('wiki') === '' ? null : Wiki::find($text('wiki'));
            } catch (WikiError) {
                $wiki = null;
            }
            reply(['problems' => array_map(static function (array $problem): array {
                unset($problem['start'], $problem['end']);
                $problem['fix'] = $problem['fix'] ? ($problem['fix']['safe'] ? 'safe' : 'changes') : null;
                return $problem;
            }, Lint::check($rules, setup: $wiki && !$wiki->isMeta() ? $wiki->known($rules) : null))]);
        case 'fix':
            $repaired = Repair::all($rules);
            $repaired === null ? reply(['error' => I18n::t('check-fix-failed')], 422) : reply(['rules' => Lint::fix($repaired)['code']]);
        case 'optimize':
            $light = Optimizer::run($rules);
            reply(['rules' => $light['code'], 'notes' => array_map(I18n::t(...), $light['notes']), 'before' => $light['before'], 'after' => $light['after']]);
        case 'format':
            reply(['rules' => Formatter::run($rules)]);
        case 'explain':
            $words = Explain::run($rules);
            reply(['lines' => patterns($words['lines']), 'setup' => patterns($words['setup'])] + $words);
    }
    reply(['error' => 'action has to be check, fix, optimize, format, explain, regex or build'], 400);
} catch (WikiError $error) {
    reply(['error' => $error->getMessage()], 502);
} catch (SyntaxError $error) {
    reply(['error' => I18n::t($error->key, ...array_map(strval(...), $error->params))], 422);
}
