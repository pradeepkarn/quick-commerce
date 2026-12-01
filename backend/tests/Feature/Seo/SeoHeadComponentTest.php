<?php

namespace Tests\Feature\Seo;

use App\Content\Enums\PageStatus;
use App\Content\Enums\PageType;
use App\Content\Models\ContentPage;
use App\Models\Brand;
use App\Support\SeoData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SeoHeadComponentTest extends TestCase
{
    use RefreshDatabase;

    public function test_seo_data_title_formatting_prevents_duplicate_brand(): void
    {
        $seo1 = SeoData::make(title: 'Wireless Headphones');
        $this->assertEquals('Wireless Headphones - '.brand_name(), $seo1->formattedTitle());

        // Already has brand suffix
        $seo2 = SeoData::make(title: 'Wireless Headphones - '.brand_name());
        $this->assertEquals('Wireless Headphones - '.brand_name(), $seo2->formattedTitle());

        // Empty title
        $seo3 = SeoData::make(title: '');
        $this->assertEquals(brand_name(), $seo3->formattedTitle());
    }

    public function test_seo_data_title_is_shortened_to_the_limit_at_a_word_boundary(): void
    {
        $long = 'Ultra Comfortable Breathable Cotton Round Neck T-Shirt For Men Pack Of Three';
        $title = SeoData::make(title: $long)->formattedTitle('Khilauna');

        $this->assertLessThanOrEqual(SeoData::TITLE_LIMIT, mb_strlen($title));
        $this->assertStringEndsWith('… - Khilauna', $title);
        $this->assertStringStartsWith('Ultra Comfortable Breathable Cotton Round', $title);

        // og:title keeps the full title
        $this->assertSame($long, SeoData::make(title: $long)->title);
    }

    public function test_seo_data_description_sanitizing_and_word_boundary_truncation(): void
    {
        $htmlDesc = '<p>Check out this <strong>fantastic</strong> product with &amp; rich details!</p>';
        $this->assertEquals('Check out this fantastic product with & rich details!', SeoData::sanitizeDescription($htmlDesc));

        $longText = str_repeat('Word ', 40); // 200 chars
        $sanitized = SeoData::sanitizeDescription($longText, 100);
        $this->assertLessThanOrEqual(103, strlen($sanitized)); // 100 + '...'
        $this->assertStringEndsWith('...', $sanitized);
        $this->assertFalse(str_ends_with(substr($sanitized, 0, -3), ' ')); // no trailing space before ...
    }

    public function test_seo_data_canonical_sanitizing_strips_tracking_params(): void
    {
        $raw = 'https://example.com/products?utm_source=google&utm_medium=cpc&utm_campaign=summer&category=shoes&fbclid=xyz123&gclid=abc456&ref=affiliate';
        $clean = SeoData::sanitizeCanonicalUrl($raw);

        $this->assertEquals('https://example.com/products?category=shoes', $clean);
    }

    public function test_static_page_seo_with_custom_meta_and_fallback(): void
    {
        // 1. Page with custom SEO title and description
        $pageWithSeo = ContentPage::create([
            'slug' => 'privacy-policy',
            'title' => 'Privacy Policy',
            'type' => PageType::Static,
            'status' => PageStatus::Published,
            'seo_title' => 'Our Privacy Commitment',
            'seo_description' => 'Learn how we protect your personal information and uphold strict privacy standards.',
            'content' => ['body' => 'Full privacy policy content here.'],
        ]);

        $res1 = $this->get(route('content.page', ['slug' => 'privacy-policy']));
        $res1->assertOk();
        $res1->assertSee('<title>Our Privacy Commitment - '.brand_name().'</title>', false);
        $res1->assertSee('<meta name="description" content="Learn how we protect your personal information and uphold strict privacy standards.">', false);
        $res1->assertSee('<link rel="canonical" href="'.route('content.page', ['slug' => 'privacy-policy']).'">', false);

        // 2. Page without custom SEO metadata (falls back to title, no meta description tag)
        $pageFallback = ContentPage::create([
            'slug' => 'terms-of-service',
            'title' => 'Terms of Service',
            'type' => PageType::Static,
            'status' => PageStatus::Published,
            'content' => ['body' => 'These are the official terms of service for our users.'],
        ]);

        $res2 = $this->get(route('content.page', ['slug' => 'terms-of-service']));
        $res2->assertOk();
        $res2->assertSee('<title>Terms of Service - '.brand_name().'</title>', false);
        $res2->assertDontSee('<meta name="description"', false);
    }
}
