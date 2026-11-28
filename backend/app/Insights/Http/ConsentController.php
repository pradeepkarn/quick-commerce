<?php

namespace App\Insights\Http;

use App\Insights\Models\InsightConsent;
use App\Insights\Models\InsightVisitor;
use App\Insights\VisitorTracker;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;

/**
 * Saves the cookie banner choice and keeps it as the record of consent (docs/prompts/visitor-insights.md).
 */
class ConsentController
{
    public function __invoke(Request $request, VisitorTracker $tracker): RedirectResponse
    {
        $choice = $request->validate(['choice' => ['required', 'in:all,essential'], 'referrer' => ['nullable', 'string', 'max:2000']])['choice'];
        $version = $tracker->settings()->banner_version;
        $userId = Auth::guard('web')->id();

        $visitorId = VisitorTracker::cookieValue($request, VisitorTracker::VISITOR_COOKIE);
        $visitorId = Str::isUlid($visitorId) ? $visitorId : null;

        Cookie::queue(VisitorTracker::makeCookie(VisitorTracker::CONSENT_COOKIE, $choice.'.'.$version));

        if ($choice === 'all') {
            $visitorId ??= (string) Str::ulid();
            Cookie::queue(VisitorTracker::makeCookie(VisitorTracker::VISITOR_COOKIE, $visitorId));

            $visitor = InsightVisitor::find($visitorId) ?? new InsightVisitor(['id' => $visitorId, 'first_seen_at' => now()]);
            if ($visitor->landing_path === null) {
                // The banner sends the page it was on and the outside site the visitor first came from
                $visitor->forceFill($tracker->arrivalDetails(
                    $tracker->sitePath((string) $request->headers->get('referer', '')),
                    $tracker->externalReferrer((string) $request->input('referrer', '')),
                ));
            }
            $visitor->forceFill(['consent_choice' => 'all', 'consent_version' => $version, 'last_seen_at' => now()]);
            if (is_int($userId)) {
                $visitor->user_id = $userId;
            }
            $visitor->save();
        } else {
            // Withdrawn: nothing more is recorded, and the browser forgets its visitor ID
            if ($visitorId !== null) {
                InsightVisitor::whereKey($visitorId)->update(['consent_choice' => 'essential', 'consent_version' => $version]);
            }
            Cookie::queue(Cookie::forget(VisitorTracker::VISITOR_COOKIE));
        }

        InsightConsent::create([
            'visitor_id' => $visitorId,
            'user_id' => $userId,
            'choice' => $choice,
            'version' => $version,
        ]);

        return redirect()->back(fallback: route('home'));
    }
}
