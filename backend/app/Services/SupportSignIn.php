<?php

namespace App\Services;

use App\Makers\Http\EnsureMakerSignedIn;
use App\Makers\Models\Maker;
use App\Models\Admin;
use App\Models\User;
use DomainException;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Support sign-in (docs/prompts/support-sign-in.md): an active Super Admin signs in to a customer's, seller's or
 * artisan's account that is on the support allow-list (set by a Super Admin) and whose owner has switched consent on
 * (both needed, owner 2026-11-26), with full access. The session is kept in the browser session next
 * to the admin's own sign-in; starting, every change and ending are written to the admin activity log.
 */
class SupportSignIn
{
    /** Where the open support session is kept in the session */
    public const SESSION = 'support_session';

    /**
     * Sign in as the person. Returns where to go next.
     */
    public function start(Admin $admin, User|Maker $account, string $reason, string $returnTo): string
    {
        if (! $admin->isSuperAdmin()) {
            throw new DomainException('Only a Super Admin can sign in as a user.');
        }
        if ($account->support_allowed_at === null) {
            throw new DomainException('This account is not on the support allow-list.');
        }
        if ($account->support_access_at === null) {
            throw new DomainException('This person has not allowed support to sign in to their account.');
        }
        if ($account instanceof User && ! $account->is_active) {
            throw new DomainException('This account is switched off.');
        }

        $session = request()->session();
        if ($session->has(self::SESSION)) {
            $this->end('replaced by a new support session');
        }

        $type = $account instanceof Maker ? 'maker' : 'user';
        $reason = Str::limit(trim(strip_tags($reason)), 200, '');
        $previousWebUser = $type === 'user' ? Auth::guard('web')->id() : null;

        if ($account instanceof Maker) {
            $this->switchTo('maker', $account);
            $session->put(EnsureMakerSignedIn::SESSION_PIN, $account->pin_set_at?->getTimestamp());
            $landing = route('maker.home');
        } else {
            $this->switchTo('web', $account);
            $landing = $account->sellerProfile !== null ? route('seller.dashboard') : route('dashboard');
        }

        $session->put(self::SESSION, [
            'admin_id' => $admin->id,
            'type' => $type,
            'id' => $account->getKey(),
            'name' => (string) ($account instanceof Maker ? ($account->group_name ?: $account->name) : $account->name),
            'reason' => $reason,
            'previous_web_user' => $previousWebUser,
            'return_to' => $returnTo,
            'started_at' => now()->getTimestamp(),
            'last_seen_at' => now()->getTimestamp(),
        ]);
        $account->forceFill(['last_support_signin_at' => now(), 'last_support_admin_id' => $admin->id])->save();
        AdminActivityLogger::log('support_session.started', $account, ['reason' => $reason], $admin);

        return $landing;
    }

    /**
     * A Super Admin puts the account on the support allow-list, or takes it off (which ends any open session there).
     */
    public function setAllowed(Admin $admin, User|Maker $account, bool $allowed): void
    {
        if (! $admin->isSuperAdmin()) {
            throw new DomainException('Only a Super Admin can change the support allow-list.');
        }
        $account->forceFill(['support_allowed_at' => $allowed ? now() : null, 'support_allowed_by_admin_id' => $allowed ? $admin->id : null])->save();
        AdminActivityLogger::log($allowed ? 'support_access.listed' : 'support_access.unlisted', $account, [], $admin);
    }

    /**
     * End the open support session (if any): sign out of the person's account and give back the browser's own
     * customer sign-in. Returns the admin page to go back to.
     */
    public function end(string $how = 'ended by the admin'): ?string
    {
        $session = request()->session();
        $open = $session->get(self::SESSION);
        if (! is_array($open)) {
            return null;
        }
        $session->forget(self::SESSION);

        if ($open['type'] === 'maker') {
            $this->switchTo('maker', null);
            $session->forget(EnsureMakerSignedIn::SESSION_PIN);
        } else {
            $previous = ! empty($open['previous_web_user']) ? User::find((int) $open['previous_web_user']) : null;
            $this->switchTo('web', $previous);
        }

        $account = $this->account($open);
        AdminActivityLogger::log('support_session.ended', $account, [
            'how' => $how,
            'minutes' => (int) round((now()->getTimestamp() - (int) $open['started_at']) / 60),
        ], Admin::find((int) $open['admin_id']));

        return is_string($open['return_to'] ?? null) ? $open['return_to'] : null;
    }

