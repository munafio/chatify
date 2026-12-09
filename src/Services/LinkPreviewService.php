<?php

declare(strict_types=1);

namespace Chatify\Services;

use Chatify\Contracts\ConnectionPinning;
use Chatify\Contracts\HostResolver;
use DOMDocument;
use DOMXPath;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

final class LinkPreviewService
{
    private const TIMEOUT_SECONDS = 5;

    private const MAX_BYTES = 524288;

    private const MAX_REDIRECTS = 3;

    /**
     * Environment variables an HTTP client may take a proxy from (libcurl reads
     * the lower-case http_proxy and either case of the others).
     */
    private const PROXY_ENV_VARS = ['http_proxy', 'HTTP_PROXY', 'https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY'];

    public function __construct(
        private readonly HostResolver $hostResolver,
        private readonly ConnectionPinning $connectionPinning,
    ) {}

    /**
     * Whether the server may fetch this URL: http(s) only, and every address the
     * host resolves to must be a public (global) address.
     */
    public function isAllowedUrl(string $url): bool
    {
        return $this->checkedTarget($url) !== null;
    }

    public function fetch(string $url): array
    {
        $currentUrl = $url;

        // Redirects are followed by hand, so every hop goes through the same check.
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $target = $this->checkedTarget($currentUrl);

            if ($target === null) {
                return $this->emptyPreview($url);
            }

            $request = Http::timeout(self::TIMEOUT_SECONDS)
                ->withHeaders([
                    'User-Agent' => 'Chatify Link Preview',
                    'Accept' => 'text/html,application/xhtml+xml',
                ])
                ->withOptions(['allow_redirects' => false]);

            $request = $this->pinnedToCheckedAddress($request, $target);

            // Fail closed: when the connection cannot be tied to the checked address,
            // send nothing and show no preview.
            if ($request === null) {
                return $this->emptyPreview($url);
            }

            try {
                $response = $request->get($currentUrl);
            } catch (ConnectionException|InvalidArgumentException) {
                // An unavailable connection or unsupported TLS option ends this preview.
                return $this->emptyPreview($url);
            }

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

        // Relative links in the page are relative to where it was finally served from.
        return $this->parseHtml($url, $currentUrl, $html);
    }

    /**
     * The checked connection target of an http(s) URL, or null when its host is, or
     * resolves to, a non-public address (loopback, private, link-local, reserved...).
     *
     * @return array{host: string, port: int, address: string, literal: bool}|null
     */
    private function checkedTarget(string $url): ?array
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

        $literal = filter_var($host, FILTER_VALIDATE_IP) !== false;
        $addresses = $literal ? [$host] : $this->hostResolver->resolve($host);

        if ($addresses === []) {
            return null;
        }

        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
                return null;
            }
        }

        return [
            'host' => $parts['host'],
            'port' => $parts['port'] ?? ($scheme === 'https' ? 443 : 80),
            'address' => $addresses[0],
            'literal' => $literal,
        ];
    }

    /**
     * The request, set up to connect only to the checked address - or null when that
     * cannot be guaranteed.
     *
     * @param  array{host: string, port: int, address: string, literal: bool}  $target
     */
    private function pinnedToCheckedAddress(PendingRequest $request, array $target): ?PendingRequest
    {
        // A proxy resolves the host name itself, whatever we checked.
        if ($this->usesProxy($request)) {
            return null;
        }

        // An address literal is connected to as written: there is no DNS answer to pin,
        // and CURLOPT_RESOLVE with an IPv6 literal host needs libcurl 8.13+.
        if ($target['literal']) {
            return $request;
        }

        $handler = $this->connectionPinning->handlerFor($request->getOptions());

        if ($handler === null) {
            return null;
        }

        $address = $target['address'];

        if (str_contains($address, ':')) {
            $address = '['.$address.']';
        }

        // Keep Laravel's middleware stack, with a terminal handler that enforces the pin.
        return $request->setHandler($handler)->withOptions([
            'curl' => [CURLOPT_RESOLVE => [$target['host'].':'.$target['port'].':'.$address]],
        ]);
    }

    private function usesProxy(PendingRequest $request): bool
    {
        // Set on this request or through Http::globalOptions() by the host app.
        if (! empty($request->getOptions()['proxy'] ?? null)) {
            return true;
        }

        foreach (self::PROXY_ENV_VARS as $name) {
            $value = getenv($name);

            if (is_string($value) && trim($value) !== '') {
                return true;
            }
        }

        return false;
    }

    private function parseHtml(string $url, string $pageUrl, string $html): array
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
            $image = $this->resolveUrl($pageUrl, $image);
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

    /**
     * Resolve a reference (a Location header, an og:image) against the URL of the
     * page it came from, as RFC 3986 section 5.2 does.
     */
    private function resolveUrl(string $baseUrl, string $reference): string
    {
        // Already absolute. A non-http(s) scheme is refused by checkedTarget() later.
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $reference) === 1) {
            return $reference;
        }

        $parts = parse_url($baseUrl);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return $reference;
        }

        if (str_starts_with($reference, '//')) {
            return $parts['scheme'].':'.$reference;
        }

        $origin = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
        $basePath = ($parts['path'] ?? '') !== '' ? $parts['path'] : '/';
        $baseQuery = isset($parts['query']) ? '?'.$parts['query'] : '';

        // "?page=2" keeps the current path; "#part" keeps path and query.
        if ($reference === '' || str_starts_with($reference, '#')) {
            return $origin.$basePath.$baseQuery.$reference;
        }

        if (str_starts_with($reference, '?')) {
            return $origin.$basePath.$reference;
        }

        // Split off "?query#fragment": dot segments only apply to the path.
        $suffixAt = strcspn($reference, '?#');
        $path = substr($reference, 0, $suffixAt);
        $suffix = substr($reference, $suffixAt);

        if (! str_starts_with($path, '/')) {
            $directory = substr($basePath, 0, (int) strrpos($basePath, '/') + 1);
            $path = $directory.$path;
        }

        return $origin.$this->removeDotSegments($path).$suffix;
    }

    /**
     * "/a/b/../c/./d" -> "/a/c/d" (RFC 3986 section 5.2.4).
     */
    private function removeDotSegments(string $path): string
    {
        $output = [];
        $segments = explode('/', $path);
        $last = end($segments);

        foreach ($segments as $segment) {
            if ($segment === '.') {
                continue;
            }

            if ($segment === '..') {
                // Never climb above the root (index 0 is the empty segment before the first "/").
                if (count($output) > 1) {
                    array_pop($output);
                }

                continue;
            }

            $output[] = $segment;
        }

        // A path that ends in "." or ".." names a directory.
        if ($last === '.' || $last === '..') {
            $output[] = '';
        }

        $result = implode('/', $output);

        return str_starts_with($result, '/') ? $result : '/'.$result;
    }
}
