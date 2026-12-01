<?php

use App\Enums\BrandStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\User;
use App\Models\Vertical;
use App\Orders\Adapters\OrderDeliveredReviewEligibilityAdapter;
use App\Reviews\Contracts\ReviewEligibilityInterface;
use App\Reviews\DTOs\ReviewSubmissionData;
use App\Reviews\Enums\ReviewStatus;
use App\Reviews\Models\ProductReview;
use App\Reviews\Services\ProductReviewService;
use App\Services\UpidGenerator;

function createReviewTestFixture(): array
{
    $customer = User::factory()->create(['name' => 'Alice Customer']);
    $sellerUser = User::factory()->create();
    $seller = SellerProfile::factory()->create([
        'user_id' => $sellerUser->id,
        'status' => SellerStatus::Approved,
        'store_name' => 'Acme Store',
    ]);

    $brand = Brand::create(['name' => 'AcmeBrand', 'slug' => 'acme-'.uniqid(), 'status' => BrandStatus::Approved]);
    $cat = Category::create(['name' => 'Electronics', 'slug' => 'elec-'.uniqid()]);
    $vert = Vertical::create(['category_id' => $cat->id, 'name' => 'Headphones', 'slug' => 'hp-'.uniqid(), 'hsn_code' => '8518', 'gst_rate' => 18.0]);

    $product = Product::create([
        'vertical_id' => $vert->id,
        'brand_id' => $brand->id,
        'title' => 'Wireless Headphones',
        'slug' => 'wireless-headphones-'.uniqid(),
        'description' => 'High quality wireless headphones',
        'qc_status' => ProductQcStatus::Approved,
    ]);

    $variant = ProductVariant::create([
        'product_id' => $product->id,
        'upid' => UpidGenerator::generate(),
        'variant_attributes' => ['color' => 'Black'],
        'qc_status' => VariantQcStatus::Approved,
    ]);

    return compact('customer', 'seller', 'product', 'variant');
}

/** An app order of the variant for the customer; returns the order and its item. */
function createOrderWithItem(User $customer, SellerProfile $seller, ProductVariant $variant, string $status = 'delivered'): array
{
    $order = appTestOrder($customer, $seller, $status, variantId: $variant->id, price: 200000);

    return ['order' => $order, 'orderItem' => $order->items->first()];
}

test('adapter verifies eligibility for fully delivered purchases', function () {
    extract(createReviewTestFixture());
    $deliveredAt = now()->toDateTimeString();

    $data = createOrderWithItem($customer, $seller, $variant);

    $adapter = new OrderDeliveredReviewEligibilityAdapter;
    $result = $adapter->check($customer->id, $product->id);

    expect($result->canReview)->toBeTrue();
    expect($result->hasExistingReview)->toBeFalse();
    expect($result->orderItemId)->toBe((string) $data['orderItem']->id);
    expect($result->variantId)->toBe($variant->id);
    expect($result->sellerId)->toBe($seller->id);
});

test('cancelled and not-yet-delivered app orders do not qualify', function () {
    extract(createReviewTestFixture());
    createOrderWithItem($customer, $seller, $variant, 'cancelled');
    createOrderWithItem($customer, $seller, $variant, 'rider_assigned');

    $result = (new OrderDeliveredReviewEligibilityAdapter)->check($customer->id, $product->id);

    expect($result->canReview)->toBeFalse()
        ->and($result->reason)->toContain('Only verified buyers');
});

test('a delivery from months ago still qualifies', function () {
    extract(createReviewTestFixture());
    $data = createOrderWithItem($customer, $seller, $variant);
    $data['order']->forceFill(['delivered_at' => now()->subMonths(8)])->save();

    expect((new OrderDeliveredReviewEligibilityAdapter)->check($customer->id, $product->id)->orderItemId)->toBe((string) $data['orderItem']->id);
});

