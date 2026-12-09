<?php

namespace Modules\OpenCMU\Http;

use App\Http\Middleware\ApiAuth;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use PDOException;
use Symfony\Component\HttpFoundation\Response;

final class PilotApi
{
    public function __construct(private readonly ApiAuth $nativeAuth) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (!$request->isSecure()) {
            return response()->json(['message' => 'HTTPS is required.'], 403);
        }

        // Stock 7.0.13 includes the submitted key in its auth error. A failed lookup
        // can also include the key as a SQL binding. Keep both out of error output.
        try {
            $auth = $this->nativeAuth->handle($request, fn () => response()->noContent());
        } catch (PDOException) {
            Log::error('OpenCMU could not authenticate a pilot because the database lookup failed.');

            return response()->json(['message' => 'Pilot authentication is unavailable.'], 503);
        }

        $response = $auth->getStatusCode() === 204
            ? $next($request)
            : response()->json(['message' => 'Invalid or missing API key.'], 401);

        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
