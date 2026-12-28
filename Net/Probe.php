<?php

namespace Kanboard\Plugin\Porch\Net;

/** Asks a domain from outside, as a visitor would, whether it leads to this server. */
final class Probe
{
    private const SECONDS = 4;
    private const MOST = 200;

    /**
     * @param string $url a proven domain and a fixed path
     * @param list<string> $addresses where to connect, so that a second answer from DNS can't move the request
     * @return ?string the body of a 200, over HTTPS only with a certificate that is good for the name
     */
    public static function ask(string $url, array $addresses): ?string
    {
        if (!function_exists('curl_init')) {
            return null;
        }
        $body = '';
        $host = (string) parse_url($url, PHP_URL_HOST);
        $port = str_starts_with($url, 'https://') ? 443 : 80;
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '', CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_RESOLVE => [$host . ':' . $port . ':' . implode(',', array_map(static fn (string $ip): string => str_contains($ip, ':') ? '[' . $ip . ']' : $ip, $addresses))],
            CURLOPT_CONNECTTIMEOUT => self::SECONDS, CURLOPT_TIMEOUT => self::SECONDS, CURLOPT_USERAGENT => 'Porch',
            CURLOPT_WRITEFUNCTION => static function ($curl, string $part) use (&$body): int {
                $body .= $part;

                return strlen($body) > self::MOST ? 0 : strlen($part);
            },
        ]);

        return curl_exec($curl) === true && curl_getinfo($curl, CURLINFO_RESPONSE_CODE) === 200 ? $body : null;
    }

    /** Anyone's own domain may lead anywhere, so only the open internet is asked. */
    public static function isPublic(string $ip): bool
    {
        $raw = (string) @inet_pton($ip);
        // These carry an IPv4 address inside: mapped and translated ones, 6to4 and Teredo.
        $carries = strlen($raw) === 16 && (str_starts_with($raw, str_repeat("\0", 10)) || str_starts_with($raw, "\0\x64\xff\x9b") || str_starts_with($raw, "\x20\x02") || str_starts_with($raw, "\x20\x01\0\0"));

        return !$carries && !in_array(ord($raw[0] ?? "\xff"), [...range(224, 239), 255], true) && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false;
    }
}
