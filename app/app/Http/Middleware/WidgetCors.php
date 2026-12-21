<?php

namespace App\Http\Middleware;

use App\Models\Website;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class WidgetCors
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $origin = $request->header('Origin');
        if (! is_string($origin) || strlen($origin) > 255 || ! Website::currentlyClaimed()->where('origin', $origin)->exists()) {
            return response()->json(['error' => ['code' => 'origin_not_allowed', 'message' => 'A currently verified website origin is required.']], 403);
        }
        try {
            $response = $request->isMethod('OPTIONS') ? response()->noContent() : $next($request);
        } catch (ValidationException $error) {
            $response = response()->json(['error' => ['code' => 'validation_failed', 'message' => 'Check your widget request.']], 422);
        } catch (ModelNotFoundException) {
            $response = response()->json(['error' => ['code' => 'widget_not_found']], 404);
        }
        $response->headers->set('Access-Control-Allow-Origin', $origin);
        $response->headers->set('Access-Control-Allow-Methods', 'POST, OPTIONS');
        $response->headers->set('Access-Control-Allow-Headers', 'Authorization, Content-Type, Idempotency-Key');
        $response->headers->set('Access-Control-Max-Age', '300');
        $response->headers->set('Vary', 'Origin', false);

        return $response;
    }
}
