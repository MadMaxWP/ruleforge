<?php

namespace Ruleforge;

/** Texts live in i18n/<language>.json, English is used for whatever isn't translated. */
class I18n
{
    private const RTL = ['ar', 'fa', 'he', 'ur', 'ps', 'sd', 'ug', 'yi', 'ckb', 'arz', 'azb', 'dv', 'ks', 'pnb', 'glk', 'mzn'];

    private static string $language = 'en';
    /** @var array<string, string>|null */
    private static ?array $messages = null;

    /** @return string[] */
    public static function languages(): array
    {
        $files = array_map(static fn ($file) => basename($file, '.json'), glob(__DIR__ . '/../i18n/*.json'));
        return array_values(array_diff($files, ['qqq']));
    }

    public static function choose(?string $asked, string $accepted = ''): void
    {
        $known = self::languages();
        preg_match_all('/[a-z]{2,3}(?:-[a-z]+)?/', strtolower($accepted), $m);
        foreach ([(string)$asked, ...$m[0]] as $language) {
            // hi-in is fine with hi
            foreach ([$language, strtok($language, '-')] as $code) {
                if ($code === 'qqx' || in_array($code, $known, true)) {
                    self::$language = $code;
                    break 2;
                }
            }
        }
        self::$messages = null;
    }

    public static function language(): string
    {
        return self::$language;
    }

    public static function direction(): string
    {
        return in_array(self::$language, self::RTL, true) ? 'rtl' : 'ltr';
    }

    /** @return array<string, string> */
    public static function all(): array
    {
        if (self::$messages === null) {
            $read = static fn ($language) => json_decode((string)@file_get_contents(__DIR__ . "/../i18n/$language.json"), true) ?: [];
            self::$messages = [...$read('en'), ...(self::$language === 'en' || self::$language === 'qqx' ? [] : array_filter($read(self::$language)))];
            unset(self::$messages['@metadata']);
        }
        return self::$messages;
    }

    /** $1, $2... are filled in, {{PLURAL:$1|one|many}} works */
    public static function t(string $key, string|int|float ...$params): string
    {
        $text = self::$language === 'qqx' ? null : self::all()[$key] ?? null;
        if ($text === null) {
            return "($key" . ($params ? ': ' . implode(', ', $params) : '') . ')';
        }
        $text = preg_replace_callback('/\{\{PLURAL:\$(\d)\|([^{}]*)\}\}/', static function ($m) use ($params) {
            $forms = explode('|', $m[2]);
            $number = (float)str_replace([',', ' '], '', (string)($params[$m[1] - 1] ?? 0));
            return $forms[$number === 1.0 ? 0 : count($forms) - 1];
        }, $text);
        $fill = [];
        foreach ($params as $i => $param) {
            $fill['$' . ($i + 1)] = (string)$param;
        }
        return strtr($text, $fill);
    }

    /** same, safe for html. `code` becomes <code> */
    public static function h(string $key, string|int|float ...$params): string
    {
        return self::html(self::t($key, ...$params));
    }

    public static function html(string $text): string
    {
        return preg_replace('/`([^`]+)`/', '<code>$1</code>', htmlspecialchars($text, ENT_QUOTES, 'UTF-8'));
    }
}
