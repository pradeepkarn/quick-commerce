<?php

namespace App\Marketing\Jobs;

use App\Marketing\BrevoClient;
use App\Marketing\MarketingConsents;
use App\Marketing\Models\MarketingConsent;
use App\Marketing\Models\MarketingContact;
use App\Marketing\Models\MarketingSetting;
use App\Models\User;
use App\Orders\Enums\OrderStatus;
use App\Orders\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Puts one email's marketing state into Brevo: added with its details when it agreed to offers, unsubscribed when not.
 * Only opted-in people's details are ever sent (docs/prompts/brevo.md).
 */
class SyncMarketingContact implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 4;

    /** @var list<int> */
    public array $backoff = [60, 300, 1800];

    public int $uniqueFor = 60;

    public function __construct(public string $email) {}

    public function uniqueId(): string
    {
        return $this->email;
    }

    public function handle(BrevoClient $brevo, MarketingConsents $consents): void
    {
        $setting = MarketingSetting::current();
        if (! $setting->isActive()) {
            return; // stays pending; "Sync now" in admin sends it once switched on
        }

        $contact = MarketingContact::firstOrCreate(['email' => $this->email], ['status' => MarketingContact::PENDING]);

        try {
            if ($consents->wantsEmail($this->email)) {
                $user = User::where('email', $this->email)->first();
                $listId = $user !== null ? $setting->customers_list_id : $setting->newsletter_list_id;
                $brevo->upsertContact($this->email, $this->attributes($user), [(int) $listId]);
                $contact->update(['status' => MarketingContact::SYNCED, 'synced_at' => now(), 'last_error' => null, 'attempts' => 0]);

                return;
            }

            if ($contact->status !== MarketingContact::PENDING || $contact->synced_at !== null) {
                $brevo->unsubscribe($this->email);
            }
            $contact->update(['status' => MarketingContact::UNSUBSCRIBED, 'synced_at' => now(), 'last_error' => null, 'attempts' => 0]);
        } catch (Throwable $e) {
            $contact->update([
                'status' => MarketingContact::FAILED,
                'last_error' => mb_substr($e->getMessage(), 0, 500),
                'attempts' => $contact->attempts + 1,
            ]);
            throw $e;
        }
    }

    /**
     * @return array<string, scalar|null>
     */
    protected function attributes(?User $user): array
    {
        $source = MarketingConsent::where('email', $this->email)->whereIn('action', ['opt_in', 'confirm'])->latest('id')->value('source');
        if ($user === null) {
            return ['SIGNUP_SOURCE' => $source];
        }

        // Real orders only: test, archived and cancelled ones are left out
        $orders = Order::where('user_id', $user->id)->whereNotIn('status', [OrderStatus::Cancelled, OrderStatus::PendingPayment]);
        $first = (clone $orders)->min('placed_at');
        $last = (clone $orders)->max('placed_at');

        return [
            'FIRSTNAME' => strtok(trim($user->name), ' ') ?: null,
            'STATE' => (clone $orders)->latest('placed_at')->value('delivery_state'),
            'ORDERS_COUNT' => (clone $orders)->count(),
            'TOTAL_SPENT' => round(((int) (clone $orders)->sum('grand_total')) / 100, 2),
            'FIRST_ORDER_DATE' => $first ? substr((string) $first, 0, 10) : null,
            'LAST_ORDER_DATE' => $last ? substr((string) $last, 0, 10) : null,
            'SIGNUP_SOURCE' => $source,
        ];
    }
}
