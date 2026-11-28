<?php

namespace App\Http\Controllers\Admin;

use App\Makers\Models\Maker;
use App\Models\Admin;
use App\Models\User;
use App\Services\SupportSignIn;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Support sign-in (docs/prompts/support-sign-in.md): a Super Admin starts a session as a customer, seller or artisan
 * who allowed it, and ends it from the bar shown on every page.
 */
class SupportSessionController
{
    public function start(Request $request, SupportSignIn $support, string $type, int $id): RedirectResponse
    {
        $admin = Auth::guard('admin')->user();
        abort_unless($admin instanceof Admin && $admin->isSuperAdmin(), 403);

        $account = $type === 'maker' ? Maker::findOrFail($id) : User::findOrFail($id);
        try {
            $landing = $support->start($admin, $account, (string) $request->input('reason', ''), url()->previous());
        } catch (DomainException $e) {
            return back()->with('support_session_error', $e->getMessage());
        }

        return redirect()->to($landing);
    }

    /** Put the account on the support allow-list, or take it off */
    public function allow(Request $request, SupportSignIn $support, string $type, int $id): RedirectResponse
    {
        $admin = Auth::guard('admin')->user();
        abort_unless($admin instanceof Admin && $admin->isSuperAdmin(), 403);

        $account = $type === 'maker' ? Maker::findOrFail($id) : User::findOrFail($id);
        $support->setAllowed($admin, $account, $request->boolean('allowed'));

        return back();
    }

    public function end(SupportSignIn $support): RedirectResponse
    {
        $returnTo = $support->end();

        return redirect()->to($returnTo ?? (Auth::guard('admin')->check() ? route('admin.dashboard') : url('/')));
    }
}
