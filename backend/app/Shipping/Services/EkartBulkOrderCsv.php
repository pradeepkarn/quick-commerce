<?php

namespace App\Shipping\Services;

use App\Orders\Contracts\SellerOrderShippingDetailsLookupInterface;
use App\Orders\DTOs\SellerOrderShippingDetailsDto;
use App\Shipping\Enums\ShipmentDirection;
use App\Shipping\Enums\ShipmentPurpose;
use App\Shipping\Enums\ShipmentStatus;
use App\Shipping\Models\Shipment;
use Illuminate\Database\Eloquent\Collection;

/**
 * Ekart's bulk order upload sheet (Bulk_Order_Template.csv in the Ekart panel) for seller packages waiting to be
 * booked: a way to ship while booking through the API is not available. One row per order line; Ekart groups rows
 * by Order_id. Weight, box size and pickup address are chosen in the Ekart panel after the upload.
 */
class EkartBulkOrderCsv
{
    public const HEADER = [
        'Order_id', 'Order_Created_Date', 'Shipping_Address_FirstName', 'Shipping_Address_LastName', 'Shipping_Address',
        'Shipping_Address_Phone', 'Shipping_Address_Alternate_Phone', 'Shipping_Address_Pincode/Zipcode', 'Customer_GSTIN',
        'Line_Item_SKU', 'Line_Item_HSN', 'Line_Item_Name', 'Line_Item_Description', 'Line_Item_Retail_Price',
        'Line_Item_Tax/VAT_Slab', 'Shipping_Charges', 'Line_Item_Quantity', 'Payment_Mode', 'Is_Confirmed', 'Latitude',
        'Longitude',
    ];

    public function __construct(
        protected SellerOrderShippingDetailsLookupInterface $shippingDetailsLookup,
    ) {}

    /**
     * Seller packages waiting for a courier booking on this courier account.
     *
     * @return Collection<int, Shipment>
     */
    public function pending(string $provider): Collection
    {
        return Shipment::where('provider', $provider)
            ->where('direction', ShipmentDirection::Forward->value)
            ->where('purpose', ShipmentPurpose::Original->value)
            ->whereIn('booking_status', [Shipment::BOOKING_PENDING, Shipment::BOOKING_FAILED])
            ->where('status', '!=', ShipmentStatus::Cancelled->value)
            ->oldest()
            ->get();
    }

    /**
     * The Order_id a package gets in the sheet (and in the Ekart panel): order number and seller, plus the attempt
     * when the package was sent again.
     */
    public static function orderId(string $orderNumber, Shipment $shipment): string
    {
        $id = $orderNumber.'-'.$shipment->seller_profile_id;

        return $shipment->fulfillment_attempt > 1 ? $id.'-'.$shipment->fulfillment_attempt : $id;
    }

    /**
     * @param  iterable<Shipment>  $shipments
     * @return array{csv: string, warnings: list<string>}
     */
    public function build(iterable $shipments): array
    {
        $out = fopen('php://temp', 'r+');
        if ($out === false) {
            throw new \RuntimeException('Could not open a buffer for the Ekart bulk order sheet.');
        }
        fputcsv($out, self::HEADER, escape: '');
        $warnings = [];

        foreach ($shipments as $shipment) {
            $details = $this->shippingDetailsLookup->getShippingDetails($shipment->seller_order_id);
            if (! $details) {
                $warnings[] = "Shipment {$shipment->id}: order details not found, left out.";

                continue;
            }

            foreach ($this->rows($shipment, $details, $warnings) as $row) {
                fputcsv($out, $row, escape: '');
            }
        }

        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return ['csv' => $csv, 'warnings' => $warnings];
    }

    /**
     * @param  list<string>  $warnings
     * @return list<list<string|int|float>>
     */
    protected function rows(Shipment $shipment, SellerOrderShippingDetailsDto $details, array &$warnings): array
    {
        $orderId = self::orderId($details->orderNumber, $shipment);
        [$first, $last] = $this->splitName($this->oneLine($details->customerName, ' '));
        $phone = $this->phone($details->customerPhone);
        $alternate = $this->phone((string) $details->customerAlternatePhone) ?: $phone;
        $address = implode(', ', array_filter(
            array_map(fn (?string $part) => $this->oneLine((string) $part), [
                $details->customerAddress1, $details->customerAddress2, $details->customerCity, $details->customerState,
            ]),
            fn (string $part) => $part !== '',
        ));
        $date = ($details->orderPlacedAt ?? $shipment->created_at)?->format('d-m-Y') ?? now()->format('d-m-Y');

        $rows = [];
        $itemsTotalPaise = 0;
        foreach ($details->items as $item) {
            $itemsTotalPaise += $item->unitPricePaise * $item->quantity;
            $rows[] = [
                $orderId,
                $date,
                $first,
                $last,
                $address,
                $phone,
                $alternate,
                (string) preg_replace('/\D/', '', $details->customerPostalCode),
                '',
                (string) ($item->sku ?? ''),
                (string) ($item->hsnCode ?? ''),
                mb_substr($this->oneLine($item->title, ' '), 0, 100),
                mb_substr($this->oneLine($item->title, ' '), 0, 150),
                $this->rupees($item->unitPricePaise),
                $item->taxRatePercent,
                0,
                $item->quantity,
                $details->isCod ? 'COD' : 'Prepaid',
                'true',
                '',
                '',
            ];
        }

        // The sheet has no COD amount: Ekart collects the line prices. Flag a package where that is not what is due
        if ($details->isCod && $itemsTotalPaise !== $details->codAmountPaise) {
            $warnings[] = "{$orderId}: items add up to ₹{$this->rupees($itemsTotalPaise)} but ₹{$this->rupees($details->codAmountPaise)} is to be collected. Correct the COD amount in the Ekart panel after uploading.";
        }

        return $rows;
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected function splitName(string $name): array
    {
        $parts = preg_split('/\s+/', trim($name), 2) ?: [];
        $first = $parts[0] ?? '';

        return [$first !== '' ? $first : 'Customer', $parts[1] ?? '.'];
    }

    /**
     * A customer's address typed on several lines becomes one line ("LAKSHMIPUR, TELHAN, MURIA"): line breaks
     * inside a field can split a row in the courier's uploader.
     */
    protected function oneLine(string $text, string $joiner = ', '): string
    {
        $parts = preg_split('/\s*[\r\n]+\s*/u', trim($text)) ?: [];

        return trim((string) preg_replace('/[ \t]+/u', ' ', implode($joiner, array_filter($parts, fn (string $p) => $p !== ''))), ' ,');
    }

    protected function phone(string $phone): string
    {
        $digits = (string) preg_replace('/\D/', '', $phone);

        return strlen($digits) >= 10 ? substr($digits, -10) : '';
    }

    protected function rupees(int $paise): string
    {
        $value = number_format($paise / 100, 2, '.', '');

        return str_ends_with($value, '.00') ? substr($value, 0, -3) : $value;
    }
}
