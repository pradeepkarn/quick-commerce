<?php

namespace App\Http\Controllers;

use App\Accounts\Services\SellerApplyHandoff;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Opens the seller application from the customer app's one-time link: signs the browser in as that account (signing
 * out anyone else first) and goes on to the application, or to the seller panel if they are already a seller.
 */
class SellerApplyHandoffController extends Controller
{
    public function __invoke(Request $request, string $token, SellerApplyHandoff $handoff): RedirectResponse
    {
        $user = $handoff->redeem($token);
        if (! $user) {
            return redirect()->route('login')->with('status', 'That link has expired. Tap "Sell on WaahShop" in the app again, or sign in here.');
        }

        if (Auth::guard('web')->check()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return redirect()->route('dashboard');
    }
}
