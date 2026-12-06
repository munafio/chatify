<?php

declare(strict_types=1);

namespace Chatify\Contracts;

interface ConnectionPinning
{
    /**
     * Whether a request sent with these (Guzzle) options will connect to an address
     * we choose (CURLOPT_RESOLVE) instead of resolving the host name again itself:
     * true only when the transport that will actually send it honours the pin.
     *
     * @param  array<string, mixed>  $requestOptions
     */
    public function canPin(array $requestOptions): bool;
}
