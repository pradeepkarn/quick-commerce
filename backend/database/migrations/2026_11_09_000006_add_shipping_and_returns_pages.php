<?php

use App\Content\Enums\PageStatus;
use App\Content\Enums\PageType;
use App\Content\Models\ContentPage;
use App\Content\Models\ContentSection;
use App\Content\Services\PagePublishService;
use Illuminate\Database\Migrations\Migration;

/**
 * Policy pages Google Merchant Center checks before it lists products (docs/google-shopping.md): Shipping & Delivery
 * and Returns & Refunds, written from the shop's own rules (free delivery, 7-day returns, claims for damaged or wrong
 * items, personalised items only when faulty). Also removes the demo contact details (example.com email, a made-up
 * helpline and address) from Contact Us. Pages an admin already created or edited are left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Content, not structure: test databases start without any pages
        if (app()->runningUnitTests()) {
            return;
        }

        $email = $this->supportEmail();

        $this->createPage('shipping-policy', 'Shipping & Delivery', 'Shipping & Delivery Policy',
            'Free delivery across India on every order, usually within 3 to 7 days, with tracking and Cash on Delivery.', <<<MD
# Shipping & Delivery

## Delivery charges
Delivery is **free on every order**, with no minimum order value.

## Where we deliver
We deliver across India. Your PIN code is checked at checkout, so you know before you pay whether we deliver to you.

## How long delivery takes
Orders usually arrive **within 3 to 7 days** of being placed. Each order is packed and sent by the seller who sells
the item; personalised (made-to-order) items can take a little longer, as they are made after you order.

## Tracking your order
When your order is on its way you can follow it in **My Orders**, including the courier's tracking.

## Paying
Pay online (UPI, cards, net banking) or choose **Cash on Delivery** where it is available for your order.

## If something goes wrong
If your parcel is delayed, arrives damaged, or something is missing, contact us at {$email} or through
[Help & Support](/support) and we will sort it out. See [Returns & Refunds](/pages/return-policy) for what happens next.
MD);

        $this->createPage('return-policy', 'Returns & Refunds', 'Returns & Refunds Policy',
            'Return most items within 7 days of delivery. Free pickup, refund to your original payment method.', <<<MD
# Returns & Refunds

## Returning an item
You can ask for a return **within 7 days of delivery**. Open the order in **My Orders**, choose the item and the
reason, and we arrange a **free pickup** from your address. Please keep the item unused, with its tags and original
packaging.

## Damaged, defective, wrong or missing items
If an item arrives damaged or faulty, is not what you ordered, or something is missing, tell us within 7 days of
delivery with a photo of the problem. You can choose a **refund or a replacement**.

## Items that cannot be returned
**Personalised items** made with your own details (names, messages, dates or photos) cannot be returned because you
changed your mind; they can only be returned if they arrive damaged, defective, wrong or incomplete.

## Refunds
Once the seller has received and checked the returned item, we refund you:
- **Paid online:** to the card, UPI or account you paid with. Banks usually take **5 to 7 working days** to show it.
- **Cash on Delivery:** to your UPI ID or bank account.

## Cancelling an order
You can cancel an order from **My Orders** until it has been packed, and you get a full refund.

## Need help?
Contact us at {$email} or through [Help & Support](/support).
MD);

        $this->cleanContactPage($email);
    }

    public function down(): void
    {
        // Content is kept: pages are managed in Admin → Pages from here on
    }

    protected function supportEmail(): string
    {
        try {
            $email = brand_support_email();
        } catch (Throwable) {
            $email = null;
        }

        return filled($email) ? (string) $email : 'support@khilauna.com';
    }

    protected function createPage(string $slug, string $title, string $seoTitle, string $seoDescription, string $markdown): void
    {
        if (ContentPage::where('slug', $slug)->exists()) {
            return;
        }

        $page = ContentPage::create([
            'slug' => $slug,
            'title' => $title,
            'type' => PageType::Static,
            'status' => PageStatus::Draft,
            'seo_title' => $seoTitle,
            'seo_description' => $seoDescription,
        ]);

        $this->richText($page, $markdown);
        app(PagePublishService::class)->publish($page);
    }

    /**
     * The demo Contact Us page shipped with example.com contact details; replace it with the real support email.
     */
    protected function cleanContactPage(string $email): void
    {
        $page = ContentPage::where('slug', 'contact-us')->first();
        $section = $page?->sections()->where('type', 'rich_text')->orderBy('position')->first();
        $markdown = (string) ($section?->settings['content_markdown'] ?? '');

        if (! $page || ! $section || ! str_contains($markdown, 'support@example.com')) {
            return;
        }

        $section->update(['settings' => [...$section->settings, 'content_markdown' => <<<MD
# Contact Us

Have a question about an order, a delivery, a return or a product? We are happy to help.

- **Email:** {$email}. We aim to reply within one working day.
- **Help & Support:** [raise a request](/support) and follow it from your account.
- **Grievance Officer:** see our [Grievance Officer](/grievance-officer) page for complaints under the Consumer
  Protection (E-Commerce) Rules.

### Selling on Khilauna
Want to sell your products here? [Apply to become a seller](/seller/apply).
MD]]);

        $page->update(['seo_description' => 'Contact Khilauna customer support by email or through Help & Support.']);
        app(PagePublishService::class)->publish($page);
    }

    protected function richText(ContentPage $page, string $markdown): void
    {
        ContentSection::create([
            'page_id' => $page->id,
            'type' => 'rich_text',
            'schema_version' => 1,
            'position' => 1,
            'visibility' => 'all',
            'is_hidden' => false,
            'settings' => ['content_markdown' => $markdown, 'max_width' => '4xl'],
        ]);
    }
};
