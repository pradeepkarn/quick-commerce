<?php

namespace App\Shipping\Http\Controllers;

use App\Models\User;
use App\Shipping\Contracts\ShipmentServiceInterface;
use App\Shipping\Models\Shipment;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The shipping label PDF: for the admin team (signed in on the admin guard, with shipping.view) and for the seller who
 * owns the shipment (signed in on the web guard).
 */
class ShipmentLabelDownloadController
{
    public function __construct(
        protected ShipmentServiceInterface $shipmentService,
    ) {}

    public function download(Request $request, string $shipmentId): Response
    {
        /** @var Shipment $shipment */
        $shipment = Shipment::findOrFail($shipmentId);

        // Admins sign in on their own guard; the "Download Label PDF" link in Admin → Shipments must work for them
        $admin = auth('admin')->user();
        $isAdmin = $admin !== null && $admin->can('shipping.view');

        $user = auth('web')->user();
        $isOwnerSeller = $user instanceof User && $user->sellerProfile !== null && $user->sellerProfile->id === $shipment->seller_profile_id;

        if (! $isAdmin && ! $isOwnerSeller) {
            abort(403, 'Unauthorized to download this shipping label.');
        }

        try {
            $pdfBinary = $this->shipmentService->getLabelPdf($shipment, fetchFromCourier: $isAdmin || (bool) config('shipping.seller_direct_booking'));
        } catch (\DomainException $e) {
            abort(404, $e->getMessage());
        }

        return response($pdfBinary, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"shipping-label-{$shipment->awb}.pdf\"",
        ]);
    }
}
