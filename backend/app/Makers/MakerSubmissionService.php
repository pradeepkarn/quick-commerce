<?php

namespace App\Makers;

use App\Catalog\Services\DeclarationService;
use App\Catalog\Services\SellerListingPauseService;
use App\Enums\BrandStatus;
use App\Enums\ListingStatus;
use App\Enums\NetQuantityUnit;
use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Enums\VariantQcStatus;
use App\Makers\Models\Maker;
use App\Makers\Models\MakerListing;
use App\Makers\Models\MakerPayoutChange;
use App\Makers\Models\MakerSetting;
use App\Makers\Models\MakerSubmission;
use App\Models\Admin;
use App\Models\Brand;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\Vertical;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Makers adding their own products and changing their payout (docs/prompts/artisan-makers.md, A4b). The maker says
 * what they want to get; admin sets the market price; approving makes a product of the house seller, which is who
 * sells it. Error messages are keys of MakerText for the maker's pages, and plain English for admin.
 */
class MakerSubmissionService
{
    public function __construct(
        private readonly MakerProductService $products,
        private readonly MakerAlerts $alerts,
    ) {}

    /** Shown to customers, so they must be written in English letters (owner, 2026-11-22) */
    public const ENGLISH_FIELDS = ['title', 'description', 'size', 'material'];

    /** True when the text has no letters other than English (Latin) ones: digits, spaces, ₹ and punctuation are fine. */
    public static function isEnglish(?string $text): bool
    {
        return $text === null || ! preg_match('/[^\p{Latin}\P{L}]/u', $text);
    }

    /** What the maker types; checked fully only when they send it for review. */
    public const FIELDS = ['title', 'description', 'size', 'material', 'weight_grams', 'box_length_cm', 'box_width_cm', 'box_height_cm', 'vertical_id', 'pieces_per_month', 'days_to_make', 'asked_payout_paise'];

    /**
     * Saves the maker's draft (or the one with changes asked) and adds any new photos.
     *
     * @param  array<string, mixed>  $data  FIELDS, plus made_by_hand (bool)
     * @param  list<UploadedFile>  $newPhotos
     */
    public function saveDraft(Maker $maker, ?MakerSubmission $submission, array $data, array $newPhotos = []): MakerSubmission
    {
        $submission ??= new MakerSubmission(['maker_id' => $maker->id, 'status' => MakerSubmission::DRAFT]);
        $this->ownedBy($submission, $maker);
        if (! $submission->canEdit()) {
            throw new DomainException('not_editable');
        }
        // Already sent: changes are kept complete, some fields are fixed by now, and a price change is reviewed again
        $sent = $submission->exists && ! $submission->editable();

        $clean = fn (string $key, int $max) => filled($data[$key] ?? null) ? Str::limit(trim(strip_tags((string) $data[$key])), $max, '') : null;
        $int = fn (string $key, int $max) => is_numeric($data[$key] ?? null) && (int) $data[$key] > 0 ? min((int) $data[$key], $max) : null;
        $verticalId = $int('vertical_id', PHP_INT_MAX);

        $values = [
            'title' => $clean('title', 150),
            'description' => $clean('description', 3000),
            'size' => $clean('size', 100),
            'material' => $clean('material', 150),
            'weight_grams' => $int('weight_grams', 50000),
            'box_length_cm' => $int('box_length_cm', 300),
            'box_width_cm' => $int('box_width_cm', 300),
            'box_height_cm' => $int('box_height_cm', 300),
            'vertical_id' => $verticalId !== null && in_array($verticalId, $this->productTypeIds($maker), true) ? $verticalId : null,
            'pieces_per_month' => $int('pieces_per_month', 9999),
            'days_to_make' => $int('days_to_make', 365),
            'asked_payout_paise' => $int('asked_payout_paise', 10_000_000),
            'made_by_hand_declared_at' => ($data['made_by_hand'] ?? false) ? ($submission->made_by_hand_declared_at ?? now()) : null,
        ];
        foreach ($submission->lockedFields() as $field) {
            unset($values[$field === 'made_by_hand' ? 'made_by_hand_declared_at' : $field]);
        }
        $submission->fill($values);

        $backToReview = false;
        $changed = false;
        if ($sent) {
            $missing = $this->missingFor($maker, $submission);
            if ($missing !== []) {
                throw new DomainException($missing[0]);
            }
            $changed = $submission->isDirty();
            if ($changed) {
                $submission->fill(['edited_after_send_at' => now()]);
            }
            // With the seller: a new payout is a payout change (lower up to 30% at once, else Khilauna's OK)
            if ($submission->status === MakerSubmission::SENT_TO_SELLER && $submission->isDirty('asked_payout_paise')) {
                $link = $submission->makerListing()->first();
                if ($link === null || $link->maker_id !== $maker->id || $submission->asked_payout_paise === null) {
                    throw new DomainException('not_editable');
                }
                if ($submission->asked_payout_paise !== $this->currentPayout($link)) {
                    $this->payoutChange($maker, $link, $submission->asked_payout_paise);
                }
            }
            // Khilauna priced the old one: a new price, weight, box or type needs a new look
            if (in_array($submission->status, [MakerSubmission::PRICED, MakerSubmission::ANSWERED], true) && $submission->isDirty(MakerSubmission::PRICE_FIELDS)) {
                $submission->fill(['status' => MakerSubmission::SUBMITTED, 'market_price_paise' => null, 'maker_choice' => null, 'answered_at' => null]);
                $backToReview = true;
            }
        }
        $submission->save();

        if ($newPhotos !== []) {
            $photos = $submission->photoList();
            if (count($photos) + count($newPhotos) > MakerSubmission::MAX_PHOTOS) {
                throw new DomainException('photos_max');
            }
            foreach ($newPhotos as $photo) {
                $photos[] = (string) $photo->store("makers/{$maker->id}/submissions/{$submission->id}", 'local');
            }
            $submission->update(['photos' => $photos, 'photos_changed_at' => now(), ...($sent ? ['edited_after_send_at' => now()] : [])]);
        }

        if ($backToReview) {
            $this->alerts->productSubmitted($submission);
        }
        if ($submission->status === MakerSubmission::SENT_TO_SELLER && ($changed || $newPhotos !== [])) {
            $this->syncDraftProduct($submission, $newPhotos !== []);
        }

        return $submission;
    }

