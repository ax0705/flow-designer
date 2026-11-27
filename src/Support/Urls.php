<?php

declare(strict_types=1);

namespace FlowDesigner\Support;

/**
 * Links in tasks and notifications: only https://host/… or a path on your own site (/…).
 * Backslashes, spaces and control characters are refused: browsers read "/\evil.com" and "/<tab>/evil.com" as "//evil.com".
 */
final class Urls
{
    public static function safe(string $url): bool
    {
        if ($url === '' || strlen($url) > 2000 || preg_match('/[\x00-\x20\x7f\\\\<>"\'`]/', $url)) {
            return false;
        }
        if (preg_match('~^https://~i', $url)) {
            $host = parse_url($url, PHP_URL_HOST);

            return is_string($host) && $host !== '' && !str_contains($url, '{') && !str_contains($url, '}');
        }

        return (bool) preg_match('~^/(?!/)~', $url);
    }
}
