<?php

use App\Catalog\Enums\ProductVideoReview;
use App\Catalog\Enums\ProductVideoStatus;
use App\Catalog\Enums\VideoCommentStatus;
use App\Catalog\Models\ProductVideo;
use App\Catalog\Models\VideoComment;
use App\Catalog\Models\VideoLike;
use App\Catalog\Models\VideoShare;
use App\Models\Admin;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * Likes, shares and comments on reels (docs/prompts/product-videos.md, V3b).
 */
beforeEach(function () {
    Storage::fake('public');
    $this->videos = collect(['Moon Lamp', 'Star Lamp', 'Heart Lamp'])->map(function (string $title) {
        $product = makeSearchableProduct(['title' => $title]);

        return ProductVideo::create([
            'product_id' => $product->id,
            'status' => ProductVideoStatus::Ready,
            'review_status' => ProductVideoReview::Approved,
            'path' => "product-videos/{$product->id}/clip.mp4",
            'poster_path' => "product-videos/{$product->id}/clip.jpg",
            'duration_ms' => 15_000,
            'processed_at' => now(),
        ]);
    });
    $this->video = $this->videos[0];
});

function homePage(): Testable
{
    return Livewire::test('pages::storefront.home-page');
}

test('a guest likes and unlikes a reel; signing in moves the like to the account without counting twice', function () {
    [$first, $second] = [$this->videos[0], $this->videos[1]];

    expect(homePage()->call('reelLike', $first->id)->effects['returns'][0])->toBe(['liked' => true, 'likes' => 1]);
    expect(homePage()->call('reelLike', $first->id)->effects['returns'][0])->toBe(['liked' => false, 'likes' => 0]);

    homePage()->call('reelLike', $first->id)->call('reelLike', $second->id);
    expect(VideoLike::whereNotNull('guest_token')->count())->toBe(2);

    // The account already liked the first video on another device
    $user = User::factory()->create();
    VideoLike::create(['product_video_id' => $first->id, 'user_id' => $user->id]);

    Auth::guard('web')->login($user);

    expect(VideoLike::count())->toBe(2)
        ->and(VideoLike::whereNotNull('guest_token')->count())->toBe(0)
        ->and(VideoLike::where('user_id', $user->id)->pluck('product_video_id')->sort()->values()->all())->toBe([$first->id, $second->id]);

    expect(homePage()->instance()->reelEngagement['liked'])->toEqualCanonicalizing([$first->id, $second->id]);
});

test('a signed-in like is kept on the account and shown in the counts', function () {
    $user = User::factory()->create();
    Livewire::actingAs($user)->test('pages::storefront.home-page')->call('reelLike', $this->video->id);

    expect(VideoLike::sole()->user_id)->toBe($user->id)
        ->and(VideoLike::sole()->guest_token)->toBeNull();

    $page = Livewire::actingAs($user)->test('pages::storefront.home-page');
    expect($page->instance()->reelEngagement['counts'][$this->video->id]['likes'])->toBe(1)
        ->and($page->instance()->reelEngagement['liked'])->toBe([$this->video->id]);
});

test('likes only work on videos in the row', function () {
    $this->video->update(['review_status' => ProductVideoReview::Pending]);

    expect(homePage()->call('reelLike', $this->video->id)->effects['returns'][0])->toBe(['liked' => false, 'likes' => 0])
        ->and(VideoLike::count())->toBe(0);
});

test('shares are counted by where they went, and links open the reel', function () {
    homePage()->call('reelShare', $this->video->id, 'whatsapp')->call('reelShare', $this->video->id, 'copy')
        ->call('reelShare', $this->video->id, 'nowhere');

    expect(VideoShare::pluck('medium')->sort()->values()->all())->toBe(['copy', 'whatsapp']);

    $html = $this->get('/')->assertOk()->getContent();
    expect($html)->toContain(rawurlencode(route('reels.watch', ['reel' => $this->video->product_id, 'utm_source' => 'share', 'utm_medium' => 'whatsapp'])));
});

test('a shared reel link opens that reel and previews with its own poster and title', function () {
    $product = $this->video->product;
    $poster = Storage::disk('public')->url($this->video->poster_path);

    $html = $this->get(route('reels.watch', ['reel' => $product->id, 'utm_source' => 'share', 'utm_medium' => 'whatsapp']))
        ->assertOk()
        ->assertSeeHtml('data-test="home-watch-and-shop"')
        ->getContent();

    expect($html)->toContain('<meta property="og:image" content="'.e($poster).'"')
        ->and($html)->toContain('<meta property="og:title" content="'.e($product->title.' (video)'))
        ->and($html)->toContain('<meta property="og:type" content="video.other"')
        ->and($html)->toContain('noindex, follow')
        ->and($html)->toContain('<link rel="canonical" href="'.e(route('product.show', ['slug' => $product->slug, 'upid' => $product->variants()->value('upid')])).'"')
        // The player opens it at once
        ->and($html)->toContain('const initial = '.$product->id.';');

    // A reel that is not shown any more: the home page
    $this->video->update(['review_status' => ProductVideoReview::Rejected]);
    $this->get(route('reels.watch', ['reel' => $product->id]))->assertRedirect(route('home'));
});

test('commenting needs sign-in; "Sign in to comment" comes back to the same reel', function () {
    $result = homePage()->call('reelComment', $this->video->id, 'Lovely lamp')->effects['returns'][0];
    expect($result['error'])->toBe('Sign in to comment.')
        ->and(VideoComment::count())->toBe(0);

    homePage()->call('reelSignIn', $this->video->product_id)->assertRedirect(route('login'));
    expect(session('url.intended'))->toBe(route('home').'#watch='.$this->video->product_id);
});