    /**
     * A product sent to the seller but not live yet: the maker's change goes straight onto the draft product (words,
     * highlights, weight, box and, when they changed, the photos). The customer price is worked out again so the maker
     * still gets what Khilauna agreed, now that shipping may differ.
     */
    protected function syncDraftProduct(MakerSubmission $submission, bool $photos): void
    {
        $product = $submission->product;
        if ($product === null) {
            return;
        }
        DB::transaction(function () use ($submission, $product, $photos) {
            $product->update(['title' => (string) $submission->title, 'description' => (string) $submission->description, 'highlights' => $this->highlights($submission)]);
            ProductVariant::where('product_id', $product->id)->get()->each(fn (ProductVariant $v) => $v->update([
                'weight' => $submission->weight_grams !== null ? $submission->weight_grams / 1000 : null,
                'dimensions' => $submission->boxCm(),
            ]));
            if ($photos) {
                foreach ($product->images()->get() as $image) {
                    if ($image->path !== '') {
                        Storage::disk('public')->delete($image->path);
                    }
                    $image->delete();
                }
                $this->copyPhotos($submission, $product->id, ProductImageStatus::Live);
            }
            $link = $submission->makerListing()->first();
            if ($link !== null && $link->agreed_payout_paise !== null) {
                $price = $this->priceForLink($link, $link->agreed_payout_paise);
                if ($price !== null) {
                    $listing = $link->listing;
                    $listing->mrp = max((int) $listing->mrp, $price);
                    $listing->selling_price = $price;
                    $listing->stock = max(1, (int) $submission->pieces_per_month);
                    $listing->save();
                }
            }
        });
    }

