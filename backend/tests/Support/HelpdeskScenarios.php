<?php

// Shared scenario for support relay and case-view tests.

use App\Enums\SellerStatus;
use App\Helpdesk\Enums\TicketCategory;
use App\Helpdesk\Models\SupportTicket;
use App\Helpdesk\Services\HelpdeskService;
use App\Models\Admin;
use App\Models\SellerProfile;
use App\Models\User;
use App\Orders\Adapters\HelpdeskSellerOrderLookupAdapter;
use App\Support\AdminPermissions;
use Illuminate\Http\UploadedFile;
use Spatie\Permission\Models\Role;

/**
 * A customer (Asha Verma) with an order from one seller (Toy Kingdom), and a customer ticket about it.
 *
 * @return array{customer: User, seller: User, sellerOrder: object{id: string, order_id: string}, ticket: SupportTicket, admin: Admin}
 */
function relayScenario(): array
{
    $customer = User::factory()->create(['name' => 'Asha Verma', 'email' => 'asha@example.com']);
    $seller = User::factory()->create(['email' => 'owner@toykingdom.example']);
    $profile = SellerProfile::factory()->create(['user_id' => $seller->id, 'status' => SellerStatus::Approved, 'store_name' => 'Toy Kingdom']);

    $order = appTestOrder($customer, $profile, 'delivered', 'KH-ORD-RELAY');
    $sellerOrder = (object) [
        'id' => HelpdeskSellerOrderLookupAdapter::key((string) $order->id, $profile->id),
        'order_id' => (string) $order->id,
        'order' => $order,
    ];

    $ticket = app(HelpdeskService::class)->openCustomerTicket(
        user: $customer,
        category: TicketCategory::OrderIssue,
        subject: 'Wrong size received',
        body: 'I ordered size M but got size L.',
        orderNumber: 'KH-ORD-RELAY',
        attachments: [UploadedFile::fake()->image('asha_box_photo.jpg', 200, 200)],
    );

    $admin = Admin::factory()->create(['is_active' => true, 'name' => 'Ravi Agent']);
    $role = Role::findOrCreate('Relay '.uniqid(), 'admin');
    $role->givePermissionTo([AdminPermissions::SUPPORT_VIEW, AdminPermissions::SUPPORT_REPLY]);
    $admin->assignRole($role);

    return ['customer' => $customer, 'seller' => $seller->fresh(), 'sellerOrder' => $sellerOrder, 'ticket' => $ticket, 'admin' => $admin->fresh()];
}

function askRelaySeller(array $s, string $body = 'The customer reports size L instead of M. Do you have M in stock?', array $refs = []): SupportTicket
{
    return app(HelpdeskService::class)->askSeller(
        customerTicket: $s['ticket']->fresh(),
        admin: $s['admin'],
        sellerOrderId: $s['sellerOrder']->id,
        category: TicketCategory::SellerOrders,
        subject: 'Order KH-ORD-RELAY: wrong size',
        body: $body,
        attachmentRefs: $refs,
    );
}
