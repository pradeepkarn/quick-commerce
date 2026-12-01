<?php

namespace App\Http\Controllers;

use App\Models\CustomerOrderInvoice;
use Illuminate\Contracts\View\View;

/**
 * The printable GST invoice of an app order. The app opens it through a signed link from
 * GET /api/v1/customer/orders/{id}/invoices, so only someone given the link can see it.
 */
class AppInvoiceController extends Controller
{
    public function __invoke(CustomerOrderInvoice $invoice): View
    {
        return view('invoices.app-invoice', ['invoice' => $invoice, 'order' => $invoice->order]);
    }
}
