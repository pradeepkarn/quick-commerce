<?php

namespace App\Marketing;

use App\Mail\NewsletterConfirmMail;
use App\Marketing\Jobs\SyncMarketingContact;
use App\Marketing\Models\MarketingConsent;
use App\Marketing\Models\MarketingContact;
use App\Marketing\Models\NewsletterSubscriber;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Who agreed to offers by email, and the proof (docs/prompts/brevo.md). Every answer is logged in marketing_consents
 * and queued for Brevo. Opting out of marketing never affects order emails.
 */
class MarketingConsents
{
    public const SOURCES = ['signup', 'checkout', 'settings', 'footer', 'brevo', 'admin'];

    /** A signed-in customer's answer (sign-up, checkout or settings). */
    public function setForUser(User $user, bool $agreed, string $source): void
    {
        $changed = (bool) $user->marketing_email !== $agreed || $user->marketing_email_at === null;
        $wasWanted = filled($user->email) && $this->wantsEmail((string) $user->email);

        $user->forceFill(['marketing_email' => $agreed, 'marketing_email_at' => now()])->save();
        if (! $changed || blank($user->email)) {
            return;
        }

        $this->log((string) $user->email, $user->id, $agreed ? 'opt_in' : 'opt_out', $source);
        if (! $agreed && ! $wasWanted) {
            return; // a first "no": nothing to remove anywhere
        }
        if (! $agreed) {
            // The same address may also be on the newsletter list: one "no" stops both
            NewsletterSubscriber::where('email', $this->normalise((string) $user->email))
                ->where('status', '!=', NewsletterSubscriber::UNSUBSCRIBED)
                ->update(['status' => NewsletterSubscriber::UNSUBSCRIBED, 'unsubscribed_at' => now()]);
        }
        $this->queueSync((string) $user->email);
    }

    /**
     * A visitor typed their email in the footer form: send a confirm link. The reply is the same whatever happens, so
     * the form never tells anyone whether an address is already known.
     */
    public function requestNewsletter(string $email, string $source = 'footer'): void
    {
        $email = $this->normalise($email);
        $subscriber = NewsletterSubscriber::firstOrNew(['email' => $email]);
        if ($subscriber->exists && $subscriber->status === NewsletterSubscriber::SUBSCRIBED) {
            return;
        }

        $subscriber->fill([
            'status' => NewsletterSubscriber::PENDING,
            'confirm_token' => Str::random(48),
            'source' => $source,
            'user_id' => User::where('email', $email)->value('id'),
        ])->save();

        $this->log($email, $subscriber->user_id, 'pending', $source);
        Mail::to($email)->queue(new NewsletterConfirmMail((string) $subscriber->confirm_token));
    }

    /** The visitor clicked the confirm link. Returns false for an unknown or used link. */
    public function confirmNewsletter(string $token): bool
    {
        $subscriber = NewsletterSubscriber::where('confirm_token', $token)->where('status', NewsletterSubscriber::PENDING)->first();
        if ($subscriber === null || $subscriber->updated_at?->lt(now()->subDays(7))) {
            return false;
        }

        $subscriber->update(['status' => NewsletterSubscriber::SUBSCRIBED, 'confirm_token' => null, 'confirmed_at' => now(), 'unsubscribed_at' => null]);
        $this->log($subscriber->email, $subscriber->user_id, 'confirm', $subscriber->source);

        // They proved they own the address, so an account with it is opted in too
        $user = User::where('email', $subscriber->email)->first();
        if ($user !== null && ! $user->marketing_email) {
            $user->forceFill(['marketing_email' => true, 'marketing_email_at' => now()])->save();
        }

        $this->queueSync($subscriber->email);

        return true;
    }

    /** Stops offers to an address everywhere: the account, the newsletter list and Brevo. */
    public function unsubscribeEmail(string $email, string $source): void
    {
        $email = $this->normalise($email);
        $user = User::where('email', $email)->first();
        $wanted = $this->wantsEmail($email);

        if ($user !== null) {
            $user->forceFill(['marketing_email' => false, 'marketing_email_at' => now()])->save();
        }
        NewsletterSubscriber::where('email', $email)->where('status', '!=', NewsletterSubscriber::UNSUBSCRIBED)
            ->update(['status' => NewsletterSubscriber::UNSUBSCRIBED, 'unsubscribed_at' => now(), 'confirm_token' => null]);

        if ($wanted) {
            $this->log($email, $user?->id, 'opt_out', $source);
        }

        if ($source === 'brevo') {
            // Already unsubscribed there: just record it
            MarketingContact::updateOrCreate(['email' => $email], ['status' => MarketingContact::UNSUBSCRIBED, 'last_error' => null]);

            return;
        }
        $this->queueSync($email);
    }

    public function wantsEmail(string $email): bool
    {
        $email = $this->normalise($email);

        return User::where('email', $email)->where('marketing_email', true)->exists()
            || NewsletterSubscriber::where('email', $email)->where('status', NewsletterSubscriber::SUBSCRIBED)->exists();
    }

    /** Refreshes an opted-in customer's details in Brevo (after an order). Does nothing for anyone else. */
    public function refresh(User $user): void
    {
        if ($user->marketing_email && filled($user->email)) {
            $this->queueSync((string) $user->email);
        }
    }

    public function queueSync(string $email): void
    {
        $email = $this->normalise($email);
        MarketingContact::firstOrCreate(['email' => $email], ['status' => MarketingContact::PENDING]);

        // Sent once the change is saved, so the job sees it
        DB::afterCommit(fn () => SyncMarketingContact::dispatch($email));
    }

    private function log(string $email, ?int $userId, string $action, string $source): void
    {
        $request = app()->runningInConsole() ? null : request();

        MarketingConsent::create([
            'email' => $this->normalise($email),
            'user_id' => $userId,
            'action' => $action,
            'source' => in_array($source, self::SOURCES, true) ? $source : 'admin',
            'ip' => $request?->ip(),
            'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 255) : null,
        ]);
    }

    private function normalise(string $email): string
    {
        return mb_strtolower(trim($email));
    }
}
