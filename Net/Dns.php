<?php

namespace Kanboard\Plugin\Porch\Net;

/** The only thing Porch asks the outside world. */
final class Dns
{
    /**
     * @param string $type TXT, or A for every address a name leads to
     * @return list<string>|false false when no name server answered, which says nothing about the domain
     */
    public static function look(string $name, string $type): array|false
    {
        $records = @dns_get_record($name, $type === 'TXT' ? DNS_TXT : DNS_A | DNS_AAAA);

        return $records === false ? false : array_values(array_filter(array_map(static fn (array $r): string => implode('', (array) ($r['entries'] ?? $r['txt'] ?? $r['ip'] ?? $r['ipv6'] ?? '')), $records)));
    }
}