    /**
     * A live product admin opened for changes: the maker's new words and photos wait in the product's normal QC as a
     * pending edit; it stays on sale meanwhile. Sending closes it for changes again. Returns what is missing, or [].
     *
     * @return list<string>
     */
    public function sendLiveChanges(Maker $maker, MakerSubmission $submission): array
    {
        $this->ownedBy($submission, $maker);
        $product = $submission->product;
        if (! $submission->unlockedLive() || $product === null) {
            throw new DomainException('not_editable');
        }
        $missing = $this->missingFor($maker, $submission);
        if ($missing !== []) {
            return $missing;
        }

        DB::transaction(function () use ($submission, $product) {
            $pending = array_merge((array) $product->pending_changes, [
                'title' => (string) $submission->title,
                'description' => (string) $submission->description,
                'highlights' => $this->highlights($submission),
            ]);
            $product->update(['pending_changes' => $pending, 'edit_pending' => true, 'edit_rejected_reason' => null]);

            // New photos replace the old ones once QC approves; until then the old ones stay on the product page
            if ($submission->photos_changed_at !== null && $submission->edit_unlocked_at !== null && $submission->photos_changed_at->gte($submission->edit_unlocked_at)) {
                foreach ($product->images()->get() as $image) {
                    if ($image->status === ProductImageStatus::PendingAdd) {
                        if ($image->path !== '') {
                            Storage::disk('public')->delete($image->path);
                        }
                        $image->delete();
                    } else {
                        $image->update(['status' => ProductImageStatus::PendingRemove]);
                    }
                }
                $this->copyPhotos($submission, $product->id, ProductImageStatus::PendingAdd);
            }

            $submission->update(['edit_unlocked_at' => null, 'edited_after_send_at' => now()]);
        });
        $this->alerts->liveChangesSent($submission);

        return [];
    }

    /** Admin opens a live product so its maker can change the words and photos; they start from what is on sale now. */
    public function unlockForEdit(MakerSubmission $submission, int $adminId, string $note = ''): void
    {
        $product = $submission->product;
        if ($submission->status !== MakerSubmission::APPROVED || $product === null) {
            throw new DomainException('Only a product that is on sale can be opened for changes.');
        }
        if ($product->hasPendingEdit()) {
            throw new DomainException('This product already has changes waiting in product QC. Approve or turn them down first.');
        }
        $submission->update([
            'edit_unlocked_at' => now(), 'edit_unlocked_by_admin_id' => $adminId,
            'edit_unlock_note' => filled(trim($note)) ? Str::limit(trim(strip_tags($note)), 500, '') : null,
            'title' => Str::limit((string) $product->title, 150, ''), 'description' => Str::limit((string) $product->description, 3000, ''),
        ]);
    }

    /** Admin closes a live product for changes again (the maker's unsent changes are not sent). */
    public function lockEdit(MakerSubmission $submission): void
    {
        $submission->update(['edit_unlocked_at' => null]);
    }

    /**
     * What is missing before it can be sent, as MakerText keys ([] when complete).
     *
     * @return list<string>
     */
    public function missingFor(Maker $maker, MakerSubmission $submission): array
    {
        $missing = [];
        if (Str::length((string) $submission->title) < 3) {
            $missing[] = 'need_title';
        }
        if (Str::length((string) $submission->description) < 20) {
            $missing[] = 'need_description';
        }
        if ($submission->vertical_id === null) {
            $missing[] = 'need_type';
        }
        if ($submission->weight_grams === null) {
            $missing[] = 'need_weight';
        }
        if ($submission->pieces_per_month === null || $submission->days_to_make === null) {
            $missing[] = 'need_making';
        }
        if (count($submission->photoList()) < MakerSubmission::MIN_PHOTOS) {
            $missing[] = 'need_photos';
        }
        // Once it is a product, what Khilauna agreed to pay counts, not what they first asked
        $agreed = in_array($submission->status, [MakerSubmission::SENT_TO_SELLER, MakerSubmission::APPROVED], true);
        if (! $agreed && ($submission->asked_payout_paise === null || $submission->asked_payout_paise < MakerSetting::current()->min_payout_paise)) {
            $missing[] = 'need_payout';
        }
        if ($maker->tax_model === 'unregistered_handmade' && $submission->made_by_hand_declared_at === null) {
            $missing[] = 'need_handmade';
        }
        // Customers read these on the product page: English only (owner, 2026-11-22)
        foreach (self::ENGLISH_FIELDS as $field) {
            if (! self::isEnglish($submission->{$field})) {
                $missing[] = 'need_english';
                break;
            }
        }

        return $missing;
    }

