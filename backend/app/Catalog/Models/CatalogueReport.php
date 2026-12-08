<?php

namespace App\Catalog\Models;

use App\Enums\CatalogueReportField;
use App\Enums\CatalogueReportStatus;
use App\Models\Admin;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A store's "Something wrong?" report on a shared catalogue product (docs/prompts/catalogue-templates.md, T5).
 * Admin fixes the product once on its own page, then marks the report Fixed or Not changed with a note.
 *
 * @property int $id
 * @property int $product_id
 * @property int|null $product_variant_id The pack size the store was looking at, when known
 * @property int $seller_profile_id
 * @property int|null $user_id The staff member who reported it
 * @property CatalogueReportField $field
 * @property string $message
 * @property CatalogueReportStatus $status
 * @property string|null $admin_note
 * @property int|null $resolved_by_admin_id
 * @property CarbonInterface|null $resolved_at
 * @property CarbonInterface $created_at
 * @property CarbonInterface $updated_at
 * @property-read Product $product
 * @property-read ProductVariant|null $variant
 * @property-read SellerProfile $sellerProfile
 * @property-read Admin|null $resolvedBy
 */
class CatalogueReport extends Model
{
    protected $fillable = [
        'product_id',
        'product_variant_id',
        'seller_profile_id',
        'user_id',
        'field',
        'message',
        'status',
        'admin_note',
        'resolved_by_admin_id',
        'resolved_at',
    ];

    protected $attributes = [
        'status' => 'open',
    ];

    protected function casts(): array
    {
        return [
            'field' => CatalogueReportField::class,
            'status' => CatalogueReportStatus::class,
            'resolved_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<ProductVariant, $this> */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    /** @return BelongsTo<SellerProfile, $this> */
    public function sellerProfile(): BelongsTo
    {
        return $this->belongsTo(SellerProfile::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Admin, $this> */
    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'resolved_by_admin_id');
    }

    /** Mark it Fixed or Not changed, with an optional note the store sees. */
    public function resolve(Admin $admin, CatalogueReportStatus $status, ?string $note): void
    {
        $note = trim((string) $note);
        $this->update([
            'status' => $status,
            'admin_note' => $note !== '' ? mb_substr($note, 0, 300) : null,
            'resolved_by_admin_id' => $admin->id,
            'resolved_at' => now(),
        ]);
    }
}
