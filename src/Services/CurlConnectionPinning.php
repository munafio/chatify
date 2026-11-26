<?php

declare(strict_types=1);

namespace Chatify\Services;

use Chatify\Contracts\ConnectionPinning;

final class CurlConnectionPinning implements ConnectionPinning
{
    public function isAvailable(): bool
    {
        // Guzzle only uses its curl handlers when ext-curl is loaded; the stream
        // handler it falls back to ignores the 'curl' request option.
        return defined('CURLOPT_RESOLVE')
            && (function_exists('curl_exec') || function_exists('curl_multi_exec'));
    }
}
