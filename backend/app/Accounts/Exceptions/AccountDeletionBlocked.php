<?php

namespace App\Accounts\Exceptions;

use DomainException;

/**
 * The account can't be deleted yet (open orders, a refund still owed). The message is shown to the person as it is.
 */
class AccountDeletionBlocked extends DomainException {}
