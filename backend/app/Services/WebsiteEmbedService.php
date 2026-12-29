<?php

namespace App\Services;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Tells whether a website can be shown inside a slideshow. The browser gives no
 * reason when it refuses to embed a page, so the response headers are read here.
 *
 * The address comes from a user, so only public addresses are requested: every
 * hop is resolved, checked and then requested at exactly the address checked.
 */
class WebsiteEmbedService
{
    public const OK = 'ok';

    /** The website does not allow other pages to embed it. */
    public const BLOCKED = 'blocked';

    /** http:// inside FLOW on https://, which browsers refuse. */
    public const INSECURE = 'insecure';

    public const UNREACHABLE = 'unreachable';

    /** Not a public address, for example inside the network of the venue. */
    public const PRIVATE = 'private';

    private const MAX_REDIRECTS = 5;

    private const TIMEOUT_SECONDS = 6;

    public function check(string $url): string
    {
        try {
            $uri = new Uri($url);
            for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
                if (! in_array($uri->getScheme(), ['http', 'https'], true) || $uri->getHost() === '') {
                    return self::UNREACHABLE;
                }
                if ($this->origin($uri) === $this->origin($this->flow())) {
                    return self::OK;
                }
                if ($uri->getScheme() === 'http' && $this->flow()->getScheme() === 'https') {
                    return self::INSECURE;
                }

                $ip = $this->resolve($uri->getHost());
                if ($ip === null) {
                    return self::UNREACHABLE;
                }
                if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) || $uri->getPort() !== null) {
                    return self::PRIVATE;
                }

                $response = $this->request($uri, $ip);
                if ($response->redirect() && $response->header('Location') !== '') {
                    $uri = UriResolver::resolve($uri, new Uri($response->header('Location')));

                    continue;
                }
                if ($response->failed()) {
                    return self::UNREACHABLE;
                }

                return $this->allowsEmbedding($response) ? self::OK : self::BLOCKED;
            }
        } catch (Throwable) {
            // Not an address, no answer in time, invalid certificate.
        }

        return self::UNREACHABLE;
    }

    protected function resolve(string $host): ?string
    {
        return (gethostbynamel($host) ?: [])[0] ?? null;
    }

    private function request(Uri $uri, string $ip): Response
    {
        $port = $uri->getScheme() === 'https' ? 443 : 80;
        $client = fn () => Http::timeout(self::TIMEOUT_SECONDS)->withOptions([
            'allow_redirects' => false,
            'proxy' => '',
            'curl' => [CURLOPT_RESOLVE => ["{$uri->getHost()}:{$port}:{$ip}"]],
        ]);

        $response = $client()->head((string) $uri);

        // Some websites answer only GET.
        return $response->failed() ? $client()->get((string) $uri) : $response;
    }

    /** frame-ancestors replaces X-Frame-Options where both are sent. */
    private function allowsEmbedding(Response $response): bool
    {
        $sources = [];
        foreach (preg_split('/[;,]/', $response->header('Content-Security-Policy')) as $directive) {
            $words = preg_split('/\s+/', strtolower(trim($directive)));
            if (array_shift($words) === 'frame-ancestors') {
                $sources[] = $words;
            }
        }
        if ($sources === []) {
            return ! preg_match('/deny|sameorigin/i', $response->header('X-Frame-Options'));
        }

        return collect($sources)->every(
            fn (array $words) => collect($words)->contains(fn (string $source) => $this->matchesFlow($source))
        );
    }

    private function matchesFlow(string $source): bool
    {
        $flow = $this->flow();
        if ($source === '*' || $source === $flow->getScheme().':') {
            return true;
        }
        if (! preg_match('~^(?:(https?)://)?(\*\.)?([a-z0-9.-]+)(?::(\d+|\*))?/?$~', $source, $m)) {
            return false;
        }
        $schemeFits = $m[1] === '' || $m[1] === $flow->getScheme() || $m[1] === 'http';
        $hostFits = $m[2] === '' ? $flow->getHost() === $m[3] : str_ends_with($flow->getHost(), '.'.$m[3]);

        return $schemeFits && $hostFits;
    }

    private function flow(): Uri
    {
        return new Uri((string) config('app.frontend_url'));
    }

    private function origin(Uri $uri): string
    {
        return $uri->getScheme().'://'.$uri->getAuthority();
    }
}
