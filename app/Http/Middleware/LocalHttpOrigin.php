<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Support\Facades\URL;

class LocalHttpOrigin
{
    public function handle($request, Closure $next)
    {
        // Check the direct peer, not a client-supplied forwarding header.
        $local = in_array($request->server('REMOTE_ADDR'), ['127.0.0.1', '::1'], true)
            && in_array($request->getHost(), ['localhost', '127.0.0.1', '[::1]'], true)
            && $request->getPort() === 8443
            && ! $request->isSecure();

        if (! $local) {
            return $next($request);
        }

        $original = config('session');
        URL::useOrigin($request->getSchemeAndHttpHost());
        URL::forceScheme('http');
        URL::useAssetOrigin($request->getSchemeAndHttpHost());
        config(['session.secure' => false, 'session.domain' => null]);

        try {
            return $next($request);
        } finally {
            config(['session' => $original]);
            URL::useOrigin(config('app.url'));
            URL::forceScheme(parse_url(config('app.url'), PHP_URL_SCHEME));
            URL::useAssetOrigin(config('app.asset_url'));
        }
    }
}
