<?php

declare(strict_types=1);

namespace Chatify\Contracts;

interface ConnectionPinning
{
    /**
     * Select a transport that honors CURLOPT_RESOLVE, or return null to skip the fetch.
     *
     * @param  array<string, mixed>  $requestOptions
     */
    public function handlerFor(array $requestOptions): ?callable;
}