    /**
     * The product's highlights from what the maker wrote.
     *
     * @return list<string>
     */
    protected function highlights(MakerSubmission $submission): array
    {
        $maker = $submission->maker;
        $place = collect([$maker->district, $maker->state])->filter()->implode(', ');

        return array_values(array_filter([
            'Handmade by '.($maker->group_name ?: $maker->name).($place !== '' ? " in {$place}" : ''),
            filled($submission->material) ? 'Made of '.$submission->material : null,
            filled($submission->size) ? 'Size: '.$submission->size : null,
        ]));
    }

    /** Copies the maker's private photos onto the product, in order, the first as the main photo. */
    protected function copyPhotos(MakerSubmission $submission, int $productId, ProductImageStatus $status): void
    {
        foreach ($submission->photoList() as $i => $path) {
            $public = 'product-images/'.Str::random(32).'.'.pathinfo($path, PATHINFO_EXTENSION);
            Storage::disk('public')->put($public, (string) Storage::disk('local')->get($path));
            ProductImage::create(['product_id' => $productId, 'path' => $public, 'sort_order' => $i, 'is_primary' => $i === 0, 'status' => $status]);
        }
    }

    public function removePhoto(Maker $maker, MakerSubmission $submission, int $index): void
    {
        $this->ownedBy($submission, $maker);
        if (! $submission->canEdit()) {
            throw new DomainException('not_editable');
        }
        $sent = ! $submission->editable();
        $photos = $submission->photoList();
        if (isset($photos[$index])) {
            // Once sent it must keep enough photos to be shown
            if ($sent && count($photos) - 1 < MakerSubmission::MIN_PHOTOS) {
                throw new DomainException('need_photos');
            }
            Storage::disk('local')->delete($photos[$index]);
            unset($photos[$index]);
            $submission->update(['photos' => array_values($photos), 'photos_changed_at' => now(), ...($sent ? ['edited_after_send_at' => now()] : [])]);
            if ($submission->status === MakerSubmission::SENT_TO_SELLER) {
                $this->syncDraftProduct($submission, true);
            }
        }
    }

    /**
     * The maker picks the main photo: it moves to the front, which is the photo customers see first on the product.
     * With the seller it goes onto the draft product straight away; on a live product opened for changes it goes with
     * the other photo changes to product QC.
     */
    public function setMainPhoto(Maker $maker, MakerSubmission $submission, int $index): void
    {
        $this->ownedBy($submission, $maker);
        if (! $submission->canEdit()) {
            throw new DomainException('not_editable');
        }
        $photos = $submission->photoList();
        if ($index <= 0 || ! isset($photos[$index])) {
            return;
        }
        $main = $photos[$index];
        unset($photos[$index]);
        $sent = ! $submission->editable();
        $submission->update(['photos' => [$main, ...array_values($photos)], 'photos_changed_at' => now(), ...($sent ? ['edited_after_send_at' => now()] : [])]);
        if ($submission->status === MakerSubmission::SENT_TO_SELLER) {
            $this->syncDraftProduct($submission, true);
        }
    }

    /**
     * Sent for review: everything filled in. Returns the keys (MakerText) of what is missing, or [] when sent.
     *
     * @return list<string>
     */
    public function submit(Maker $maker, MakerSubmission $submission): array
    {
        $this->ownedBy($submission, $maker);
        if (! $submission->editable()) {
            throw new DomainException('not_editable');
        }

        $missing = $this->missingFor($maker, $submission);
        if ($missing !== []) {
            return $missing;
        }

        $submission->update(['status' => MakerSubmission::SUBMITTED, 'submitted_at' => now(), 'review_note' => null]);
        $this->alerts->productSubmitted($submission);

        return [];
    }

    /** The customer price needed for what the maker asked, with the same sums as everywhere else. */
    public function priceForAsked(MakerSubmission $submission): ?int
    {
        if ($submission->asked_payout_paise === null) {
            return null;
        }

        return (new PayoutCalculator(MakerSetting::current()))->priceForPayout(
            $submission->asked_payout_paise,
            $this->gstRate($submission->vertical_id),
            $submission->chargedKg(),
        );
    }

    /**
     * @return array{price: int, gst: int, after_gst: int, fee: int, gateway: int, gateway_gst: int, shipping: int, payout: int, gst_rate: float, fee_percent: float, gateway_percent: float, gateway_gst_percent: float, weight_grams: int|null, weight_assumed: bool}
     */
    public function breakdownAt(MakerSubmission $submission, int $pricePaise): array
    {
        return (new PayoutCalculator(MakerSetting::current()))->breakdown(
            $pricePaise,
            $this->gstRate($submission->vertical_id),
            $submission->chargedKg(),
        );
    }

