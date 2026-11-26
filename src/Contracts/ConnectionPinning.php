<?php

declare(strict_types=1);

namespace Chatify\Contracts;

interface ConnectionPinning
{
    /**
     * Whether the HTTP client can be made to connect to an address we choose
     * (CURLOPT_RESOLVE) instead of resolving the host name again itself.
     */
    public function isAvailable(): bool;
}