test('comments with links, phone numbers or emails are refused, and at most five an hour', function (string $body, string $message) {
    $user = User::factory()->create();
    $result = Livewire::actingAs($user)->test('pages::storefront.home-page')->call('reelComment', $this->video->id, $body)->effects['returns'][0];

    expect($result['error'])->toContain($message)
        ->and(VideoComment::count())->toBe(0);
})->with([
    'link' => ['See www.example.com for more', 'links'],
    'website' => ['Buy at cheaplamps.in', 'links'],
    'phone' => ['Call me on 98765 43210', 'a phone number'],
    'email' => ['Write to me at asha@example.org', 'an email address'],
    'too long' => [str_repeat('a', 301), '300 characters'],
]);

test('a customer can post five comments an hour', function () {
    $user = User::factory()->create();
    $page = Livewire::actingAs($user)->test('pages::storefront.home-page');
    foreach (range(1, 5) as $n) {
        expect($page->call('reelComment', $this->video->id, "Nice one {$n}")->effects['returns'][0]['error'])->toBeNull();
    }

    expect($page->call('reelComment', $this->video->id, 'One more')->effects['returns'][0]['error'])->toContain('try again in a while')
        ->and(VideoComment::count())->toBe(5);
});

test('a waiting comment shows only to its writer; once approved everyone sees it and it is counted', function () {
    $writer = User::factory()->create(['name' => 'asha verma']);
    $other = User::factory()->create();

    $mine = Livewire::actingAs($writer)->test('pages::storefront.home-page')->call('reelComment', $this->video->id, 'So pretty!')->effects['returns'][0];
    expect($mine['error'])->toBeNull()
        ->and($mine['count'])->toBe(0)
        ->and($mine['comments'][0])->toMatchArray(['body' => 'So pretty!', 'status' => 'pending', 'label' => 'Waiting for approval', 'mine' => true, 'name' => 'Asha V.']);

    expect(Livewire::actingAs($other)->test('pages::storefront.home-page')->call('reelComments', $this->video->id)->effects['returns'][0]['comments'])->toBe([]);

    VideoComment::sole()->update(['status' => VideoCommentStatus::Approved]);

    $seen = Livewire::actingAs($other)->test('pages::storefront.home-page')->call('reelComments', $this->video->id)->effects['returns'][0];
    expect($seen['count'])->toBe(1)
        ->and($seen['comments'][0])->toMatchArray(['body' => 'So pretty!', 'mine' => false, 'name' => 'Asha V.']);

    // Only the writer can delete it
    Livewire::actingAs($other)->test('pages::storefront.home-page')->call('reelDeleteComment', $this->video->id, VideoComment::sole()->id);
    expect(VideoComment::count())->toBe(1);
    Livewire::actingAs($writer)->test('pages::storefront.home-page')->call('reelDeleteComment', $this->video->id, VideoComment::sole()->id);
    expect(VideoComment::count())->toBe(0);
});

test('admin approves, rejects and hides comments and sees likes, shares and comments per video', function () {
    $admin = Admin::factory()->superAdmin()->create();
    $user = User::factory()->create(['name' => 'Ravi Kumar']);
    $a = VideoComment::create(['product_video_id' => $this->video->id, 'user_id' => $user->id, 'body' => 'Great gift', 'status' => VideoCommentStatus::Pending]);
    $b = VideoComment::create(['product_video_id' => $this->video->id, 'user_id' => $user->id, 'body' => 'Not nice words', 'status' => VideoCommentStatus::Pending]);
    VideoLike::create(['product_video_id' => $this->video->id, 'user_id' => $user->id]);
    VideoShare::create(['product_video_id' => $this->video->id, 'medium' => 'whatsapp']);
    VideoShare::create(['product_video_id' => $this->video->id, 'medium' => 'whatsapp']);

    $this->actingAs($admin, 'admin')->get(route('admin.catalog.products.videos'))->assertOk()->assertSee('Video engagement');

    $page = Livewire::actingAs($admin, 'admin')->test('pages::admin.catalog.video-engagement')
        ->assertSee('Moon Lamp')
        ->assertSee('WhatsApp 2')
        ->assertSee('2 waiting');
    expect($page->instance()->pendingCount)->toBe(2)
        ->and($page->instance()->totals)->toBe(['likes' => 1, 'shares' => 2, 'comments' => 0]);

    $page->set('tab', 'comments')->assertSee('Great gift')->assertSee('shown as Ravi K.')
        ->call('approveComment', $a->id)
        ->call('rejectComment', $b->id);
    expect($a->fresh()->status)->toBe(VideoCommentStatus::Approved)
        ->and($a->fresh()->reviewed_by_admin_id)->toBe($admin->id)
        ->and($b->fresh()->status)->toBe(VideoCommentStatus::Rejected)
        ->and($page->instance()->pendingCount)->toBe(0);

    $page->call('hideComment', $a->id);
    expect($a->fresh()->status)->toBe(VideoCommentStatus::Hidden);
});

test('only admins with catalog QC can open video engagement', function () {
    $admin = Admin::factory()->create();

    $this->actingAs($admin, 'admin')->get(route('admin.catalog.products.videos'))->assertForbidden();
});

test('removing a video removes its likes, shares and comments', function () {
    $user = User::factory()->create();
    VideoLike::create(['product_video_id' => $this->video->id, 'user_id' => $user->id]);
    VideoShare::create(['product_video_id' => $this->video->id, 'medium' => 'x']);
    VideoComment::create(['product_video_id' => $this->video->id, 'user_id' => $user->id, 'body' => 'Hi', 'status' => VideoCommentStatus::Approved]);

    $this->video->delete();

    expect(VideoLike::count() + VideoShare::count() + VideoComment::count())->toBe(0);
});
