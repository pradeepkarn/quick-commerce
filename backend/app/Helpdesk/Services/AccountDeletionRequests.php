<?php

namespace App\Helpdesk\Services;

use App\Helpdesk\Contracts\AccountDeletionRequestsInterface;
use App\Helpdesk\Enums\RequesterType;
use App\Helpdesk\Enums\TicketCategory;
use App\Helpdesk\Models\SupportTicket;
use App\Models\User;

class AccountDeletionRequests implements AccountDeletionRequestsInterface
{
    public function __construct(private readonly HelpdeskService $helpdesk) {}

    public function open(User $user): string
    {
        // Asking twice keeps the one request open
        $open = SupportTicket::query()
            ->where('user_id', $user->id)
            ->where('requester_type', RequesterType::Customer->value)
            ->where('category', TicketCategory::Account)
            ->where('subject', self::SUBJECT)
            ->notClosed()
            ->first();
        if ($open) {
            return (string) $open->ticket_number;
        }

        return (string) $this->helpdesk->openCustomerTicket(
            $user,
            TicketCategory::Account,
            self::SUBJECT,
            'I asked to delete my account from the app. Please delete my profile, addresses and personal details.',
        )->ticket_number;
    }
}
