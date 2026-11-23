<?php

declare(strict_types=1);

namespace Chatify\Tests\Feature\Api;

use Chatify\Contracts\HostResolver;
use Chatify\Tests\TestCase;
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

    public function test_link_preview_requires_authentication(): void
    {
        $this->getJson('/api/chatify/v1/link-preview?url='.urlencode('https://example.com/page'))
            ->assertUnauthorized();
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
