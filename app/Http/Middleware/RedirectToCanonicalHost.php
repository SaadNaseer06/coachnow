<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * CoachNear rebrand (Dec 2026): visitors on an old address (coachnow.online, www.*) are sent to the
 * same page on the main address with a permanent redirect, so old links in emails and texts keep working.
 *
 * Only page visits (GET/HEAD) are redirected. Anything posted to an old address, such as Stripe's
 * webhook, is handled where it lands, because Stripe treats a redirect as a failed delivery.
 * Off until COACHNOW_CANONICAL_HOST and COACHNOW_REDIRECT_HOSTS are set.
 */
class RedirectToCanonicalHost
{
    public function handle(Request $request, Closure $next): Response
    {
        $canonical = strtolower(trim((string) config('coachnow.domain.canonical_host')));
        $oldHosts = (array) config('coachnow.domain.redirect_hosts', []);

        if ($canonical === '' || $oldHosts === [] || ! in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return $next($request);
        }

        $host = strtolower($request->getHost());
        if ($host === $canonical || ! in_array($host, $oldHosts, true)) {
            return $next($request);
        }

        return redirect()->away('https://'.$canonical.$request->getRequestUri(), 301);
    }
}
