<?php

declare(strict_types=1);

namespace Chatify\Services;

use Chatify\Contracts\HostResolver;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\Http;

final class LinkPreviewService
{
    private const TIMEOUT_SECONDS = 5;

    private const MAX_BYTES = 524288;

    private const MAX_REDIRECTS = 3;

    public function __construct(
        private readonly HostResolver $hostResolver,
    ) {}

    /**
     * Whether the server may fetch this URL: http(s) only, and every address the
     * host resolves to must be a public (global) address.
     */
    public function isAllowedUrl(string $url): bool
    {
        return $this->publicAddress($url) !== null;
    }

    public function fetch(string $url): array
    {
        $currentUrl = $url;

        // Redirects are followed by hand, so every hop goes through the same check.
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $address = $this->publicAddress($currentUrl);

            if ($address === null) {
                return $this->emptyPreview($url);
            }

            $options = ['allow_redirects' => false];

            if (defined('CURLOPT_RESOLVE')) {
                // Connect to the address that was checked, not to a second DNS answer.
                $options['curl'] = [CURLOPT_RESOLVE => [$address]];
            }

            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->withHeaders([
                    'User-Agent' => 'Chatify Link Preview',
                    'Accept' => 'text/html,application/xhtml+xml',
                ])
                ->withOptions($options)
                ->get($currentUrl);

            if (! $response->redirect()) {
                break;
            }

            $location = $response->header('Location');

            if ($location === '') {
                return $this->emptyPreview($url);
            }

            $currentUrl = $this->resolveUrl($currentUrl, $location);
        }

        if ($response->redirect() || ! $response->successful()) {
            return $this->emptyPreview($url);
        }

        $html = $response->body();

        if (strlen($html) > self::MAX_BYTES) {
            $html = substr($html, 0, self::MAX_BYTES);
        }

        return $this->parseHtml($url, $html);
    }

    /**
     * The CURLOPT_RESOLVE entry ("host:port:address") to connect to, or null when the
     * URL is not http(s) or its host is, or resolves to, a non-public address
     * (loopback, private, link-local, reserved...).
     */
    private function publicAddress(string $url): ?string
    {
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);

        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        // parse_url keeps the brackets of an IPv6 literal: "[::1]".
        $host = trim($parts['host'], '[]');

        if ($host === '') {
            return null;
        }

        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false
            ? [$host]
            : $this->hostResolver->resolve($host);

        if ($addresses === []) {
            return null;
        }

        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
                return null;
            }
        }

        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        $address = $addresses[0];

        if (str_contains($address, ':')) {
            $address = '['.$address.']';
        }

        return $parts['host'].':'.$port.':'.$address;
    }

    private function parseHtml(string $url, string $html): array
    {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML($html);
        libxml_clear_errors();

        $xpath = new DOMXPath($dom);

        $title = $this->metaContent($xpath, 'og:title')
            ?? $this->metaContent($xpath, 'twitter:title')
            ?? $this->nodeText($xpath, '//title');

        $description = $this->metaContent($xpath, 'og:description')
            ?? $this->metaContent($xpath, 'twitter:description')
            ?? $this->metaContent($xpath, 'description');

        $image = $this->metaContent($xpath, 'og:image')
            ?? $this->metaContent($xpath, 'twitter:image');

        if ($image !== null) {
            $image = $this->resolveUrl($url, $image);
        }

        return [
            'url' => $url,
            'title' => $this->normalizeText($title),
            'description' => $this->normalizeText($description),
            'image' => $image,
        ];
    }

    private function emptyPreview(string $url): array
    {
        return [
            'url' => $url,
            'title' => null,
            'description' => null,
            'image' => null,
        ];
    }

    private function metaContent(DOMXPath $xpath, string $property): ?string
    {
        $nodes = $xpath->query(
            "//meta[@property='{$property}' or @name='{$property}']/@content"
        );

        if ($nodes === false || $nodes->length === 0) {
            return null;
        }

        $value = trim((string) $nodes->item(0)?->nodeValue);

        return $value !== '' ? $value : null;
    }

    private function nodeText(DOMXPath $xpath, string $query): ?string
    {
        $nodes = $xpath->query($query);

        if ($nodes === false || $nodes->length === 0) {
            return null;
        }

        $value = trim((string) $nodes->item(0)?->textContent);

        return $value !== '' ? $value : null;
    }

    private function normalizeText(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = html_entity_decode(trim($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return $value !== '' ? $value : null;
    }

    private function resolveUrl(string $baseUrl, string $relativeUrl): string
    {
        if (preg_match('#^https?://#i', $relativeUrl) === 1) {
            return $relativeUrl;
        }

        $parts = parse_url($baseUrl);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return $relativeUrl;
        }

        $origin = $parts['scheme'].'://'.$parts['host'];

        if (isset($parts['port'])) {
            $origin .= ':'.$parts['port'];
        }

        if (str_starts_with($relativeUrl, '//')) {
            return $parts['scheme'].':'.$relativeUrl;
        }

        if (str_starts_with($relativeUrl, '/')) {
            return $origin.$relativeUrl;
        }

        $path = $parts['path'] ?? '/';
        $directory = str_contains($path, '/') ? substr($path, 0, (int) strrpos($path, '/') + 1) : '/';

        return $origin.$directory.$relativeUrl;
    }
}
