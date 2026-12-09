<?php

declare(strict_types=1);

namespace Chatify\Contracts;

interface HostResolver
{
    /**
     * Resolve a host name to the IP addresses it points to.
     *
     * @return list<string> IPv4 and/or IPv6 addresses; empty when the name does not resolve.
     */
    public function resolve(string $host): array;
}
