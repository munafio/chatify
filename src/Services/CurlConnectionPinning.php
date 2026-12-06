<?php

declare(strict_types=1);

namespace Chatify\Services;

use Chatify\Contracts\ConnectionPinning;

final class CurlConnectionPinning implements ConnectionPinning
{
    /**
     * Mirrors how Guzzle picks its transport (GuzzleHttp\Utils::chooseHandler()):
     * only its curl handlers apply the 'curl' request option. The PHP stream handler
     * ignores it, and Guzzle uses that handler when ext-curl is missing or too old,
     * or - with ext-curl installed - for any request with the 'stream' option set.
     *
     * @param  array<string, mixed>  $requestOptions
     */
    public function canPin(array $requestOptions): bool
    {
        // A handler from the host app replaces Guzzle's choice; we cannot tell
        // whether it honours CURLOPT_RESOLVE.
        if (isset($requestOptions['handler'])) {
            return false;
        }

        // Guzzle's Proxy::wrapStreaming() sends these through the stream handler.
        if (! empty($requestOptions['stream'])) {
            return false;
        }

        return $this->curlHandlerAvailable();
    }

    private function curlHandlerAvailable(): bool
    {
        if (! defined('CURLOPT_RESOLVE') || ! defined('CURLOPT_CUSTOMREQUEST') || ! function_exists('curl_version')) {
            return false;
        }

        $version = curl_version();

        // Same minimum libcurl version Guzzle requires before it uses curl at all.
        if (! is_array($version) || version_compare((string) ($version['version'] ?? '0'), '7.21.2', '<')) {
            return false;
        }

        return function_exists('curl_exec') || function_exists('curl_multi_exec');
    }
}
