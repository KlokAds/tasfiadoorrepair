<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps a copy of each public page (the full page and the in-site JSON version) for visitors who
 * are not signed in, so a page view normally needs no database query at all. The shared hosting
 * allows only a few MySQL connections at once, and crawler bursts used to use them all up.
 *
 *  - Copies live in their own folder (storage/framework/cache/pages) and are thrown away as soon
 *    as anything is saved in admin, by the billing app or by a scheduled job (AppServiceProvider).
 *  - A copy is fresh for FRESH seconds. When the database cannot be reached, an older copy (up to
 *    KEEP seconds) is shown instead of an error page.
 *  - Pages that are not in the cache yet are limited per visitor (RENDERS_PER_MINUTE), so one
 *    crawler cannot open dozens of database connections at once. Google and Bing are not limited.
 */
class PageCache
{
    public const STORE = 'pages';

    private const FRESH = 1800;

    private const KEEP = 86400;

    private const RENDERS_PER_MINUTE = 40;

    /** Only these query parameters are kept apart; any other query string (utm_, gclid, ...) skips the cache. */
    private const QUERY_KEYS = ['page', 'service', 'search', 'q'];

    private const NEVER = ['admin', 'admin/*', 'api/*', 'login', 'logout', 'setup', 'setup/*', 'install', 'up', 'search', 'search/*', 't', 'mail/*', 'cache/*', 'build/*', 'storage/*', 'preview/*', 'p/*'];

    public function handle(Request $request, Closure $next): Response
    {
        if (!$this->cacheable($request)) {
            return $next($request);
        }

        $key = $this->key($request);
        $store = Cache::store(self::STORE);
        $hit = rescue(fn () => $store->get($key), null, false);

        if (is_array($hit) && $hit['at'] + self::FRESH > time()) {
            return $this->build($hit, 'HIT');
        }

        // A page that is not cached yet costs database work: limit how fast one visitor can ask for them.
        if (!\App\Support\SystemSettings::isBot($request)) {
            $limiter = 'page-render:' . $request->ip();
            if (RateLimiter::tooManyAttempts($limiter, self::RENDERS_PER_MINUTE)) {
                if (is_array($hit)) {
                    return $this->build($hit, 'STALE');
                }

                return response()->view('errors.429', [], 429, ['Retry-After' => (string) RateLimiter::availableIn($limiter)]);
            }
            RateLimiter::hit($limiter, 60);
        }

        $response = $next($request);

        if (is_array($hit) && $this->databaseDown($response)) {
            return $this->build($hit, 'STALE');
        }

        if ($this->storable($request, $response)) {
            rescue(fn () => $store->put($key, [
                'at' => time(),
                'status' => $response->getStatusCode(),
                'content' => $response->getContent(),
                'token' => $request->hasSession() ? $request->session()->token() : null,
                'headers' => array_filter([
                    'Content-Type' => $response->headers->get('Content-Type'),
                    'Vary' => $response->headers->get('Vary'),
                    'X-Inertia' => $response->headers->get('X-Inertia'),
                    'Link' => $response->headers->get('Link'),
                    'X-Robots-Tag' => $response->headers->get('X-Robots-Tag'),
                ]),
            ], self::KEEP), null, false);
            $this->collectGarbage();
            $response->headers->set('X-Page-Cache', 'MISS');
        }

        return $response;
    }

    /** Throws away every saved page (called after any change to the website's content). */
    public static function flush(): void
    {
        rescue(fn () => Cache::store(self::STORE)->flush(), null, false);
    }

    private function cacheable(Request $request): bool
    {
        if (!$request->isMethod('GET') && !$request->isMethod('HEAD')) {
            return false;
        }
        if ($request->is(...self::NEVER) || $request->user() !== null) {
            return false;
        }
        // Inertia partial reloads and old-version requests are answered by Inertia itself.
        if ($request->header('X-Inertia-Partial-Data') || $request->header('X-Inertia-Partial-Component')) {
            return false;
        }
        foreach ($request->query->keys() as $param) {
            if (!in_array($param, self::QUERY_KEYS, true) || !is_string($request->query($param)) || mb_strlen($request->query($param)) > 80) {
                return false;
            }
        }
        // A message for this visitor (form sent, error) is in the session: show the live page.
        if ($request->hasSession()) {
            $session = $request->session();
            if ($session->has('success') || $session->has('error') || $session->has('errors') || $session->has('_old_input')) {
                return false;
            }
        }

        return true;
    }

    private function key(Request $request): string
    {
        $query = $request->query();
        ksort($query);

        return 'page:' . sha1(implode('|', [
            $request->getHost(),
            '/' . trim($request->getPathInfo(), '/'),
            http_build_query($query),
            $request->header('X-Inertia') ? 'inertia:' . $request->header('X-Inertia-Version') : 'html',
        ]));
    }

    private function storable(Request $request, Response $response): bool
    {
        if ($response->getStatusCode() !== 200 || $response->headers->has('Location')) {
            return false;
        }
        $type = (string) $response->headers->get('Content-Type');
        if ($request->header('X-Inertia') && !$response->headers->has('X-Inertia')) {
            return false;
        }

        return str_contains($type, 'text/html') || str_contains($type, 'application/json')
            || str_contains($type, 'application/xml') || str_contains($type, 'text/plain');
    }

    private function build(array $hit, string $state): Response
    {
        $content = (string) $hit['content'];
        // The page has a form token in it: give this visitor their own.
        if (!empty($hit['token']) && request()->hasSession() && ($token = request()->session()->token()) && $token !== $hit['token']) {
            $content = str_replace($hit['token'], $token, $content);
        }

        $response = response($content, $hit['status'], $hit['headers'] + ['X-Page-Cache' => $state]);
        $response->headers->set('Cache-Control', 'no-cache, private');

        return $response;
    }

    private function databaseDown(Response $response): bool
    {
        $e = $response->exception ?? null;

        return $response->getStatusCode() >= 500 && ($e instanceof QueryException || $e instanceof \PDOException
            || ($e && \App\Support\DatabaseDown::is($e)));
    }

    /** Now and then, delete copies older than KEEP (the file cache never removes them by itself). */
    private function collectGarbage(): void
    {
        if (random_int(1, 500) !== 1) {
            return;
        }
        rescue(function () {
            $limit = time() - self::KEEP - 3600;
            foreach (File::allFiles(storage_path('framework/cache/pages')) as $file) {
                if ($file->getMTime() < $limit) {
                    @unlink($file->getPathname());
                }
            }
        }, null, false);
    }
}
