<?php

namespace App\Insights;

use App\Insights\Models\InsightEvent;
use App\Insights\Models\InsightSetting;
use App\Insights\Models\InsightVisitor;
use App\Models\Category;
use App\Models\Vertical;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie as SymfonyCookie;
use Throwable;

/**
 * Records what a visitor does, only after they allowed personalisation (docs/prompts/visitor-insights.md).
 *
 * One instance per request. Events are kept in memory and written after the response is sent, so pages are not
 * slowed; nothing here ever throws into a page.
 */
class VisitorTracker
{
    public const CONSENT_COOKIE = 'kh_consent';

    public const VISITOR_COOKIE = 'kh_vid';

    public const COOKIE_MINUTES = 60 * 24 * 365;

    private const BOTS = '/bot|crawl|spider|slurp|mediapartners|facebookexternalhit|whatsapp|telegram|preview|lighthouse|'
        .'pagespeed|headless|phantom|puppeteer|playwright|selenium|curl|wget|python|httpclient|okhttp|java\/|go-http|'
        .'axios|node-fetch|monitor|uptime|pingdom|scanner|feedfetcher|validator/i';

    private ?InsightSetting $setting = null;

    private ?bool $enabled = null;

    private ?string $visitorId = null;

    /** @var list<array<string, mixed>> */
    private array $buffer = [];

    private bool $flushRegistered = false;

    private ?int $requestKey = null;

    /**
     * The current request. Queue workers and tests handle many requests with one tracker, so what was worked out
     * for an earlier request is forgotten (anything not yet written is kept).
     */
    private function request(): Request
    {
        /** @var Request $request */
        $request = app('request');
        if ($this->requestKey !== spl_object_id($request)) {
            $this->requestKey = spl_object_id($request);
            $this->setting = null;
            $this->enabled = null;
            $this->visitorId = null;
        }

        return $request;
    }

    public function settings(): InsightSetting
    {
        $this->request();

        return $this->setting ??= InsightSetting::current();
    }

    /**
     * The visitor's choice for the current banner version: all, essential, or null when they have not chosen.
     */
    public function consentChoice(): ?string
    {
        $value = self::cookieValue($this->request(), self::CONSENT_COOKIE);
        if (! preg_match('/^(all|essential)\.(\d+)$/', $value, $m)) {
            return null;
        }

        return (int) $m[2] === $this->settings()->banner_version ? $m[1] : null;
    }

    /**
     * Show the banner: tracking is on and the visitor has not chosen. A browser sending Global Privacy Control has
     * already said no, so it is not asked (it can still allow from "Cookie choices").
     */
    public function shouldAsk(): bool
    {
        return $this->settings()->tracking_enabled
            && $this->consentChoice() === null
            && $this->request()->header('Sec-GPC') !== '1';
    }

    /**
     * Whether anything may be recorded for this request.
     */
    public function enabled(): bool
    {
        $this->request();
        if ($this->enabled !== null) {
            return $this->enabled;
        }

        try {
            return $this->enabled = $this->consentChoice() === 'all'
                && $this->settings()->tracking_enabled
                && ! $this->isBot()
                && ! in_array((string) $this->request()->ip(), $this->settings()->excludedIps(), true)
                && ! Auth::guard('admin')->check();
        } catch (Throwable $e) {
            report($e);

            return $this->enabled = false;
        }
    }

    public function isBot(): bool
    {
        $agent = (string) $this->request()->userAgent();

        return $agent === '' || preg_match(self::BOTS, $agent) === 1;
    }

    /**
     * Storefront pages only: never the admin or seller areas, Livewire's own requests or files.
     */
    public function isTrackablePage(): bool
    {
        $admin = trim((string) config('admin.path', 'admin'), '/');

        return $this->request()->isMethod('GET')
            && ! $this->request()->hasHeader('X-Livewire')
            && ! $this->request()->is($admin, $admin.'/*', 'seller', 'seller/*', 'livewire/*', 'up', 'storage/*', '*.xml', '*.txt')
            && ! $this->request()->expectsJson();
    }