    // ---- Admin's review ----

    /**
     * Admin tidies the words and product type before pricing or approving.
     *
     * @param  array{title?: string|null, description?: string|null, vertical_id?: int|string|null}  $edits
     */
    public function editByAdmin(MakerSubmission $submission, array $edits): void
    {
        $this->reviewable($submission);
        $title = trim(strip_tags((string) ($edits['title'] ?? $submission->title)));
        $description = trim(strip_tags((string) ($edits['description'] ?? $submission->description)));
        if (Str::length($title) < 3 || Str::length($description) < 20) {
            throw new DomainException('A title of at least 3 letters and a description of at least 20 are needed.');
        }
        if (! self::isEnglish($title) || ! self::isEnglish($description)) {
            throw new DomainException('Write the title and description in English.');
        }
        $verticalId = (int) ($edits['vertical_id'] ?? $submission->vertical_id);
        if (! in_array($verticalId, $this->productTypeIds($submission->maker), true)) {
            throw new DomainException('Choose a product type this maker can supply.');
        }
        $submission->update(['title' => Str::limit($title, 150, ''), 'description' => Str::limit($description, 3000, ''), 'vertical_id' => $verticalId]);
    }

    /**
     * Admin corrects the packed weight and box before pricing (shipping is charged on whichever weighs more).
     *
     * @param  array{weight_grams?: mixed, box_length_cm?: mixed, box_width_cm?: mixed, box_height_cm?: mixed}  $packing
     */
    public function setPackingByAdmin(MakerSubmission $submission, array $packing): void
    {
        $this->reviewable($submission);
        $int = fn (string $key, int $max) => is_numeric($packing[$key] ?? null) && (int) $packing[$key] > 0 ? min((int) $packing[$key], $max) : null;
        $submission->update([
            'weight_grams' => $int('weight_grams', 50000) ?? $submission->weight_grams,
            'box_length_cm' => $int('box_length_cm', 300),
            'box_width_cm' => $int('box_width_cm', 300),
            'box_height_cm' => $int('box_height_cm', 300),
        ]);
    }

    public function requestChanges(MakerSubmission $submission, int $adminId, string $note): void
    {
        $this->reviewable($submission);
        if (Str::length(trim($note)) < 5) {
            throw new DomainException('Write what the maker should change.');
        }
        $submission->update(['status' => MakerSubmission::CHANGES_REQUESTED, 'review_note' => trim($note), 'reviewed_by_admin_id' => $adminId, 'reviewed_at' => now(), 'market_price_paise' => null, 'maker_choice' => null]);
    }

    public function reject(MakerSubmission $submission, int $adminId, string $note): void
    {
        $this->reviewable($submission);
        if (Str::length(trim($note)) < 5) {
            throw new DomainException('Write why it is not accepted, for the maker.');
        }
        $submission->update(['status' => MakerSubmission::REJECTED, 'review_note' => trim($note), 'reviewed_by_admin_id' => $adminId, 'reviewed_at' => now()]);
    }

    /** The market price: the maker then sees what they would get at it and accepts it or keeps their own. */
    public function setMarketPrice(MakerSubmission $submission, int $adminId, int $pricePaise): void
    {
        $this->reviewable($submission);
        $payout = $this->breakdownAt($submission, $pricePaise)['payout'];
        $min = MakerSetting::current()->min_payout_paise;
        if ($pricePaise <= 0 || $payout < $min) {
            throw new DomainException('At this price the maker would get only ₹'.number_format($payout / 100, 2).', below the lowest payout of ₹'.number_format($min / 100, 2).'.');
        }
        $submission->update(['status' => MakerSubmission::PRICED, 'market_price_paise' => $pricePaise, 'maker_choice' => null, 'answered_at' => null, 'reviewed_by_admin_id' => $adminId, 'reviewed_at' => now()]);
    }

