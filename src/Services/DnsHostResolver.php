<?php

declare(strict_types=1);

namespace Chatify\Services;

use Chatify\Contracts\HostResolver;

final class DnsHostResolver implements HostResolver
{
    public function resolve(string $host): array
    {
        // IPv4 through the system resolver (hosts file + DNS).
        $addresses = gethostbynamel($host) ?: [];

        // IPv6 from DNS. A lookup failure only means "no AAAA records".
        $records = @dns_get_record($host, DNS_AAAA) ?: [];

        foreach ($records as $record) {
            if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                $addresses[] = $record['ipv6'];
            }
        }

        return array_values(array_unique($addresses));
    }
}
