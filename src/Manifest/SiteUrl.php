<?php

declare(strict_types=1);

namespace Wpm\Manifest;

final class SiteUrl
{
    public static function normalize(string $siteurl): string
    {
        $siteurl = trim($siteurl);
        if ($siteurl === '' || preg_match('/[\x00-\x20\x7f]/', $siteurl) === 1) {
            throw new \InvalidArgumentException('The siteurl must be an absolute HTTP or HTTPS URL without whitespace.');
        }

        try {
            $parts = parse_url($siteurl);
        } catch (\ValueError $exception) {
            throw new \InvalidArgumentException('The siteurl must be a valid absolute HTTP or HTTPS URL.', 0, $exception);
        }

        if (
            !is_array($parts)
            || !isset($parts['scheme'], $parts['host'])
            || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            || isset($parts['user'])
            || isset($parts['pass'])
            || array_key_exists('query', $parts)
            || array_key_exists('fragment', $parts)
        ) {
            throw new \InvalidArgumentException('The siteurl must be an absolute HTTP or HTTPS URL without credentials, query, or fragment.');
        }

        $host = $parts['host'];
        $unbracketedHost = trim($host, '[]');
        $isIpAddress = filter_var($unbracketedHost, FILTER_VALIDATE_IP) !== false;
        $isLocalhost = strtolower($host) === 'localhost';
        $isDomain = preg_match('/^(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)*[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.?$/', $host) === 1;

        if (!$isIpAddress && !$isLocalhost && !$isDomain) {
            throw new \InvalidArgumentException('The siteurl must contain a valid host name or IP address.');
        }

        if (isset($parts['port']) && ($parts['port'] < 1 || $parts['port'] > 65535)) {
            throw new \InvalidArgumentException('The siteurl port must be between 1 and 65535.');
        }

        return rtrim($siteurl, '/');
    }
}