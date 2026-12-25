<?php

namespace Ruleforge;

class Ip
{
    /** first and last address of "1.2.3.0/24", "1.2.3.4-1.2.3.9" or one address */
    public static function range(string $range): ?array
    {
        if (str_contains($range, '-')) {
            [$from, $to] = array_map(static fn ($ip) => @inet_pton(trim($ip)), explode('-', $range, 2));
            return $from && $to && strlen($from) === strlen($to) ? [$from, $to] : null;
        }
        [$ip, $bits] = [...explode('/', $range, 2), null];
        $from = @inet_pton($ip);
        if (!$from || $bits !== null && (!ctype_digit($bits) || $bits > strlen($from) * 8)) {
            return null;
        }
        $length = strlen($from);
        $bits ??= $length * 8;
        $mask = '';
        for ($i = 0; $i < $length; $i++) {
            $mask .= chr(0xff << (8 - max(0, min(8, $bits - $i * 8))) & 0xff);
        }
        return [$from & $mask, $from | ~$mask];
    }

    public static function inRange(string $ip, array $limits): bool
    {
        $ip = @inet_pton($ip);
        return $ip && strlen($ip) === strlen($limits[0]) && strcmp($ip, $limits[0]) >= 0 && strcmp($ip, $limits[1]) <= 0;
    }
}
