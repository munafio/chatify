<?php

declare(strict_types=1);

namespace Chatify\Services;

use Chatify\Contracts\ConnectionPinning;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Handler\CurlMultiHandler;

final class CurlConnectionPinning implements ConnectionPinning
{
    /**
     * @param  array<string, mixed>  $requestOptions
     */
    public function handlerFor(array $requestOptions): ?callable
    {
        if (isset($requestOptions['handler']) || ! empty($requestOptions['stream']) || ! defined('CURLOPT_RESOLVE')) {
            return null;
        }

        // CURLOPT_RESOLVE requires libcurl 7.21.3 at runtime.
        if (! function_exists('curl_version') || (curl_version()['version_number'] ?? 0) < 0x071503) {
            return null;
        }

        if (function_exists('curl_exec')) {
            return new CurlHandler;
        }

        return function_exists('curl_multi_exec') ? new CurlMultiHandler : null;
    }
}
