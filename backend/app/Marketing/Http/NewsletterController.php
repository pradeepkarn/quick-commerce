<?php

namespace App\Marketing\Http;

use App\Http\Controllers\Controller;
use App\Marketing\MarketingConsents;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

/**
 * Footer "Get offers by email" form, its confirm link, and Brevo's unsubscribe webhook (docs/prompts/brevo.md).
 */
class NewsletterController extends Controller
{
    public function __construct(private readonly MarketingConsents $consents) {}

    public function subscribe(Request $request): RedirectResponse
    {
        // A hidden field people never fill in: bots do, and are quietly ignored
        if (filled($request->input('website'))) {
            return back()->with('newsletter_status', self::SENT);
        }

        $data = $request->validateWithBag('newsletter', [
            'email' => ['required', 'string', 'email:rfc', 'max:190'],
        ], ['email.required' => 'Enter your email address.', 'email.email' => 'Enter a valid email address.']);

        $this->consents->requestNewsletter($data['email']);

        return back()->with('newsletter_status', self::SENT);
    }

    public function confirm(string $token): View
    {
        $confirmed = strlen($token) <= 64 && $this->consents->confirmNewsletter($token);

        return view('marketing.newsletter-confirmed', ['confirmed' => $confirmed]);
    }

    /**
     * Brevo calls this when someone unsubscribes or marks an offer as spam. The address includes a secret, so only
     * Brevo can use it.
     */
    public function brevoWebhook(Request $request, string $secret): JsonResponse
    {
        $expected = (string) config('services.brevo.webhook_secret');
        if ($expected === '' || ! hash_equals($expected, $secret)) {
            abort(404);
        }

        $events = array_is_list($request->all()) ? $request->all() : [$request->all()];
        foreach ($events as $event) {
            $type = (string) ($event['event'] ?? '');
            $email = (string) ($event['email'] ?? '');
            if (in_array($type, ['unsubscribed', 'spam', 'complaint'], true) && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $this->consents->unsubscribeEmail($email, 'brevo');
                Log::info('Marketing email: unsubscribed from Brevo', ['event' => $type]);
            }
        }

        return response()->json(['ok' => true]);
    }

    private const SENT = 'Thanks! Check your inbox for a confirmation link to start getting offers.';
}
