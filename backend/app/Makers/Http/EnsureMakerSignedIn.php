<?php

namespace App\Makers\Http;

use App\Makers\Models\Maker;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * The maker's own pages (A4a): signed in with the `maker` guard, still active, and on the PIN they signed in with
 * (a new PIN from admin signs every phone out). `pin` mode is the choose-your-PIN page itself; every other page first
 * sends a maker with an admin-set PIN there.
 */
class EnsureMakerSignedIn
{
    public const SESSION_PIN = 'maker_pin_at';

    /**
     * The signed-in maker for actions on their pages (Livewire's later requests don't pass the route middleware), or
     * null when they may not act: not signed in, no longer active, or their PIN was changed elsewhere.
     */
    public static function current(): ?Maker
    {
        $maker = Auth::guard('maker')->user();

        return $maker instanceof Maker && $maker->canSignIn() && session(self::SESSION_PIN) === $maker->pin_set_at?->getTimestamp()
            ? $maker : null;
    }

    public function handle(Request $request, Closure $next, string $mode = 'ready'): Response
    {
        $guard = Auth::guard('maker');
        $maker = $guard->user();

        if ($maker instanceof Maker && $guard->viaRemember() && ! $request->session()->has(self::SESSION_PIN)) {
            // Back through "stay signed in": the remember cookie is cleared with every new PIN, so this one is current
            $request->session()->put(self::SESSION_PIN, $maker->pin_set_at?->getTimestamp());
        }

        if (! $maker instanceof Maker || ! $maker->canSignIn() || $request->session()->get(self::SESSION_PIN) !== $maker->pin_set_at?->getTimestamp()) {
            if ($maker !== null) {
                $guard->logout();
                $request->session()->forget(self::SESSION_PIN);
            }

            return redirect()->route('maker.login');
        }

        if ($mode !== 'pin' && $maker->pin_must_change) {
            return redirect()->route('maker.pin');
        }

        return $next($request);
    }
}
