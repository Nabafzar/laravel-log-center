<?php

declare(strict_types=1);

namespace Nabafzar\LogCenter\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Decides who may open the log viewer. Authentication alone is not enough:
 * in an app with public sign-up, every customer would be able to read the
 * logs. Define the `viewLogCenter` gate to choose who gets in; without it,
 * the viewer is only available in the local environment.
 */
final class AuthorizeLogViewer
{
    public const GATE = 'viewLogCenter';

    private const HEADERS = [
        'X-Frame-Options' => 'DENY',
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'no-referrer',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($this->allowed($request), Response::HTTP_FORBIDDEN);

        $response = $next($request);

        // Log contents are sensitive: keep them out of shared and browser
        // caches, out of frames on other sites, and keep the page URL (file
        // path, search term) out of the Referer header.
        foreach (self::HEADERS as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        // Symfony always fills in a Cache-Control default, so it cannot be
        // tested with has(); the live tail stream already sends no-store.
        if (! str_contains((string) $response->headers->get('Cache-Control'), 'no-store')) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }

    private function allowed(Request $request): bool
    {
        if (Gate::has(self::GATE)) {
            return Gate::forUser($request->user())->allows(self::GATE);
        }

        return app()->environment('local');
    }
}
