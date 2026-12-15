<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    /**
     * Send plain-HTTP visitors to HTTPS when the app is served over HTTPS, and add hardening headers
     * plus a noindex header that keeps the app's pages out of search results.
     *
     * The CSP only limits framing, <base> and plugins. Script and style sources are not restricted,
     * because the views use inline style attributes and the Vite dev server in local development.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->secure() && str_starts_with((string) config('app.url'), 'https://')) {
            return redirect()->to('https://'.$request->getHttpHost().$request->getRequestUri(), 301);
        }

        $response = $next($request);

        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'; base-uri 'self'; object-src 'none'");
        // A private tool, not a website to be found on Google. robots.txt stays open so crawlers can read this.
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        if ($request->secure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        return $response;
    }
}
