<?php

use App\Helpdesk\Enums\TicketCategory;
use App\Helpdesk\Enums\TicketStatus;
use App\Helpdesk\Models\SupportTicket;
use App\Helpdesk\Services\HelpdeskService;
use App\Models\Admin;
use App\Models\User;
use App\Orders\Enums\OrderStatus;
use App\Orders\Enums\PaymentMethod;
use App\Orders\Enums\PaymentStatus;
use App\Orders\Models\Order;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

function helpdeskOrderFor(User $user, string $number = 'KH-ORD-HELP1'): Order
{
    return Order::create([
        'order_number' => $number,
        'user_id' => $user->id,
        'checkout_intent_id' => 'intent-'.$number,
        'status' => OrderStatus::Placed,
        'delivery_address' => [],
        'delivery_state' => 'Karnataka',
        'payment_method' => PaymentMethod::CashOnDelivery,
        'payment_status' => PaymentStatus::Pending,
        'items_mrp_total' => 50000,
        'discount_total' => 0,
        'delivery_fee' => 0,
        'grand_total' => 50000,
        'placed_at' => now(),
    ]);
}

function openHelpdeskTicket(User $user, array $overrides = []): SupportTicket
{
    return app(HelpdeskService::class)->openCustomerTicket(
        user: $user,
        category: $overrides['category'] ?? TicketCategory::OrderIssue,
        subject: $overrides['subject'] ?? 'Wrong size received',
        body: $overrides['body'] ?? 'I ordered size M but got size L in the box.',
        orderNumber: $overrides['orderNumber'] ?? null,
        attachments: $overrides['attachments'] ?? [],
    );
}

beforeEach(function () {
    Mail::fake();
    Storage::fake('local');
});

test('customer cannot link someone else\'s order', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $otherOrder = helpdeskOrderFor($other, 'KH-ORD-OTHER');

    expect(fn () => openHelpdeskTicket($user, ['orderNumber' => $otherOrder->order_number]))
        ->toThrow(DomainException::class, 'We could not find that order on your account.');

    expect(SupportTicket::count())->toBe(0);
});

test('subject and message lengths are validated', function () {
    $user = User::factory()->create();

    expect(fn () => openHelpdeskTicket($user, ['subject' => 'Hi', 'body' => 'short']))
        ->toThrow(ValidationException::class);
});

test('attachments must be images or PDFs and at most three', function () {
    $user = User::factory()->create();

    expect(fn () => openHelpdeskTicket($user, ['attachments' => [UploadedFile::fake()->create('virus.exe', 10)]]))
        ->toThrow(ValidationException::class);

    expect(fn () => openHelpdeskTicket($user, ['attachments' => array_fill(0, 4, UploadedFile::fake()->image('a.jpg'))]))
        ->toThrow(ValidationException::class);

    expect(SupportTicket::count())->toBe(0);
});

test('customer cannot have more than the allowed number of open tickets', function () {
    config(['helpdesk.max_open_tickets' => 2]);
    $user = User::factory()->create();

    openHelpdeskTicket($user);
    openHelpdeskTicket($user);

    expect(fn () => openHelpdeskTicket($user))->toThrow(DomainException::class);
});

test('resolved tickets close automatically after the configured days', function () {
    $user = User::factory()->create();
    $admin = Admin::factory()->create();
    $stale = openHelpdeskTicket($user);
    $fresh = openHelpdeskTicket($user);
    $helpdesk = app(HelpdeskService::class);

    $this->travelTo(now()->subDays(8), function () use ($helpdesk, $stale, $admin) {
        $helpdesk->replyAsStaff($stale, $admin, 'Replacement shipped.', statusAfter: TicketStatus::Resolved);
    });
    $helpdesk->replyAsStaff($fresh, $admin, 'Refund issued.', statusAfter: TicketStatus::Resolved);

    $this->artisan('helpdesk:close-resolved')->assertSuccessful();

    expect($stale->refresh()->status)->toBe(TicketStatus::Closed)
        ->and($fresh->refresh()->status)->toBe(TicketStatus::Resolved);
});
