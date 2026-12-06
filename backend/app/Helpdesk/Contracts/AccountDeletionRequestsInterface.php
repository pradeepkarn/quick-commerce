<?php

namespace App\Helpdesk\Contracts;

use App\Models\User;
use DomainException;

/**
 * Files a "please delete my account" request for the support team (used while self-deletion is off).
 */
interface AccountDeletionRequestsInterface
{
    public const SUBJECT = 'Please delete my account';

    /**
     * Opens the request, or returns the one already open. Returns its ticket number.
     *
     * @throws DomainException when a ticket limit is reached
     */
    public function open(User $user): string;
}
