<?php

namespace Tests\Feature\Seo;

use App\Enums\BrandStatus;
use App\Enums\ListingStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Http\Controllers\SitemapController;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\User;
use App\Models\Vertical;
use App\SEO\SeoData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\Livewire;
use Tests\TestCase;

class SeoHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_no_static_robots_file_shadows_the_robots_route(): void
    {
        // Apache and nginx serve a real public/robots.txt before Laravel runs, so RobotsController would never be reached.
        $this->assertFileDoesNotExist(public_path('robots.txt'));
    }

    public function test_child_component_seo_does_not_override_the_page_seo(): void
    {
        Livewire::component('seo-test-child', SeoTestChild::class);
        Route::middleware('web')->group(fn () => Route::livewire('/seo-test-page', SeoTestPage::class));

        $response = $this->get('/seo-test-page');

        $response->assertOk();
        $response->assertSee('child rendered');
        $response->assertSee('<title>Page Title - '.brand_name().'</title>', false);
        $response->assertSee('<link rel="canonical" href="https://example.com/page">', false);
        $response->assertDontSee('Child Title');
        $response->assertDontSee('https://example.com/child');
    }

    public function test_seo_from_one_request_does_not_leak_into_the_next(): void
    {
        Livewire::component('seo-test-child', SeoTestChild::class);
        Route::middleware('web')->group(fn () => Route::livewire('/seo-test-page', SeoTestPage::class));

        $this->get('/seo-test-page')->assertSee('https://example.com/page');

        $cart = $this->get(route('cart'));
        $cart->assertOk();
        $cart->assertDontSee('https://example.com/page');
        $cart->assertSee('<title>My Cart - '.brand_name().'</title>', false);
    }

    public function test_svg_images_are_not_used_for_social_cards(): void
    {
        $html = Blade::render('<x-seo-head :seo="$seo" />', [
            'seo' => SeoData::make(title: 'Board Game', ogImage: 'https://example.com/storage/products/board-game.svg'),
        ]);

        // The SVG is skipped and the built-in brand share image takes its place
        $this->assertStringNotContainsString('board-game.svg', $html);
        $this->assertStringContainsString('<meta property="og:image" content="'.url('/brand/og-image.jpg').'">', $html);
        $this->assertStringContainsString('<meta name="twitter:card" content="summary_large_image">', $html);

        $html = Blade::render('<x-seo-head :seo="$seo" />', [
            'seo' => SeoData::make(title: 'Board Game', ogImage: 'https://example.com/storage/products/board-game.jpg'),
        ]);

        $this->assertStringContainsString('<meta property="og:image" content="https://example.com/storage/products/board-game.jpg">', $html);
        $this->assertStringContainsString('<meta name="twitter:card" content="summary_large_image">', $html);
    }

    public function test_home_page_without_an_seo_title_is_titled_by_the_site_name(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('<title>'.brand_name().'</title>', false);
    }

    public function test_auth_pages_keep_their_title_and_are_noindex(): void
    {
        $login = $this->get(route('login'));
        $login->assertOk();
        $login->assertSee('<title>'.__('Log in').' - '.brand_name().'</title>', false);
        $login->assertSee('<meta name="robots" content="noindex, follow">', false);

        $register = $this->get(route('register'));
        $register->assertOk();
        $register->assertSee('<meta name="robots" content="noindex, follow">', false);

        $forgot = $this->get(route('password.request'));
        $forgot->assertOk();
        $forgot->assertSee('<meta name="robots" content="noindex, follow">', false);
    }

    public function test_seller_and_admin_panels_are_noindex(): void
    {
        $this->get(route('admin.login'))
            ->assertOk()
            ->assertSee('<meta name="robots" content="noindex, nofollow">', false);

        $this->actingAs(User::factory()->create())
            ->get(route('seller.fees.calculator'))
            ->assertOk()
            ->assertSee('<meta name="robots" content="noindex, nofollow">', false);
    }

    public function test_product_sitemap_refreshes_when_variants_change_without_a_manual_clear(): void
    {
        $category = Category::create(['name' => 'Home', 'slug' => 'home-goods', 'is_active' => true]);
        $vertical = Vertical::create([
            'category_id' => $category->id,
            'name' => 'Lamps',
            'slug' => 'lamps',
            'hsn_code' => '9405',
            'gst_rate' => 18.0,
            'is_active' => true,
        ]);
        $brand = Brand::create(['name' => 'Glow', 'slug' => 'glow', 'status' => BrandStatus::Approved]);
        $seller = SellerProfile::factory()->create([
            'user_id' => User::factory()->create()->id,
            'store_name' => 'Glow Store',
            'store_slug' => 'glow-store',
            'status' => SellerStatus::Approved,
        ]);

        $product = Product::create([
            'vertical_id' => $vertical->id,
            'brand_id' => $brand->id,
            'title' => 'Desk Lamp',
            'slug' => 'desk-lamp',
            'description' => 'Warm light',
            'qc_status' => ProductQcStatus::Approved,
        ]);
        $first = ProductVariant::create([
            'product_id' => $product->id,
            'upid' => 'LAMP-WHT',
            'variant_key' => 'color:white',
            'qc_status' => VariantQcStatus::Approved,
        ]);
        Listing::create([
            'seller_profile_id' => $seller->id,
            'product_variant_id' => $first->id,
            'sku' => 'SKU-LAMP-WHT',
            'mrp' => 2000,
            'selling_price' => 1500,
            'stock' => 5,
            'status' => ListingStatus::Active,
        ]);

        $this->get(route('sitemap.products', ['chunk' => 1]))->assertOk()->assertSee('LAMP-WHT');

        // A new approved variant joins the cached chunk.
        $second = ProductVariant::create([
            'product_id' => $product->id,
            'upid' => 'LAMP-BLK',
            'variant_key' => 'color:black',
            'qc_status' => VariantQcStatus::Approved,
        ]);
        $this->get(route('sitemap.products', ['chunk' => 1]))->assertSee('LAMP-BLK');

        // A rejected variant leaves it.
        $second->update(['qc_status' => VariantQcStatus::Rejected]);
        $this->get(route('sitemap.products', ['chunk' => 1]))->assertDontSee('LAMP-BLK');

        // A slug change rewrites the URLs.
        $product->update(['slug' => 'warm-desk-lamp']);
        $this->get(route('sitemap.products', ['chunk' => 1]))->assertSee('/warm-desk-lamp/p/LAMP-WHT', false);
    }

    public function test_clearing_the_product_sitemap_retires_every_chunk_key(): void
    {
        $before = [SitemapController::productsChunkKey(1), SitemapController::productsChunkKey(37)];

        SitemapController::clearProductsCache();

        $this->assertNotSame($before[0], SitemapController::productsChunkKey(1));
        $this->assertNotSame($before[1], SitemapController::productsChunkKey(37));
    }
}

#[Layout('layouts.storefront')]
class SeoTestPage extends Component
{
    public function seo(): SeoData
    {
        return SeoData::make(title: 'Page Title', canonical: 'https://example.com/page');
    }

    public function render(): string
    {
        return '<div><livewire:seo-test-child /></div>';
    }
}

class SeoTestChild extends Component
{
    public function seo(): SeoData
    {
        return SeoData::make(title: 'Child Title', canonical: 'https://example.com/child');
    }

    public function render(): string
    {
        return '<div>child rendered</div>';
    }
}
