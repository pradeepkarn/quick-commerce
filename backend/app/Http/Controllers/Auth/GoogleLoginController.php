<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\CustomerSignIn;
use App\Support\GoogleAccounts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirect;
use Throwable;

/**
 * "Continue with Google" for customers, and the One Tap popup on store pages. A Google account signs into the
 * customer it was linked to, else into the customer with the same verified email, else creates a customer
 * (App\Support\GoogleAccounts).
 */
class GoogleLoginController extends Controller
{
    public static function enabled(): bool
    {
        return filled(config('services.google.client_id')) && filled(config('services.google.client_secret'));
    }

    /**
     * One Tap needs only the client ID; it can be switched off with GOOGLE_ONE_TAP=false.
     */
    public static function oneTapEnabled(): bool
    {
        return self::enabled() && (bool) config('services.google.one_tap', true);
    }

    public function redirect(): SymfonyRedirect
    {
        abort_unless(self::enabled(), 404);

        return Socialite::driver('google')->redirect();
    }

    public function callback(Request $request, GoogleAccounts $accounts): RedirectResponse
    {
        abort_unless(self::enabled(), 404);

        // The customer pressed Cancel on Google's screen
        if ($request->filled('error')) {
            return $this->backToLogin(__('Google sign-in was cancelled.'));
        }

        try {
            $google = Socialite::driver('google')->user();
        } catch (InvalidStateException) {
            return $this->backToLogin(__('That sign-in link expired. Please try again.'));
        } catch (Throwable $e) {
            report($e);

            return $this->backToLogin(__('We could not reach Google. Please try again.'));
        }

        if (($google->user['email_verified'] ?? false) !== true) {
            return $this->backToLogin(__('Your Google account has no verified email. Use your mobile number instead.'));
        }

        $user = $accounts->resolve((string) $google->getId(), (string) $google->getEmail(), $google->getName());
        if (! $user instanceof User) {
            return $this->backToLogin($user);
        }

        try {
            return redirect()->to(CustomerSignIn::complete($user));
        } catch (InvalidArgumentException $e) {
            return $this->backToLogin($e->getMessage());
        }
    }

    /**
     * The One Tap popup's credential, posted by the page (with its CSRF token). Signs in and says where to go:
     * back to the page it was on, or the account's next step (two-factor challenge).
     */
    public function oneTap(Request $request, GoogleAccounts $accounts): JsonResponse
    {
        abort_unless(self::oneTapEnabled(), 404);

        $claims = $accounts->verifyIdToken((string) $request->input('credential', ''));
        if ($claims === null) {
            return response()->json(['message' => __('We could not sign you in with Google. Please try again.')], 422);
        }

        $user = $accounts->resolve($claims['id'], $claims['email'], $claims['name']);
        if (! $user instanceof User) {
            return response()->json(['message' => $user], 422);
        }

        // Come back to the page the popup was on (a path on this site only)
        $back = (string) $request->input('return', '/');
        if (! str_starts_with($back, '/') || str_starts_with($back, '//') || str_contains($back, '\\')) {
            $back = '/';
        }
        session()->put('url.intended', url($back));

        try {
            return response()->json(['redirect' => CustomerSignIn::complete($user)]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    protected function backToLogin(string $message): RedirectResponse
    {
        return redirect()->route('login')->with('status', $message);
    }
}
