<?php

namespace App\SEO\Redirects;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\GoneHttpException;
use Throwable;

/**
 * Runs when a page is not found (bootstrap/app.php): an admin redirect, then a built-in rule for old addresses, else
 * the 404 page and a log entry (docs/prompts/redirects.md).
 */
class RedirectResolver
{
    public function __construct(
        protected LegacyUrlRules $legacy,
    ) {}

    /**
     * A redirect (or 410) for this request, or null to show the normal 404 page.
     */
    public function handle(Request $request): ?Response
    {
        if (! in_array($request->method(), ['GET', 'HEAD'], true) || $request->expectsJson()) {
            return null;
        }

        $address = $request->getRequestUri();

        try {
            $outcome = $this->lookup($address, countHit: true);
        } catch (Throwable $e) {
            // A redirect lookup must never turn a 404 into a 500
            Log::warning('Redirect lookup failed', ['address' => $address, 'error' => $e->getMessage()]);

            return null;
        }

        if ($outcome === null) {
            $this->logNotFound($address, $request->headers->get('referer'));

            return null;
        }

        if ($outcome['status'] === 410) {
            // The site's usual error page, with status 410 Gone
            return app(ExceptionHandler::class)->render($request, new GoneHttpException);
        }

        return new RedirectResponse($outcome['url'], $outcome['status']);
    }

    /**
     * What would happen to an address: ['status' => 301|302|410, 'url' => …, 'via' => redirect|rule], or null for 404.
     *
     * @return array{status: int, url: string|null, via: string, redirect_id?: int}|null
     */
    public function lookup(string $address, bool $countHit = false): ?array
    {
        $candidates = RedirectPath::candidates($address);
        $redirects = SeoRedirect::whereIn('source', $candidates)->where('is_active', true)->get()->keyBy('source');

        foreach ($candidates as $candidate) {
            $redirect = $redirects->get($candidate);
            if (! $redirect) {
                continue;
            }

            if ($redirect->isGone()) {
                $countHit && $this->countHit($redirect);

                return ['status' => 410, 'url' => null, 'via' => 'redirect', 'redirect_id' => $redirect->id];
            }

            $url = $this->absolute((string) $redirect->target);
            // Never send an address to itself
            if ($url === null || in_array(RedirectPath::normalise($url), $candidates, true)) {
                continue;
            }

            $countHit && $this->countHit($redirect);

            return ['status' => $redirect->status_code, 'url' => $url, 'via' => 'redirect', 'redirect_id' => $redirect->id];
        }

        $target = $this->legacy->target($address);
        if ($target !== null && ($url = $this->absolute($target)) !== null && ! in_array(RedirectPath::normalise($url), $candidates, true)) {
            return ['status' => 301, 'url' => $url, 'via' => 'rule'];
        }

        return null;
    }

    /**
     * A target as a full URL: site paths on this site, full URLs as they are.
     */
    public function absolute(string $target): ?string
    {
        $target = trim($target);
        if ($target === '') {
            return null;
        }

        return preg_match('#^https?://#i', $target) ? $target : url('/'.ltrim($target, '/'));
    }

    /**
     * Whether an address is worth logging: not a file, not an attack probe.
     */
    public static function worthLogging(string $address): bool
    {
        $path = strtolower((string) parse_url($address, PHP_URL_PATH));

        if (preg_match('#(^|/)(\.|wp-|wordpress|cgi-bin|phpmyadmin|xmlrpc|vendor/|admin/|livewire)#', $path)) {
            return false;
        }

        // Files (images, scripts, .php…) but not old .html pages
        return ! preg_match('#\.(?!html?$)[a-z0-9]{1,5}$#', $path);
    }

    protected function logNotFound(string $address, ?string $referrer): void
    {
        if (! self::worthLogging($address)) {
            return;
        }

        try {
            $path = mb_substr(RedirectPath::normalise($address), 0, 500);
            $log = NotFoundLog::firstOrNew(['path' => $path]);
            $log->first_seen_at ??= now();
            $log->fill([
                'hits' => $log->hits + 1,
                'last_seen_at' => now(),
                'last_referrer' => $referrer ? mb_substr($referrer, 0, 500) : $log->last_referrer,
                // Failing again after it was resolved: back on the list
                'resolved_at' => null,
                'resolution' => null,
            ])->save();
        } catch (Throwable) {
            // Logging is best effort
        }
    }

    protected function countHit(SeoRedirect $redirect): void
    {
        SeoRedirect::whereKey($redirect->id)->update(['hits' => $redirect->hits + 1, 'last_hit_at' => now()]);
    }
}