    /**
     * Put this account (or nobody) on a guard without the sign-in and sign-out side steps: a support session must not
     * merge the admin's guest cart or wishlist into the person's account, or sign anyone else out. The saved password
     * check is reset, so the next request stores the new account's.
     */
    protected function switchTo(string $guard, User|Maker|null $account): void
    {
        /** @var SessionGuard $sessionGuard */
        $sessionGuard = Auth::guard($guard);
        $session = request()->session();
        if ($account === null) {
            $session->forget($sessionGuard->getName());
            $sessionGuard->forgetUser();
        } else {
            $session->put($sessionGuard->getName(), $account->getAuthIdentifier());
            $sessionGuard->setUser($account);
        }
        $session->forget('password_hash_'.$guard);
    }

    /**
     * The account the open session is signed in as.
     *
     * @param  array<string, mixed>  $open
     */
    protected function account(array $open): User|Maker|null
    {
        return $open['type'] === 'maker' ? Maker::find((int) $open['id']) : User::find((int) $open['id']);
    }

    /**
     * The open support session, or null.
     *
     * @return array<string, mixed>|null
     */
    public function current(): ?array
    {
        $open = request()->hasSession() ? request()->session()->get(self::SESSION) : null;

        return is_array($open) ? $open : null;
    }

    /**
     * On every request during a session: end it when it may no longer go on, else note the time and log changes.
     */
    public function check(Request $request): void
    {
        $open = $this->current();
        if ($open === null) {
            return;
        }

        $admin = Auth::guard('admin')->user();
        $account = $this->account($open);
        $signedInAs = $open['type'] === 'maker' ? Auth::guard('maker')->id() : Auth::guard('web')->id();
        $idleMinutes = (int) config('admin.support_sign_in.idle_minutes', 120);

        $stop = match (true) {
            ! $admin instanceof Admin || $admin->id !== (int) $open['admin_id'] => 'admin signed out',
            ! $admin->isSuperAdmin() => 'admin is no longer a Super Admin',
            $account === null || $account->support_allowed_at === null => 'taken off the support allow-list',
            $account->support_access_at === null => 'consent switched off',
            (int) $signedInAs !== (int) $open['id'] => 'signed out of the account',
            now()->getTimestamp() - (int) $open['last_seen_at'] > $idleMinutes * 60 => 'not used for '.$idleMinutes.' minutes',
            default => null,
        };
        if ($stop !== null) {
            $this->end($stop);

            return;
        }

        $request->session()->put(self::SESSION.'.last_seen_at', now()->getTimestamp());
        $this->logChange($request, $admin, $account);
    }

    /**
     * A change made during the session: a form sent, or a Livewire action (a button). Typing into a field is not a
     * change until it is saved, and values are never logged.
     */
    protected function logChange(Request $request, Admin $admin, User|Maker $account): void
    {
        if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true) || $request->routeIs('support-session.end')) {
            return;
        }

        if (str_contains($request->path(), 'livewire') && str_ends_with($request->path(), 'update')) {
            $actions = [];
            foreach ((array) $request->input('components', []) as $component) {
                $snapshot = json_decode((string) ($component['snapshot'] ?? ''), true);
                $name = is_array($snapshot) ? (string) ($snapshot['memo']['name'] ?? '') : '';
                foreach ((array) ($component['calls'] ?? []) as $call) {
                    $method = (string) ($call['method'] ?? '');
                    // Livewire's own housekeeping calls are not the user's actions
                    if ($method !== '' && ! str_starts_with($method, '$') && ! str_starts_with($method, '__')) {
                        $actions[] = ($name !== '' ? $name.' → ' : '').$method;
                    }
                }
            }
            if ($actions === []) {
                return;
            }
            $page = (string) parse_url((string) $request->headers->get('referer', ''), PHP_URL_PATH);
            AdminActivityLogger::log('support_session.action', $account, ['page' => $page, 'actions' => array_values(array_unique($actions))], $admin);

            return;
        }

        AdminActivityLogger::log('support_session.action', $account, ['page' => '/'.ltrim($request->path(), '/'), 'method' => $request->method()], $admin);
    }
}
