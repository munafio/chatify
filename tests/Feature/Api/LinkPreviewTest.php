<?php

declare(strict_types=1);

namespace Chatify\Tests\Feature\Api;

use Chatify\Contracts\ConnectionPinning;
use Chatify\Contracts\HostResolver;
use Chatify\Tests\TestCase;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Support\Facades\Http;

class LinkPreviewTest extends TestCase
{
    public function test_link_preview_parses_open_graph_tags(): void
    {
        $this->fakeDns(['example.com' => ['93.184.215.14']]);

        Http::fake([
            'https://example.com/*' => Http::response(
                <<<'HTML'
                <!DOCTYPE html>
                <html>
                <head>
                    <meta property="og:title" content="Example Title" />
                    <meta property="og:description" content="Example Description" />
                    <meta property="og:image" content="https://example.com/image.jpg" />
                </head>
                <body></body>
                </html>
                HTML,
                200,
                ['Content-Type' => 'text/html']
            ),
        ]);

        $user = $this->createUser();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/chatify/v1/link-preview?url='.urlencode('https://example.com/page'))
            ->assertOk()
            ->assertJsonPath('data.url', 'https://example.com/page')
            ->assertJsonPath('data.title', 'Example Title')
            ->assertJsonPath('data.description', 'Example Description')
            ->assertJsonPath('data.image', 'https://example.com/image.jpg');
    }

    public function test_link_preview_rejects_invalid_url(): void
    {
        $user = $this->createUser();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/chatify/v1/link-preview?url=not-a-url')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['url']);
    }

    public function test_link_preview_rejects_localhost_urls(): void
    {
        $user = $this->createUser();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/chatify/v1/link-preview?url='.urlencode('http://127.0.0.1/admin'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['url']);
    }

    public function test_link_preview_rejects_ipv6_loopback_urls(): void
    {
        Http::fake();
        $user = $this->createUser();

        foreach (['http://[::1]/admin', 'http://[::ffff:127.0.0.1]/admin', 'http://[fd00::1]/admin'] as $url) {
            $this->actingAs($user, 'sanctum')
                ->getJson('/api/chatify/v1/link-preview?url='.urlencode($url))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['url']);
        }

