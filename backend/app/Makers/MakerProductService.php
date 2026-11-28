<?php

namespace App\Makers;

use App\Makers\Models\Maker;
use App\Makers\Models\MakerListing;
use App\Makers\Models\MakerOrderItem;
use App\Makers\Models\MakerSetting;
use App\Models\Listing;
use App\Orders\Models\OrderItem;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Which house-seller listings a maker supplies, at what price, and what each order line owes them
 * (docs/prompts/artisan-makers.md, A2).
 */
class MakerProductService
{
    /**
     * @return array{price: int, gst: int, after_gst: int, fee: int, gateway: int, gateway_gst: int, shipping: int, payout: int, gst_rate: float, fee_percent: float, gateway_percent: float, gateway_gst_percent: float, weight_grams: int|null, weight_assumed: bool}
     */
    public function breakdownFor(Listing $listing, ?int $pricePaise = null): array
    {
        $listing->loadMissing('variant.product.vertical');

        return (new PayoutCalculator(MakerSetting::current()))->breakdown(
            $pricePaise ?? $listing->selling_price,
            (float) ($listing->variant->product->vertical->gst_rate ?? 0),
            PayoutCalculator::chargedKg($listing->variant->weight, $listing->variant->dimensions),
        );
    }

    /**
     * A5a: the maker who supplies this seller's listing of the product, with what they get at its current price; null
     * when no maker supplies it (or the module is off).
     *
     * @return array{maker: string, place: string, price: int, payout: int}|null
     */
    public function makerNoteFor(int $productId, int $sellerProfileId): ?array
    {
        if (! MakersServiceProvider::enabled()) {
            return null;
        }
        $link = MakerListing::with('maker', 'listing.variant.product.vertical')
            ->whereHas('listing', fn ($q) => $q->where('seller_profile_id', $sellerProfileId)->whereHas('variant', fn ($v) => $v->where('product_id', $productId)))
            ->first();
        if ($link === null) {
            return null;
        }

        return [
            'maker' => (string) ($link->maker->group_name ?: $link->maker->name),
            'place' => collect([$link->maker->district, $link->maker->state])->filter()->implode(', '),
            'price' => $link->listing->selling_price,
            'payout' => $this->breakdownFor($link->listing)['payout'],
        ];
    }

    /**
     * A house-seller listing is supplied by this maker. A handmade maker without GST may only supply handicraft
     * product types, and admin records that the maker declared it made by hand.
     */
    public function link(Maker $maker, Listing $listing, int $adminId, bool $madeByHandDeclared): MakerListing
    {
        $settings = MakerSetting::current();
        $sellerId = $maker->sellerProfileId();
        if ($sellerId === null) {
            throw new DomainException('Choose the seller this maker sells through (their page), or the default seller in Makers → Rates.');
        }
        if ($maker->status !== Maker::ACTIVE) {
            throw new DomainException('Only an active maker can supply products. Mark them active first.');
        }
        if ($maker->tax_model === null) {
            throw new DomainException('Set the maker\'s tax model first.');
        }
        if ($listing->seller_profile_id !== $sellerId) {
            throw new DomainException('Only listings of the seller this maker sells through can be supplied by them.');
        }
        if (MakerListing::where('listing_id', $listing->id)->exists()) {
            throw new DomainException('This listing is already supplied by a maker.');
        }

        if ($maker->tax_model === 'unregistered_handmade') {
            $listing->loadMissing('variant.product');
            if (! $settings->isHandicraft($listing->variant->product->vertical_id ?? null)) {
                throw new DomainException('This product type is not on the handicraft list (Makers → Rates). A handmade maker without GST can only supply handicraft items.');
            }
            if (! $madeByHandDeclared) {
                throw new DomainException('Confirm that the maker declared these are mainly made by hand.');
            }
        }

        return MakerListing::create([
            'listing_id' => $listing->id,
            'maker_id' => $maker->id,
            'made_by_hand_declared_at' => $madeByHandDeclared ? now() : null,
            'declared_by_admin_id' => $madeByHandDeclared ? $adminId : null,
        ]);
    }

    /** Admin checked the product page: customers now see "Handmade by …". */
    public function approve(MakerListing $link, int $adminId): void
    {
        $link->update(['approved_at' => now(), 'approved_by_admin_id' => $adminId]);
        $link->maker->ensureSlug();
    }

    public function unapprove(MakerListing $link): void
    {
        $link->update(['approved_at' => null, 'approved_by_admin_id' => null]);
    }

    public function unlink(MakerListing $link): void
    {
        $link->delete();
    }

    /**
     * The maker's price to the customer. Never above the MRP, and it must leave the maker at least the minimum payout.
     * Saved on the listing, which refreshes the product's price and buy box as any price change does.
     */
    public function setPrice(MakerListing $link, int $pricePaise): void
    {
        $listing = $link->listing;
        if ($pricePaise <= 0) {
            throw new DomainException('Enter a price.');
        }
        if ($listing->mrp > 0 && $pricePaise > $listing->mrp) {
            throw new DomainException('The price can\'t be above the MRP (₹'.number_format($listing->mrp / 100, 2).').');
        }
        $breakdown = $this->breakdownFor($listing, $pricePaise);
        $min = MakerSetting::current()->min_payout_paise;
        if ($breakdown['payout'] < $min) {
            throw new DomainException('At this price Khilauna would buy it for only ₹'.number_format($breakdown['payout'] / 100, 2).', below the minimum of ₹'.number_format($min / 100, 2).'.');
        }

        $listing->selling_price = $pricePaise;
        $listing->save();
    }

    /**
     * After an order is placed: each line of a maker's listing records the maker and what Khilauna owes them for it,
     * at the price paid. Lines already recorded are left alone, so it is safe to run twice.
     */
    public function recordOrder(string $orderId): int
    {
        $items = OrderItem::query()
            ->whereHas('sellerOrder', fn ($q) => $q->withoutGlobalScopes()->where('order_id', $orderId))
            ->whereNotNull('listing_id')
            ->get();
        $links = MakerListing::with('maker')->whereIn('listing_id', $items->pluck('listing_id')->filter()->all())->get()->keyBy('listing_id');
        $recorded = 0;

        foreach ($items as $item) {
            $link = $links->get($item->listing_id);
            if ($link === null || MakerOrderItem::where('order_item_id', $item->id)->exists()) {
                continue;
            }
            $listing = Listing::withTrashed()->with('variant.product.vertical')->find($item->listing_id);
            $breakdown = (new PayoutCalculator(MakerSetting::current()))->breakdown(
                $item->unit_price,
                (float) $item->gst_rate,
                PayoutCalculator::chargedKg($listing?->variant?->weight, $listing?->variant?->dimensions),
            );

            DB::transaction(fn () => MakerOrderItem::create([
                'order_item_id' => $item->id,
                'maker_id' => $link->maker_id,
                'tax_model' => $link->maker->tax_model,
                'qty' => $item->qty,
                'unit_price_paise' => $item->unit_price,
                'unit_payout_paise' => $breakdown['payout'],
                'breakdown' => $breakdown,
            ]));
            $recorded++;
        }

        return $recorded;
    }
}