test('adapter rejects customers who do not own the delivered order', function () {
    extract(createReviewTestFixture());
    $otherCustomer = User::factory()->create();

    createOrderWithItem($customer, $seller, $variant);

    $adapter = new OrderDeliveredReviewEligibilityAdapter;
    $result = $adapter->check($otherCustomer->id, $product->id);

    expect($result->canReview)->toBeFalse();
    expect($result->reason)->toContain('Only verified buyers');
});

test('adapter detects existing review and allows customer to edit it', function () {
    extract(createReviewTestFixture());

    $data = createOrderWithItem($customer, $seller, $variant);

    $review = ProductReview::create([
        'reviewable_type' => 'product',
        'reviewable_id' => $product->id,
        'user_id' => $customer->id,
        'author_name' => $customer->name,
        'rating' => 4,
        'comment' => 'Existing review comment',
        'is_verified_purchase' => true,
        'status' => ReviewStatus::Approved,
        'order_item_id' => (string) $data['orderItem']->id,
        'product_variant_id' => $variant->id,
        'seller_id' => $seller->id,
    ]);

    $adapter = new OrderDeliveredReviewEligibilityAdapter;
    $result = $adapter->check($customer->id, $product->id);

    expect($result->canReview)->toBeTrue();
    expect($result->hasExistingReview)->toBeTrue();
    expect($result->existingReviewId)->toBe($review->id);
    expect($result->orderItemId)->toBe((string) $data['orderItem']->id);
});

test('adapter prevents an already claimed purchase item from being reused when customer has no review', function () {
    extract(createReviewTestFixture());

    $data = createOrderWithItem($customer, $seller, $variant);

    // Simulate item already claimed by an existing review
    ProductReview::create([
        'reviewable_type' => 'product',
        'reviewable_id' => $product->id,
        'user_id' => null, // orphaned or another author
        'author_name' => 'Previous Author',
        'rating' => 5,
        'comment' => 'Claimed item review',
        'is_verified_purchase' => true,
        'status' => ReviewStatus::Approved,
        'order_item_id' => (string) $data['orderItem']->id,
    ]);

    $adapter = new OrderDeliveredReviewEligibilityAdapter;
    $result = $adapter->check($customer->id, $product->id);

    expect($result->canReview)->toBeFalse();
    expect($result->reason)->toBe('The purchased item(s) for this product have already been reviewed.');
});

test('container resolves ReviewEligibilityInterface to OrderDeliveredReviewEligibilityAdapter', function () {
    $resolved = app(ReviewEligibilityInterface::class);

    expect($resolved)->toBeInstanceOf(OrderDeliveredReviewEligibilityAdapter::class);
});

test('end to end: ProductReviewService uses adapter to submit and update verified purchase review', function () {
    extract(createReviewTestFixture());

    $data = createOrderWithItem($customer, $seller, $variant);

    /** @var ProductReviewService $service */
    $service = app(ProductReviewService::class);

    // Initial review submission
    $review = $service->submitOrUpdate($customer, $product->id, new ReviewSubmissionData(
        rating: 5,
        comment: 'Great product, genuinely delivered!',
        title: 'Superb quality'
    ));

    expect($review->is_verified_purchase)->toBeTrue();
    expect($review->order_item_id)->toBe((string) $data['orderItem']->id);
    expect($review->product_variant_id)->toBe($variant->id);
    expect($review->seller_id)->toBe($seller->id);

    // Re-check eligibility: now has existing review
    $eligibility = $service->checkEligibility($customer, $product->id);
    expect($eligibility->hasExistingReview)->toBeTrue();
    expect($eligibility->existingReviewId)->toBe($review->id);

    // Customer edits review
    $updated = $service->submitOrUpdate($customer, $product->id, new ReviewSubmissionData(
        rating: 4,
        comment: 'Updated review: Still great after a few weeks.',
        title: 'Long-term update'
    ));

    expect($updated->id)->toBe($review->id);
    expect($updated->rating)->toBe(4);
    expect($updated->order_item_id)->toBe((string) $data['orderItem']->id);
    expect(ProductReview::where('reviewable_id', $product->id)->count())->toBe(1);
});
