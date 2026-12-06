<?php

namespace App\Accounts\Services;

use App\Accounts\Exceptions\AccountDeletionBlocked;
use App\Helpdesk\Contracts\AccountDeletionRequestsInterface;
use App\Models\CustomerApiToken;
use App\Models\CustomerOrderTransaction;
use App\Models\User;

/**
 * Deletes an account the person asked to delete (web settings and the app's DELETE /me).
 *
 * Accounts with orders are anonymized (orders, invoices and settlements must stay), the rest are deleted.
 * While self-deletion is switched off (`app.account_self_delete`), the app request becomes a support ticket instead.
 */
class AccountDeletionService
{
    public function __construct(private readonly AccountDeletionRequestsInterface $requests) {}

    public function selfDeleteEnabled(): bool
    {
        return (bool) config('app.account_self_delete');
    }

    /** Why the account can't be deleted right now, or null when it can. */
    public function blocker(User $user): ?string
    {
        if ($user->hasOpenOrders() || ($user->sellerProfile && $user->sellerProfile->hasOpenOrders())) {
            return 'Cannot delete your account while you have active or undelivered orders (as customer or seller).';
        }

        // Refunds in progress need the account (to pay the customer back)
        $refundPending = CustomerOrderTransaction::query()
            ->where('type', 'refund')
            ->where('status', 'pending')
            ->whereHas('order', fn ($q) => $q->where('user_id', $user->id))
            ->exists();
        if ($refundPending) {
            return 'You can delete your account once any refund owed to you has been paid. We are working on it now.';
        }

        return null;
    }

    /**
     * Anonymizes or deletes the account and signs it out of every app.
     *
     * @throws AccountDeletionBlocked
     */
    public function delete(User $user): void
    {
        $reason = $this->blocker($user);
        if ($reason !== null) {
            throw new AccountDeletionBlocked($reason);
        }

        try {
            if ($user->hasAnyOrders()) {
                $user->anonymize();
            } else {
                $user->delete();
            }
        } catch (\DomainException $e) {
            throw new AccountDeletionBlocked($e->getMessage(), 0, $e);
        }

        CustomerApiToken::query()->where('user_id', $user->id)->delete();
    }

    /**
     * Files a deletion request for the support team (while self-deletion is off). Returns the ticket number.
     *
     * @throws AccountDeletionBlocked
     */
    public function request(User $user): string
    {
        $reason = $this->blocker($user);
        if ($reason !== null) {
            throw new AccountDeletionBlocked($reason);
        }

        try {
            return $this->requests->open($user);
        } catch (\DomainException $e) {
            throw new AccountDeletionBlocked($e->getMessage(), 0, $e);
        }
    }
}