        Http::assertNothingSent();
    }

    public function test_link_preview_rejects_other_spellings_of_loopback(): void
    {
        // No fake DNS: the real resolver turns "127.1" into 127.0.0.1 without a network lookup.
        Http::fake();
        $user = $this->createUser();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/chatify/v1/link-preview?url='.urlencode('http://127.1/admin'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['url']);

        Http::assertNothingSent();
    }

    public function test_link_preview_rejects_host_names_that_resolve_to_private_addresses(): void
    {
        $this->fakeDns([
            'intranet.example.com' => ['10.0.0.5'],
            'mixed.example.com' => ['93.184.215.14', '169.254.169.254'],
        ]);
        Http::fake();
        $user = $this->createUser();

        foreach (['http://intranet.example.com/', 'http://mixed.example.com/'] as $url) {
            $this->actingAs($user, 'sanctum')
                ->getJson('/api/chatify/v1/link-preview?url='.urlencode($url))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['url']);
        }

        Http::assertNothingSent();
    }

    public function test_link_preview_does_not_follow_redirects_to_private_addresses(): void
    {
        $this->fakeDns(['example.com' => ['93.184.215.14']]);

        Http::fake([
            'https://example.com/*' => Http::response('', 302, ['Location' => 'http://127.0.0.1/admin']),
            'http://127.0.0.1/*' => Http::response('<title>Internal</title>', 200, ['Content-Type' => 'text/html']),
        ]);

        $user = $this->createUser();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/chatify/v1/link-preview?url='.urlencode('https://example.com/page'))
            ->assertOk()
            ->assertJsonPath('data.title', null);

        Http::assertSentCount(1);
    }

    public function test_link_preview_follows_redirects_to_public_addresses(): void
    {
        $this->fakeDns([
            'example.com' => ['93.184.215.14'],
            'www.example.org' => ['93.184.215.15'],
        ]);

        Http::fake([
            'https://example.com/*' => Http::response('', 301, ['Location' => 'https://www.example.org/page']),
            'https://www.example.org/*' => Http::response(
                '<meta property="og:title" content="Moved Title" />',
                200,
                ['Content-Type' => 'text/html']
            ),
        ]);

        $user = $this->createUser();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/chatify/v1/link-preview?url='.urlencode('https://example.com/page'))
            ->assertOk()
            ->assertJsonPath('data.url', 'https://example.com/page')
            ->assertJsonPath('data.title', 'Moved Title');

        Http::assertSentCount(2);
    }

    public function test_link_preview_connects_to_the_checked_address(): void
    {
        if (! defined('CURLOPT_RESOLVE')) {
            $this->markTestSkipped('ext-curl is not loaded');
        }

        $this->fakeDns(['example.com' => ['93.184.215.14']]);
        $sentOptions = null;

        Http::fake(function ($request, array $options) use (&$sentOptions) {
            $sentOptions = $options;

            return Http::response('<title>Pinned</title>', 200, ['Content-Type' => 'text/html']);
        });

        $user = $this->createUser();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/chatify/v1/link-preview?url='.urlencode('https://example.com/page'))
            ->assertOk()
            ->assertJsonPath('data.title', 'Pinned');

        // The transport is told to connect to the address that passed the check.
        $this->assertSame(['example.com:443:93.184.215.14'], $sentOptions['curl'][CURLOPT_RESOLVE] ?? null);
        // Http::fake stops before the transport. Inspect the handler the real request would use.
        $transport = (new \ReflectionProperty(HandlerStack::class, 'handler'))->getValue($sentOptions['handler']);
        $this->assertInstanceOf(function_exists('curl_exec') ? CurlHandler::class : CurlMultiHandler::class, $transport);
    }

    public function test_link_preview_returns_empty_when_the_pinned_transport_rejects_tls_options(): void
    {
        if (! defined('CURLOPT_RESOLVE')) {
            $this->markTestSkipped('ext-curl is not loaded');
        }

        $this->fakeDns(['example.com' => ['93.184.215.14']]);
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;
            throw new \InvalidArgumentException('TLS version unsupported by cURL');
        });

        $this->actingAs($this->createUser(), 'sanctum')
            ->getJson('/api/chatify/v1/link-preview?url='.urlencode('https://example.com/page'))
            ->assertOk()
            ->assertJsonPath('data.title', null);

        $this->assertSame(1, $attempts);
    }

    public function test_link_preview_sends_nothing_when_the_connection_cannot_be_pinned(): void
    {
        $this->fakeDns(['example.com' => ['93.184.215.14']]);
        $this->withoutConnectionPinning();
        Http::fake();

        $user = $this->createUser();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/chatify/v1/link-preview?url='.urlencode('https://example.com/page'))
            ->assertOk()
            ->assertJsonPath('data.url', 'https://example.com/page')
            ->assertJsonPath('data.title', null)
            ->assertJsonPath('data.image', null);

        Http::assertNothingSent();
    }

    public function test_link_preview_sends_nothing_through_a_configured_proxy(): void
    {
        $this->fakeDns(['example.com' => ['93.184.215.14']]);
        Http::globalOptions(['proxy' => 'http://proxy.example.net:3128']);
        Http::fake();

        $user = $this->createUser();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/chatify/v1/link-preview?url='.urlencode('https://example.com/page'))
            ->assertOk()
            ->assertJsonPath('data.title', null);

        Http::assertNothingSent();
    }

    public function test_link_preview_sends_nothing_through_a_proxy_from_the_environment(): void
    {
        $this->fakeDns(['example.com' => ['93.184.215.14']]);
        Http::fake();
        putenv('https_proxy=http://proxy.example.net:3128');

        try {
            $user = $this->createUser();

            $this->actingAs($user, 'sanctum')
                ->getJson('/api/chatify/v1/link-preview?url='.urlencode('https://example.com/page'))
                ->assertOk()
                ->assertJsonPath('data.title', null);
        } finally {
            putenv('https_proxy');
        }

        Http::assertNothingSent();
    }

    public function test_link_preview_sends_nothing_when_the_stream_handler_is_selected(): void
    {
        // ext-curl is installed here, but with 'stream' set Guzzle hands the request to
        // its PHP stream handler, which ignores CURLOPT_RESOLVE.
        $this->fakeDns(['example.com' => ['93.184.215.14']]);
        Http::globalOptions(['stream' => true]);
        Http::fake();

        $user = $this->createUser();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/chatify/v1/link-preview?url='.urlencode('https://example.com/page'))
            ->assertOk()
            ->assertJsonPath('data.url', 'https://example.com/page')
            ->assertJsonPath('data.title', null);

        Http::assertNothingSent();
    }

    public function test_link_preview_sends_nothing_through_a_custom_handler(): void
    {
        // A handler set by the host app replaces Guzzle's own choice; whether it honours
        // CURLOPT_RESOLVE is unknown, so nothing may be sent through it.
        $this->fakeDns(['example.com' => ['93.184.215.14']]);
        $handlerCalls = 0;

        Http::globalOptions(['handler' => function () use (&$handlerCalls) {
            $handlerCalls++;

            return new FulfilledPromise(new Psr7Response(200, ['Content-Type' => 'text/html'], '<title>Unpinned</title>'));
        }]);

        $user = $this->createUser();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/chatify/v1/link-preview?url='.urlencode('https://example.com/page'))
            ->assertOk()
            ->assertJsonPath('data.title', null);

        $this->assertSame(0, $handlerCalls);
    }

    public function test_link_preview_checks_and_pins_every_redirect_hop(): void
    {
        if (! defined('CURLOPT_RESOLVE')) {
            $this->markTestSkipped('ext-curl is not loaded');
        }

        $this->fakeDns([
            'example.com' => ['93.184.215.14'],
            'www.example.org' => ['93.184.215.15'],
        ]);
        $resolveEntries = [];

        Http::fake(function ($request, array $options) use (&$resolveEntries) {
            $resolveEntries[] = $options['curl'][CURLOPT_RESOLVE] ?? null;

            return str_starts_with($request->url(), 'https://example.com/')
                ? Http::response('', 302, ['Location' => 'https://www.example.org/page'])
                : Http::response('<title>Moved</title>', 200, ['Content-Type' => 'text/html']);
        });

        $user = $this->createUser();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/chatify/v1/link-preview?url='.urlencode('https://example.com/page'))
            ->assertOk()
            ->assertJsonPath('data.title', 'Moved');

        $this->assertSame([
            ['example.com:443:93.184.215.14'],
            ['www.example.org:443:93.184.215.15'],
        ], $resolveEntries);
    }

    public function test_link_preview_keeps_the_path_on_a_query_only_redirect(): void
    {
        $this->fakeDns(['example.com' => ['93.184.215.14']]);

        Http::fake([
            'https://example.com/articles/page' => Http::response('', 302, ['Location' => '?page=2']),
            'https://example.com/articles/page?page=2' => Http::response(
                '<title>Page two</title>',
                200,
                ['Content-Type' => 'text/html']
            ),
        ]);

        $user = $this->createUser();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/chatify/v1/link-preview?url='.urlencode('https://example.com/articles/page'))
            ->assertOk()
            ->assertJsonPath('data.title', 'Page two');

        Http::assertSent(fn ($request) => $request->url() === 'https://example.com/articles/page?page=2');
    }

    public function test_link_preview_resolves_a_relative_image_against_the_final_page(): void
    {
        $this->fakeDns([
            'example.com' => ['93.184.215.14'],
            'www.example.org' => ['93.184.215.15'],
        ]);

        Http::fake([
            'https://example.com/*' => Http::response('', 301, ['Location' => 'https://www.example.org/blog/post']),
            'https://www.example.org/*' => Http::response(
                '<meta property="og:image" content="../img/cover.png" />',
                200,
                ['Content-Type' => 'text/html']
            ),
        ]);

        $user = $this->createUser();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/chatify/v1/link-preview?url='.urlencode('https://example.com/page'))
            ->assertOk()
            ->assertJsonPath('data.url', 'https://example.com/page')
            ->assertJsonPath('data.image', 'https://www.example.org/img/cover.png');
    }

    public function test_link_preview_allows_public_ip_literals_without_dns_pinning(): void
    {
        // An address literal needs no DNS answer, so there is nothing to pin: it works
        // without CURLOPT_RESOLVE (an IPv6 literal there needs libcurl 8.13+).
        $this->withoutConnectionPinning();
        $sentOptions = [];

        Http::fake(function ($request, array $options) use (&$sentOptions) {
            $sentOptions[$request->url()] = $options;

            return Http::response('<title>Literal</title>', 200, ['Content-Type' => 'text/html']);
        });

        $user = $this->createUser();

        foreach (['http://[2606:4700:4700::1111]/', 'http://93.184.215.14/'] as $url) {
            $this->actingAs($user, 'sanctum')
                ->getJson('/api/chatify/v1/link-preview?url='.urlencode($url))
                ->assertOk()
                ->assertJsonPath('data.title', 'Literal');
        }

        $this->assertCount(2, $sentOptions);

        foreach ($sentOptions as $options) {
            $this->assertArrayNotHasKey('curl', $options);
        }
    }

    public function test_link_preview_requires_authentication(): void
    {
        $this->getJson('/api/chatify/v1/link-preview?url='.urlencode('https://example.com/page'))
            ->assertUnauthorized();
    }

    private function withoutConnectionPinning(): void
    {
        $this->app->instance(ConnectionPinning::class, new class implements ConnectionPinning
        {
            public function handlerFor(array $requestOptions): ?callable
            {
                return null;
            }
        });
    }

    /**
     * @param  array<string, list<string>>  $records
     */
    private function fakeDns(array $records): void
    {
        $this->app->instance(HostResolver::class, new class($records) implements HostResolver
        {
            /**
             * @param  array<string, list<string>>  $records
             */
            public function __construct(private readonly array $records) {}

            public function resolve(string $host): array
            {
                return $this->records[$host] ?? [];
            }
        });
    }
}
