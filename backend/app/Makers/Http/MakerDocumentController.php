<?php

namespace App\Makers\Http;

use App\Makers\Models\Maker;
use App\Makers\Models\MakerLedgerEntry;
use App\Makers\Models\MakerPurchaseOrder;
use App\Models\Listing;
use App\Models\SellerProfile;
use App\Orders\Contracts\PackageLabelLookupInterface;
use App\Orders\Http\Controllers\TaxDocumentController;
use App\Orders\Models\SellerOrder;
use Illuminate\Contracts\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Printable maker documents for admin (docs/prompts/artisan-makers.md, A3): the purchase voucher when QC passed, and
 * the debit note for a purchase return. The buyer is the house seller (Origin Items); the supplier is the maker.
 */
class MakerDocumentController
{
    public function voucher(MakerPurchaseOrder $purchaseOrder): View
    {
        abort_if($purchaseOrder->voucher_number === null, 404);
        $purchaseOrder->load('maker', 'lines');

        return view('makers.voucher', [
            'po' => $purchaseOrder,
            'buyer' => $this->buyer($purchaseOrder->maker),
            'hsn' => $this->hsnByListing($purchaseOrder),
        ]);
    }

    public function debitNote(MakerLedgerEntry $entry): View
    {
        abort_if($entry->type !== MakerLedgerEntry::PURCHASE_RETURN || $entry->document_number === null, 404);
        $entry->load('maker', 'purchaseOrder', 'line');

        return view('makers.debit-note', ['entry' => $entry, 'buyer' => $this->buyer($entry->maker)]);
    }

    /** A5c: the courier label of a package the maker ships themselves (the copy saved when the courier was booked) */
    public function makerPackageLabel(int $purchaseOrder): Response
    {
        $po = $this->directPackage($purchaseOrder);
        $pdf = app(PackageLabelLookupInterface::class)->savedLabel((string) $po->seller_order_id);
        abort_if($pdf === null, 404);

        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="label-'.$po->number.'.pdf"', 'Cache-Control' => 'private, no-store']);
    }

    /** A5c: the seller's tax invoice of that package, to put inside the parcel */
    public function makerPackageInvoice(int $purchaseOrder): View
    {
        $po = $this->directPackage($purchaseOrder);
        $sellerOrder = SellerOrder::withoutGlobalScopes()->findOrFail($po->seller_order_id);

        return app(TaxDocumentController::class)->invoiceView($sellerOrder, route('maker.orders.show', $po->id));
    }

    /** One of the signed-in maker's own purchase orders that they ship themselves, still theirs to pack. */
    private function directPackage(int $id): MakerPurchaseOrder
    {
        $maker = EnsureMakerSignedIn::current();
        $po = $maker !== null ? MakerPurchaseOrder::where('maker_id', $maker->id)->where('ships_direct', true)->whereNotNull('seller_order_id')->find($id) : null;
        abort_if($po === null || in_array($po->status, ['cancelled'], true), 404);

        return $po;
    }

    /** A4c: the maker downloads their own purchase voucher */
    public function makerVoucher(int $purchaseOrder): View
    {
        $maker = EnsureMakerSignedIn::current();
        $po = $maker !== null ? MakerPurchaseOrder::where('maker_id', $maker->id)->find($purchaseOrder) : null;
        abort_if($po === null, 404);

        abort_if($po->voucher_number === null, 404);
        $po->load('maker', 'lines');

        return view('makers.voucher', ['po' => $po, 'buyer' => $this->buyer($po->maker), 'hsn' => $this->hsnByListing($po), 'backUrl' => route('maker.money')]);
    }

    /** A4c: the maker downloads their own debit note */
    public function makerDebitNote(int $entry): View
    {
        $maker = EnsureMakerSignedIn::current();
        $found = $maker !== null ? MakerLedgerEntry::where('maker_id', $maker->id)->find($entry) : null;
        abort_if($found === null, 404);

        abort_if($found->type !== MakerLedgerEntry::PURCHASE_RETURN || $found->document_number === null, 404);
        $found->load('maker', 'purchaseOrder', 'line');

        return view('makers.debit-note', ['entry' => $found, 'buyer' => $this->buyer($found->maker), 'backUrl' => route('maker.money')]);
    }

    /**
     * The buyer on the maker's documents: the seller account that sells their products (A5a).
     *
     * @return array{name: string, address: string, state: string, gstin: string|null}
     */
    protected function buyer(Maker $maker): array
    {
        $house = SellerProfile::find($maker->sellerProfileId());

        return [
            'name' => (string) ($house->legal_name ?? $house->store_name ?? brand_name()),
            'address' => $house ? trim(implode(', ', array_filter([$house->pickup_address_line1, $house->pickup_address_line2, $house->pickup_city, $house->pickup_postal_code]))) : '',
            'state' => (string) ($house->pickup_state ?? ''),
            'gstin' => $house?->gstin,
        ];
    }

    /** @return array<int, string> listing id => HSN of its product type */
    protected function hsnByListing(MakerPurchaseOrder $po): array
    {
        return Listing::withTrashed()->with('variant.product.vertical')
            ->whereIn('id', $po->lines->pluck('listing_id')->filter()->all())->get()
            ->mapWithKeys(fn ($l) => [$l->id => (string) ($l->variant->product->vertical->hsn_code ?? '')])->all();
    }
}
