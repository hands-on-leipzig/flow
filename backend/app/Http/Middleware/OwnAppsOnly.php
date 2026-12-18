<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets only pages of our own apps (FLOW, HERO, JOIN, handson.tools, local
 * development) call a public endpoint, so other websites cannot use our
 * Nominatim quota through it.
 *
 * Browsers send the calling page in Origin (cross-origin) or Referer, and a
 * foreign page cannot change either. Scripts outside a browser can set any
 * header, so this keeps out other websites, not a determined caller; the
 * route's rate limit covers those.
 */
class OwnAppsOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->fromOwnApp($request)) {
            return $next($request);
        }

        return response()->json([
            'error' => 'This endpoint is only available to HANDS on TECHNOLOGY apps.',
        ], 403);
    }

    private function fromOwnApp(Request $request): bool
    {
        $page = $request->headers->get('Origin');
        if ($page === null || $page === '' || $page === 'null') {
            $page = $request->headers->get('Referer');
        }

        $host = $page ? parse_url($page, PHP_URL_HOST) : null;
        if (! is_string($host) || $host === '') {
            // Same-origin requests may carry neither header, but browsers mark them.
            return $request->headers->get('Sec-Fetch-Site') === 'same-origin';
        }

        $host = strtolower(trim($host, '[]'));

        return $host === strtolower($request->getHost())
            || $this->isOwnDomain($host)
            || $this->isLocal($host);
    }

    private function isOwnDomain(string $host): bool
    {
        foreach ((array) config('services.own_apps.domains', []) as $domain) {
            $domain = strtolower(trim((string) $domain));
            if ($domain !== '' && ($host === $domain || str_ends_with($host, '.'.$domain))) {
                return true;
            }
        }

        return false;
    }

    /** Development: localhost, LAN addresses (Vite --host) and *.local names. */
    private function isLocal(string $host): bool
    {
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')) {
            return true;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        // Valid, but private or reserved (127.x, 10.x, 192.168.x, ::1, …).
        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }
}
