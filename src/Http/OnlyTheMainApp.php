<?php

namespace Nwidart\Modules\Http;

use Closure;
use Illuminate\Http\Request;
use Nwidart\Modules\PhpCompanion;
use Symfony\Component\HttpFoundation\Response;

/**
 * In a PHP companion, refuses every request that doesn't carry the main app's secret, with 421 as the Go
 * and Rust companions do, so the main app knows the port isn't its companion's. The secret then leaves
 * the request, so a module that shows or logs headers can't give it away.
 */
class OnlyTheMainApp
{
    public const HEADER = 'X-Module-Secret';

    public function handle(Request $request, Closure $next): Response
    {
        $secret = PhpCompanion::secret();
        $given = $request->headers->get(self::HEADER);

        if ($secret === '' || ! is_string($given) || ! hash_equals($secret, $given)) {
            return new Response('', Response::HTTP_MISDIRECTED_REQUEST);
        }

        $request->headers->remove(self::HEADER);
        $request->server->remove('HTTP_X_MODULE_SECRET');

        return $next($request);
    }
}