    /** The maker's answer to the market price. */
    public function answer(Maker $maker, MakerSubmission $submission, string $choice): void
    {
        $this->ownedBy($submission, $maker);
        if ($submission->status !== MakerSubmission::PRICED || ! in_array($choice, ['market', 'own'], true)) {
            throw new DomainException('not_editable');
        }
        $submission->update(['status' => MakerSubmission::ANSWERED, 'maker_choice' => $choice, 'answered_at' => now()]);
        $this->alerts->productAnswered($submission);
    }

    /**
     * Approved (A5a): a **draft** product in the account of the seller this maker sells through, with the maker's
     * photos, words, weight and declaration, and a draft listing at the market price (when the maker accepted it) or
     * the maker's own price. Nothing reaches customers: the seller finishes it in their Add Product wizard (Continue
     * draft) and submits it to the normal product QC; when admin approves it there it goes live and "Handmade by …"
     * shows (productWentLive).
     *
     * @param  string  $sellAt  market | own
     */
    public function approve(MakerSubmission $submission, Admin $admin, string $sellAt, int $brandId): MakerListing
    {
        if (! in_array($submission->status, [MakerSubmission::SUBMITTED, MakerSubmission::ANSWERED], true)) {
            throw new DomainException('Only a product sent for review, or one whose maker answered the market price, can be approved.');
        }
        if ($sellAt === 'market' && ($submission->market_price_paise === null || $submission->maker_choice !== 'market')) {
            throw new DomainException('The maker has not accepted the market price.');
        }
        $house = SellerProfile::find($submission->maker->sellerProfileId());
        if ($house === null) {
            throw new DomainException('Choose the seller this maker sells through (their page), or the default seller in Makers → Rates.');
        }
        $brand = Brand::whereKey($brandId)->where('status', BrandStatus::Approved)->first();
        if ($brand === null) {
            throw new DomainException('Choose an approved brand.');
        }
        $maker = $submission->maker;
        if ($maker->status !== Maker::ACTIVE) {
            throw new DomainException('The maker is not active.');
        }
        $price = $sellAt === 'market' ? (int) $submission->market_price_paise : $this->priceForAsked($submission);
        if ($price === null) {
            throw new DomainException('No price gives the maker what they asked with the current rates.');
        }
        $payout = $this->breakdownAt($submission, $price)['payout'];

        return DB::transaction(function () use ($submission, $admin, $house, $brand, $maker, $price, $payout) {
            $product = Product::create([
                'vertical_id' => $submission->vertical_id,
                'brand_id' => $brand->id,
                'title' => (string) $submission->title,
                'description' => (string) $submission->description,
                'highlights' => $this->highlights($submission),
                'specs' => [],
                'generic_name' => $submission->vertical?->name,
                'net_quantity' => 1,
                'net_quantity_unit' => NetQuantityUnit::Count,
                'created_by' => $house->id,
                'qc_status' => ProductQcStatus::Draft,
            ]);

            $this->copyPhotos($submission, $product->id, ProductImageStatus::Live);

            $variant = ProductVariant::create([
                'product_id' => $product->id,
                'variant_attributes' => [],
                'weight' => $submission->weight_grams !== null ? $submission->weight_grams / 1000 : null,
                // The packed box goes on the product too, so the seller's shipping and pricing use it
                'dimensions' => $submission->boxCm(),
                'qc_status' => VariantQcStatus::Draft,
            ]);

            app(DeclarationService::class)->save($house, $product, [
                'country_of_origin' => 'IN',
                'manufacturer_name' => (string) ($maker->group_name ?: $maker->name),
                'manufacturer_address' => collect([$maker->district, $maker->state, 'India'])->filter()->implode(', ').' (handmade)',
                'consumer_care' => app(DeclarationService::class)->marketplaceConsumerCare(),
                'confirmed' => true,
            ]);

            $listing = Listing::createOrRestore([
                'seller_profile_id' => $house->id,
                'product_variant_id' => $variant->id,
                'sku' => 'MKR-'.$maker->id.'-'.$submission->id,
                'mrp' => $price,
                'selling_price' => $price,
                'stock' => max(1, (int) $submission->pieces_per_month),
                // A draft listing: admin's product QC approval makes it active
                'status' => ListingStatus::Draft,
            ]);

            // "Handmade by …" shows once the product is approved in QC (productWentLive)
            $link = MakerListing::create([
                'listing_id' => $listing->id,
                'maker_id' => $maker->id,
                'made_by_hand_declared_at' => $submission->made_by_hand_declared_at,
                'declared_by_admin_id' => $admin->id,
                'approved_at' => null,
                'approved_by_admin_id' => null,
                'agreed_payout_paise' => $payout,
            ]);

            $submission->update(['status' => MakerSubmission::SENT_TO_SELLER, 'approved_at' => null, 'product_id' => $product->id, 'maker_listing_id' => $link->id, 'reviewed_by_admin_id' => $admin->id, 'reviewed_at' => now()]);

            return $link;
        });
    }

