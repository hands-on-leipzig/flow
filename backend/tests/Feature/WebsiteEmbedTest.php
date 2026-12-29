<?php

namespace Tests\Feature;

use App\Http\Middleware\KeycloakJwtMiddleware;
use App\Services\WebsiteEmbedService;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WebsiteEmbedTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(KeycloakJwtMiddleware::class);
        config(['app.frontend_url' => 'https://flow.example.org']);
        Http::preventStrayRequests();
        $this->resolveTo('93.184.216.34');
    }

    public static function headers(): array
    {
        return [
            'none' => [[], 'ok'],
            'same origin only' => [['X-Frame-Options' => 'SAMEORIGIN'], 'blocked'],
            'denied' => [['X-Frame-Options' => 'DENY'], 'blocked'],
            'own frames only' => [['Content-Security-Policy' => "default-src *; frame-ancestors 'self'"], 'blocked'],
            'other site' => [['Content-Security-Policy' => 'frame-ancestors https://example.com'], 'blocked'],
            'all sites' => [['Content-Security-Policy' => 'frame-ancestors *'], 'ok'],
            'this site wins over the old header' => [
                ['Content-Security-Policy' => 'frame-ancestors https://*.example.org', 'X-Frame-Options' => 'DENY'], 'ok',
            ],
            'policy without frames' => [['Content-Security-Policy' => "default-src 'self'"], 'ok'],
        ];
    }

    #[DataProvider('headers')]
    public function test_headers_decide(array $headers, string $expected): void
    {
        Http::fake(['*' => Http::response('', 200, $headers)]);

        $this->assertCheck('https://site.example.com/', $expected);
    }

    public function test_the_page_after_a_redirect_counts(): void
    {
        Http::fake([
            'https://site.example.com/en' => Http::response('', 200, ['X-Frame-Options' => 'SAMEORIGIN']),
            'https://site.example.com/' => Http::response('', 302, ['Location' => '/en']),
        ]);

        $this->assertCheck('https://site.example.com/', 'blocked');
    }

    public function test_a_website_that_answers_only_get(): void
    {
        Http::fake(fn ($request) => Http::response('', $request->method() === 'HEAD' ? 405 : 200));

        $this->assertCheck('https://site.example.com/', 'ok');
    }

    public function test_errors_and_unknown_hosts_are_unreachable(): void
    {
        Http::fake(['*' => Http::response('', 404)]);
        $this->assertCheck('https://site.example.com/gone', 'unreachable');

        $this->resolveTo(null);
        $this->assertCheck('https://nowhere.example.com/', 'unreachable');
        $this->assertCheck('ftp://site.example.com/', 'unreachable');
    }

    public function test_private_addresses_are_never_requested(): void
    {
        Http::fake();
        foreach (['127.0.0.1', '10.1.2.3', '192.168.0.5', '169.254.169.254', '100.64.0.1'] as $ip) {
            $this->resolveTo($ip);
            $this->assertCheck('https://site.example.com/', 'private');
        }
        Http::assertNothingSent();
    }

    public function test_a_redirect_to_a_private_address_is_not_followed(): void
    {
        Http::fake(['*' => Http::response('', 302, ['Location' => 'https://intern.example.com/'])]);
        $this->resolveTo('93.184.216.34', ['intern.example.com' => '10.0.0.1']);

        $this->assertCheck('https://site.example.com/', 'private');
        Http::assertSentCount(1);
    }

    public function test_http_does_not_work_inside_flow_on_https(): void
    {
        Http::fake();
        $this->assertCheck('http://site.example.com/', 'insecure');
        Http::assertNothingSent();
    }

    public function test_pages_of_flow_itself_are_fine(): void
    {
        Http::fake();
        $this->assertCheck('https://flow.example.org/chur', 'ok');
        Http::assertNothingSent();
    }

    public function test_the_address_is_required(): void
    {
        $this->postJson('/api/website-check', [])->assertStatus(422);
    }

    private function assertCheck(string $url, string $expected): void
    {
        $this->postJson('/api/website-check', ['url' => $url])->assertOk()->assertExactJson(['status' => $expected]);
    }

    /** @param array<string, string> $byHost */
    private function resolveTo(?string $ip, array $byHost = []): void
    {
        $this->app->instance(WebsiteEmbedService::class, new class($ip, $byHost) extends WebsiteEmbedService
        {
            public function __construct(private readonly ?string $ip, private readonly array $byHost) {}

            protected function resolve(string $host): ?string
            {
                return $this->byHost[$host] ?? $this->ip;
            }
        });
    }
}
