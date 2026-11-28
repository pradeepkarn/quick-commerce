<?php

namespace App\Makers\Http;

use App\Makers\MakerText;
use App\Makers\Models\Maker;
use App\Makers\Models\MakerSubmission;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Small actions on the maker's own pages (A4a): their language, and signing out. Signing out only ends the maker's
 * sign-in; a customer or admin signed in on the same browser stays signed in.
 */
class MakerSessionController
{
    public function language(Request $request, string $lang): RedirectResponse
    {
        $lang = MakerText::supports($lang) ? $lang : 'hi';
        $request->session()->put('maker_lang', $lang);

        $maker = Auth::guard('maker')->user();
        if ($maker instanceof Maker) {
            $maker->forceFill(['language' => $lang])->save();
        }

        return redirect()->back(fallback: route('maker.home'));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('maker')->logout();
        $request->session()->forget([EnsureMakerSignedIn::SESSION_PIN]);
        $request->session()->regenerateToken();

        return redirect()->route('maker.login');
    }

    /** A4b: a photo of the maker's own product (only theirs) */
    public function photo(int $submission, int $index): Response
    {
        $maker = EnsureMakerSignedIn::current();
        $found = $maker !== null ? MakerSubmission::where('maker_id', $maker->id)->find($submission) : null;
        abort_if($found === null, 404);

        return MakerFileController::photoResponse($found, $index);
    }
}