    /**
     * A5a: a product made from a maker's submission was approved in the normal product QC: it is on sale, so the maker
     * link shows "Handmade by …" and the artisan sees it on sale. Products not made from a submission are left alone
     * (admin approves those links on the maker's page, A2).
     */
    public function productWentLive(Product $product): void
    {
        $submissions = MakerSubmission::with('maker')->where('product_id', $product->id)->where('status', MakerSubmission::SENT_TO_SELLER)->get();
        foreach ($submissions as $submission) {
            DB::transaction(function () use ($submission, $product) {
                if ($submission->maker_listing_id !== null) {
                    MakerListing::whereKey($submission->maker_listing_id)->whereNull('approved_at')
                        ->update(['approved_at' => now(), 'approved_by_admin_id' => $product->reviewed_by_admin_id]);
                }
                $submission->update(['status' => MakerSubmission::APPROVED, 'approved_at' => now()]);
                $submission->maker->ensureSlug();
            });
        }
    }

    // ---- After approval: the maker's payout, pieces and pause ----

    /** What the maker gets now for a product on sale. */
    public function currentPayout(MakerListing $link): int
    {
        return $link->agreed_payout_paise ?? $this->products->breakdownFor($link->listing)['payout'];
    }

    /**
     * The maker changes their payout. Lower by up to 30%: applied at once, the customer price worked out again.
     * Higher, or a bigger cut: waits for the owner. Returns the change; throws a MakerText key when refused.
     */
    public function changePayout(Maker $maker, MakerListing $link, int $newPayoutPaise): MakerPayoutChange
    {
        $this->linkOf($link, $maker);

        return $this->payoutChange($maker, $link, $newPayoutPaise);
    }

    /** The payout change itself, for a product on sale or one still with the seller (same rules, same daily limit). */
    protected function payoutChange(Maker $maker, MakerListing $link, int $newPayoutPaise): MakerPayoutChange
    {
        $listing = $link->listing;
        $current = $this->currentPayout($link);
        if ($newPayoutPaise < MakerSetting::current()->min_payout_paise) {
            throw new DomainException('payout_too_low');
        }
        if ($newPayoutPaise === $current) {
            throw new DomainException('payout_same');
        }
        if ($this->priceChangesLeftToday($link) <= 0) {
            throw new DomainException('payout_limit_today');
        }
        $newPrice = $this->priceForLink($link, $newPayoutPaise);
        if ($newPrice === null) {
            throw new DomainException('payout_too_low');
        }

        $base = ['maker_listing_id' => $link->id, 'maker_id' => $maker->id, 'old_payout_paise' => $current, 'new_payout_paise' => $newPayoutPaise, 'old_price_paise' => $listing->selling_price, 'new_price_paise' => $newPrice];
        $drop = ($current - $newPayoutPaise) / max(1, $current) * 100;

        // Only one change waits at a time: a newer one replaces it
        MakerPayoutChange::where('maker_listing_id', $link->id)->where('status', MakerPayoutChange::WAITING)
            ->update(['status' => MakerPayoutChange::DECLINED, 'decided_at' => now()]);

        if ($newPayoutPaise < $current && $drop <= MakerPayoutChange::MAX_DROP_PERCENT) {
            return DB::transaction(function () use ($link, $base, $newPrice, $newPayoutPaise) {
                $this->products->setPrice($link, min($newPrice, $link->listing->mrp > 0 ? $link->listing->mrp : $newPrice));
                $link->update(['agreed_payout_paise' => $newPayoutPaise]);

                return MakerPayoutChange::create([...$base, 'status' => MakerPayoutChange::APPLIED]);
            });
        }

        $change = MakerPayoutChange::create([...$base, 'status' => MakerPayoutChange::WAITING]);
        $this->alerts->payoutChangeWaiting($change);

        return $change;
    }

