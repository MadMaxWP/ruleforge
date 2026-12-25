<?php

require __DIR__ . '/vendor/autoload.php';

use Ruleforge\I18n;

mb_internal_encoding('UTF-8');
ini_set('memory_limit', '384M');
set_time_limit(60);

header("Content-Security-Policy: default-src 'none'; script-src 'self' https://tools-static.wmflabs.org; style-src 'self' https://tools-static.wmflabs.org; font-src https://tools-static.wmflabs.org; img-src 'self' data:; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

if (isset($_GET['uselang']) && is_string($_GET['uselang']) && $_GET['uselang'] !== 'qqx' && in_array($_GET['uselang'], I18n::languages(), true)) {
    setcookie('ruleforge-lang', $_GET['uselang'], ['expires' => time() + 31536000, 'path' => '/', 'samesite' => 'Lax', 'secure' => true]);
}
$asked = $_GET['uselang'] ?? $_COOKIE['ruleforge-lang'] ?? null;
I18n::choose(is_string($asked) ? $asked : null, $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '');

/** a text field from the address or the form */
function field(string $name, string $default = ''): string
{
    $value = $_POST[$name] ?? $_GET[$name] ?? $default;
    return is_string($value) ? mb_scrub(str_replace("\r\n", "\n", $value)) : $default;
}

function e(string|int|float|null $text): string
{
    return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8');
}

/** the address changes with the file, so browsers don't keep an old one */
function asset(string $file): string
{
    return $file . '?' . hash_file('crc32b', __DIR__ . "/public_html/$file");
}

/** shows views/$name.php inside the page */
function page(string $name, string $title, array $data = []): void
{
    extract($data, EXTR_SKIP);
    ob_start();
    require __DIR__ . "/views/$name.php";
    $content = ob_get_clean();
    require __DIR__ . '/views/layout.php';
}
