<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Settlements\Services\FeeInvoiceService;
use App\Support\AdminPermissions;
use Illuminate\View\View;

/**
 * Khilauna's monthly fee invoice to a seller (docs/prompts/fee-invoices.md): the seller sees their own; admin sees all.
 */
class FeeInvoiceController extends Controller
{
    public function seller(int $invoice, FeeInvoiceService $invoices): View
    {
        $user = auth('web')->user();
        $sellerId = $user instanceof User ? $user->sellerProfile?->id : null;
        $found = $sellerId !== null ? $invoices->find($invoice, (int) $sellerId) : null;
        abort_if($found === null, 404);

        return view('settlements.fee-invoice', ['invoice' => $found, 'backUrl' => route('seller.payments.index')]);
    }

    public function admin(int $invoice, FeeInvoiceService $invoices): View
    {
        abort_unless(auth('admin')->user()?->can(AdminPermissions::SETTLEMENTS_VIEW), 403);
        $found = $invoices->find($invoice);
        abort_if($found === null, 404);

        return view('settlements.fee-invoice', ['invoice' => $found, 'backUrl' => route('admin.fee-invoices.index')]);
    }
}