    /**
     * How many more price changes the maker may make on this product today (India's day): at most
     * MakerPayoutChange::MAX_PER_DAY, counting ones applied at once, ones waiting and ones a newer one replaced.
     */
    public function priceChangesLeftToday(MakerListing $link): int
    {
        $dayStart = now((string) config('app.display_timezone', 'Asia/Kolkata'))->startOfDay()->setTimezone((string) config('app.timezone'));
        $made = MakerPayoutChange::where('maker_listing_id', $link->id)->where('maker_id', $link->maker_id)->where('created_at', '>=', $dayStart)->count();

        return max(0, MakerPayoutChange::MAX_PER_DAY - $made);
    }

    /** The owner's answer to a payout change that waited. Approving above the MRP raises the MRP to the new price. */
    public function decide(MakerPayoutChange $change, int $adminId, bool $approve): void
    {
        if ($change->status !== MakerPayoutChange::WAITING) {
            throw new DomainException('This change is already decided.');
        }
        DB::transaction(function () use ($change, $adminId, $approve) {
            if ($approve) {
                $link = $change->makerListing;
                $price = $this->priceForLink($link, $change->new_payout_paise) ?? $change->new_price_paise;
                if ($link->listing->mrp > 0 && $price > $link->listing->mrp) {
                    $link->listing->mrp = $price;
                    $link->listing->save();
                }
                $this->products->setPrice($link, $price);
                $link->update(['agreed_payout_paise' => $change->new_payout_paise]);
                $change->new_price_paise = $price;
            }
            $change->fill(['status' => $approve ? MakerPayoutChange::APPROVED : MakerPayoutChange::DECLINED, 'decided_by_admin_id' => $adminId, 'decided_at' => now()])->save();
        });
    }

    public function setPieces(Maker $maker, MakerListing $link, int $pieces): void
    {
        $this->linkOf($link, $maker);
        $link->listing->stock = max(0, min($pieces, 9999));
        $link->listing->save();
    }

    public function pause(Maker $maker, MakerListing $link, bool $pause): void
    {
        $this->linkOf($link, $maker);
        $listing = $link->listing;
        $product = $listing->variant->product;
        $seller = SellerProfile::findOrFail($listing->seller_profile_id);
        $pauses = app(SellerListingPauseService::class);
        $pause ? $pauses->pause($seller, $product) : $pauses->resume($seller, $product);
    }

    // ---- Helpers ----

    /**
     * Product types the maker may add: a handmade maker without GST only the handicraft types; others any active type.
     *
     * @return list<int>
     */
    public function productTypeIds(Maker $maker): array
    {
        if ($maker->tax_model === 'unregistered_handmade') {
            return array_map('intval', (array) MakerSetting::current()->handicraft_vertical_ids);
        }

        return array_values(Vertical::where('is_active', true)->pluck('id')->map(fn ($id) => (int) $id)->all());
    }

    protected function priceForLink(MakerListing $link, int $payoutPaise): ?int
    {
        $listing = $link->listing->loadMissing('variant.product.vertical');

        return (new PayoutCalculator(MakerSetting::current()))->priceForPayout(
            $payoutPaise,
            (float) ($listing->variant->product->vertical->gst_rate ?? 0),
            PayoutCalculator::chargedKg($listing->variant->weight, $listing->variant->dimensions),
        );
    }

    protected function gstRate(?int $verticalId): float
    {
        return (float) ($verticalId !== null ? Vertical::whereKey($verticalId)->value('gst_rate') : 0);
    }

    protected function ownedBy(MakerSubmission $submission, Maker $maker): void
    {
        if ($submission->exists && $submission->maker_id !== $maker->id) {
            abort(404);
        }
    }

    protected function linkOf(MakerListing $link, Maker $maker): void
    {
        if ($link->maker_id !== $maker->id || $link->approved_at === null) {
            abort(404);
        }
    }

    protected function reviewable(MakerSubmission $submission): void
    {
        if (! in_array($submission->status, [MakerSubmission::SUBMITTED, MakerSubmission::PRICED, MakerSubmission::ANSWERED], true)) {
            throw new DomainException('This product is not waiting for review.');
        }
    }
}