    /**
     * The visitor ID from the cookie, or a new one (its cookie queued) when the visitor allowed tracking.
     */
    public function visitorId(): ?string
    {
        $this->request();
        if ($this->visitorId !== null) {
            return $this->visitorId;
        }

        $id = self::cookieValue($this->request(), self::VISITOR_COOKIE);
        if (! Str::isUlid($id)) {
            $id = (string) Str::ulid();
            Cookie::queue(self::makeCookie(self::VISITOR_COOKIE, $id));
        }

        return $this->visitorId = $id;
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public function record(string $type, ?string $subjectType = null, ?int $subjectId = null, array $meta = [], ?string $searchQuery = null, ?int $resultCount = null): void
    {
        try {
            if (! $this->enabled()) {
                return;
            }

            $this->push([
                'visitor_id' => $this->visitorId(),
                'user_id' => Auth::guard('web')->id(),
                'type' => $type,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'path' => $this->currentPath(),
                'search_query' => $searchQuery !== null ? Str::limit(Str::squish($searchQuery), 197) : null,
                'result_count' => $resultCount,
                'meta' => $meta === [] ? null : json_encode($meta),
                'created_at' => now(),
            ]);

            // The same moment for Instagram and Facebook ads, when the Meta Pixel is on
            app(MetaPixel::class)->capture($type, $subjectType, $subjectId, $meta, $searchQuery);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * A product list was shown: a search (with how many were found) and the category or vertical being browsed.
     *
     * @param  Closure(): int  $total  only called when recording
     */
    public function recordBrowse(string $query, string $category, string $vertical, Closure $total): void
    {
        try {
            if (! $this->enabled()) {
                return;
            }

            if (filled(trim($query))) {
                $this->record('search', searchQuery: $query, resultCount: $total(), meta: array_filter(['category' => $category, 'vertical' => $vertical]));
            }
            if ($category !== '' && ($id = Category::where('slug', $category)->value('id'))) {
                $this->record('category_view', 'category', (int) $id);
            }
            if ($vertical !== '' && ($id = Vertical::where('slug', $vertical)->value('id'))) {
                $this->record('category_view', 'vertical', (int) $id);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Something that can happen away from the customer's browser (an order placed from a payment webhook): recorded
     * on this browser when it is theirs, otherwise on the last browser they allowed tracking on.
     *
     * @param  array<string, mixed>  $meta
     */
    public function recordForUser(int $userId, string $type, ?string $subjectType = null, ?int $subjectId = null, array $meta = []): void
    {
        try {
            if ($this->enabled() && Auth::guard('web')->id() === $userId) {
                $this->record($type, $subjectType, $subjectId, $meta);

                return;
            }
            if (! $this->settings()->tracking_enabled) {
                return;
            }

            $visitorId = InsightVisitor::where('user_id', $userId)->where('consent_choice', 'all')->latest('last_seen_at')->value('id');
            if ($visitorId === null) {
                return;
            }

            $this->push([
                'visitor_id' => $visitorId,
                'user_id' => $userId,
                'type' => $type,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'path' => null,
                'search_query' => null,
                'result_count' => null,
                'meta' => $meta === [] ? null : json_encode($meta),
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Write what was recorded: update the visitor (and link them to the signed-in customer), then the events.
     */
    public function flush(): void
    {
        $events = $this->buffer;
        $this->buffer = [];
        if ($events === []) {
            return;
        }

        try {
            if ($this->visitorId !== null && collect($events)->contains('visitor_id', $this->visitorId)) {
                $this->touchVisitor($this->visitorId);
            }

            InsightEvent::insert($events);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function pending(): array
    {
        return $this->buffer;
    }

    /**
     * A cookie as text; a crafted one sent as a list (kh_vid[]=…) reads as empty.
     */
    public static function cookieValue(Request $request, string $name): string
    {
        $value = $request->cookie($name);

        return is_string($value) ? $value : '';
    }

    /**
     * @param  non-empty-string  $name
     */
    public static function makeCookie(string $name, string $value, ?int $minutes = null): SymfonyCookie
    {
        return cookie($name, $value, $minutes ?? self::COOKIE_MINUTES, null, null, null, true, false, 'lax');
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function push(array $event): void
    {
        $this->buffer[] = $event;

        // Console and queue work have no "after the response": write straight away
        if (app()->runningInConsole()) {
            $this->flush();

            return;
        }

        if (! $this->flushRegistered) {
            $this->flushRegistered = true;
            app()->terminating(fn () => $this->flush());
        }
    }

    private function touchVisitor(string $id): void
    {
        $userId = Auth::guard('web')->id();
        $now = now();

        $visitor = InsightVisitor::find($id) ?? new InsightVisitor(['id' => $id, 'first_seen_at' => $now]);
        // Where they came from, unless the banner already saved it
        if ($visitor->landing_path === null) {
            $visitor->forceFill($this->arrivalDetails($this->currentPath(), $this->externalReferrer((string) $this->request()->headers->get('referer', ''))));
        }

        $visitor->consent_choice = 'all';
        $visitor->consent_version = $this->settings()->banner_version;
        $visitor->last_seen_at = $now;

        // Signing in links the visitor to the customer; their earlier anonymous events follow
        $linking = is_int($userId) && $visitor->user_id !== $userId;
        if ($linking) {
            $visitor->user_id = $userId;
        }
        $visitor->save();

        if ($linking) {
            InsightEvent::where('visitor_id', $id)->whereNull('user_id')->update(['user_id' => $userId]);
        }
    }

    /**
     * Where a new visitor arrived: the first page (with its UTM tags), the outside site that sent them, their device.
     *
     * @return array{landing_path: string, referrer: string|null, utm_source: string|null, utm_medium: string|null, utm_campaign: string|null, device: string}
     */
    public function arrivalDetails(?string $page, ?string $externalReferrer): array
    {
        $page = $page !== null && $page !== '' ? $page : '/';
        parse_str((string) parse_url($page, PHP_URL_QUERY), $query);
        $utm = function (string $key) use ($query): ?string {
            $value = $query[$key] ?? null;

            return is_string($value) && $value !== '' ? Str::limit(strip_tags($value), 97) : null;
        };

        return [
            'landing_path' => Str::limit($page, 497),
            'referrer' => $externalReferrer,
            'utm_source' => $utm('utm_source'),
            'utm_medium' => $utm('utm_medium'),
            'utm_campaign' => $utm('utm_campaign'),
            'device' => $this->device(),
        ];
    }

    /**
     * A full address on this site as a path with its query, or null for another site.
     */
    public function sitePath(string $url): ?string
    {
        if ($url === '' || parse_url($url, PHP_URL_HOST) !== $this->request()->getHost()) {
            return null;
        }
        $query = parse_url($url, PHP_URL_QUERY);

        return Str::limit('/'.ltrim((string) parse_url($url, PHP_URL_PATH), '/').($query ? '?'.$query : ''), 497);
    }

    /**
     * Another site's address without its query (it can carry that site's tracking or personal details).
     */
    public function externalReferrer(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (! is_string($host) || $host === '' || $host === $this->request()->getHost()) {
            return null;
        }
        $scheme = parse_url($url, PHP_URL_SCHEME);

        return Str::limit((in_array($scheme, ['http', 'https'], true) ? $scheme : 'https').'://'.$host.(parse_url($url, PHP_URL_PATH) ?: ''), 497);
    }

    /**
     * The storefront page this happened on. Livewire actions are posted to /livewire/update, so their page is the
     * one they were sent from.
     */
    private function currentPath(): ?string
    {
        if ($this->request()->hasHeader('X-Livewire')) {
            return $this->sitePath((string) $this->request()->headers->get('referer', ''));
        }

        $query = $this->request()->getQueryString();

        return Str::limit('/'.ltrim($this->request()->path(), '/').($query ? '?'.$query : ''), 497);
    }

    private function device(): string
    {
        $agent = (string) $this->request()->userAgent();

        return match (true) {
            (bool) preg_match('/iPad|Tablet|PlayBook|Silk|Kindle/i', $agent) => 'tablet',
            (bool) preg_match('/Mobi|Android|iPhone|iPod|Opera Mini|IEMobile/i', $agent) => 'mobile',
            default => 'desktop',
        };
    }
}
