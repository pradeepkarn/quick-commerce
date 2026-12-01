<?php

use App\Enums\BrandStatus;
use App\Enums\ProductQcStatus;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\SellerProfile;
use App\Models\User;
use App\Models\Vertical;
use App\Orders\Adapters\OrderDeliveredReviewEligibilityAdapter;
use App\Reviews\DTOs\ReviewSubmissionData;
use App\Reviews\Models\ProductReview;
use App\Reviews\Models\ReviewSummary;
use App\Reviews\Services\ProductReviewService;
use App\Reviews\Services\ReviewSummaryService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    Artisan::call('permissions:sync');

    $this->category = Category::create([
        'name' => 'Edge Category',
        'slug' => 'edge-cat-'.uniqid(),
    ]);

    $this->vertical = Vertical::create([
        'category_id' => $this->category->id,
        'name' => 'Edge Vertical',
        'slug' => 'edge-vert-'.uniqid(),
        'hsn_code' => '8518',
        'gst_rate' => 18.0,
    ]);

    $this->brand = Brand::create([
        'name' => 'Edge Brand',
        'slug' => 'edge-brand-'.uniqid(),
        'status' => BrandStatus::Approved,
    ]);

    $this->product = Product::create([
        'vertical_id' => $this->vertical->id,
        'brand_id' => $this->brand->id,
        'title' => 'Edge Test Ergonomic Chair',
        'slug' => 'edge-chair-'.uniqid(),
        'description' => 'Tested chair for reviews lifecycle',
        'qc_status' => ProductQcStatus::Approved,
        'in_stock' => true,
    ]);
});

function createEdgeDeliveredContext(int $productId, ?User $customer = null, string $status = 'delivered', string $color = 'Black'): array
{
    $customer ??= User::factory()->create();
    $seller = SellerProfile::factory()->create(['user_id' => User::factory()->create()->id]);

    $variantId = DB::table('product_variants')->insertGetId([
        'product_id' => $productId,
        'upid' => 'UPID-'.uniqid(),
        'variant_key' => 'vk-'.uniqid(),
        'variant_attributes' => json_encode(['color' => $color]),
        'qc_status' => 'approved',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $order = appTestOrder($customer, $seller, $status, variantId: $variantId, price: 12000);

    return ['customer' => $customer, 'order' => $order, 'orderItem' => $order->items->first(), 'variantId' => $variantId, 'seller' => $seller];
}

test('inactive or out of stock products retain their review history and rating summaries', function () {
    $ctx = createEdgeDeliveredContext($this->product->id);
    $service = app(ProductReviewService::class);
    $service->submitOrUpdate(
        $ctx['customer'],
        $this->product->id,
        new ReviewSubmissionData(rating: 4, comment: 'High build quality, solid back support.')
    );

    // Deactivate and mark out of stock
    $this->product->update([
        'in_stock' => false,
        'qc_status' => ProductQcStatus::Rejected,
    ]);

    $summary = $service->getSummary($this->product->id);
    expect($summary)->not->toBeNull()
        ->and($summary->rating_count)->toBe(1)
        ->and($summary->rating_avg)->toBe(4.0);

    $review = ProductReview::where('reviewable_id', $this->product->id)->first();
    expect($review)->not->toBeNull()
        ->and($review->rating)->toBe(4);
});

test('cancelled and undelivered orders do not qualify', function () {
    $customer = User::factory()->create();
    createEdgeDeliveredContext($this->product->id, $customer, 'cancelled', 'Red');
    createEdgeDeliveredContext($this->product->id, $customer, 'picked_up', 'Green');

    $result = app(OrderDeliveredReviewEligibilityAdapter::class)->check($customer->id, $this->product->id);

    expect($result->canReview)->toBeFalse()
        ->and($result->reason)->toContain('Only verified buyers');
});

test('historical delivered orders completed before review system launched qualify', function () {
    $ctx = createEdgeDeliveredContext($this->product->id, color: 'Blue');
    $ctx['order']->forceFill(['delivered_at' => now()->subYear(), 'created_at' => now()->subYear()->subDays(5)])->save();

    $result = app(OrderDeliveredReviewEligibilityAdapter::class)->check($ctx['customer']->id, $this->product->id);
    expect($result->canReview)->toBeTrue()
        ->and($result->orderItemId)->toBe((string) $ctx['orderItem']->id);

    $review = app(ProductReviewService::class)->submitOrUpdate(
        $ctx['customer'],
        $this->product->id,
        new ReviewSubmissionData(rating: 5, comment: 'Purchased over a year ago, still as sturdy as day one!')
    );

    expect($review->is_verified_purchase)->toBeTrue()
        ->and($review->order_item_id)->toBe((string) $ctx['orderItem']->id);
});

test('an order item cannot be claimed to create a second review', function () {
    $ctx = createEdgeDeliveredContext($this->product->id);
    $customer = $ctx['customer'];
    $orderItem = $ctx['orderItem'];

    $service = app(ProductReviewService::class);
    $service->submitOrUpdate(
        $customer,
        $this->product->id,
        new ReviewSubmissionData(rating: 5, comment: 'Initial review for item.')
    );

    $adapter = app(OrderDeliveredReviewEligibilityAdapter::class);

    // Customer checks again:
    $result = $adapter->check($customer->id, $this->product->id);
    // They are eligible to EDIT their existing review, not create another:
    expect($result->hasExistingReview)->toBeTrue();

    // Another customer checks eligibility on this product without an unclaimed delivered item:
    $otherCustomer = User::factory()->create();
    $otherResult = $adapter->check($otherCustomer->id, $this->product->id);
    expect($otherResult->canReview)->toBeFalse();
});

test('batched summary lookup prevents N+1 queries across catalog products', function () {
    $products = [];
    for ($i = 0; $i < 10; $i++) {
        $p = Product::create([
            'vertical_id' => $this->vertical->id,
            'brand_id' => $this->brand->id,
            'title' => "Batch Product {$i}",
            'slug' => "batch-product-{$i}-".uniqid(),
            'description' => "Desc {$i}",
        ]);
        $products[] = $p;

        ReviewSummary::create([
            'reviewable_type' => 'product',
            'reviewable_id' => $p->id,
            'rating_avg' => 4.5,
            'rating_count' => 10,
            'star_1' => 0,
            'star_2' => 0,
            'star_3' => 1,
            'star_4' => 3,
            'star_5' => 6,
        ]);
    }

    $productIds = collect($products)->pluck('id')->all();

    DB::enableQueryLog();
    $summaries = app(ReviewSummaryService::class)->getSummariesForProducts($productIds);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    // Exactly 1 SQL query must be executed to fetch all 10 summaries
    expect($queries)->toHaveCount(1)
        ->and($summaries)->toHaveCount(10);
});
