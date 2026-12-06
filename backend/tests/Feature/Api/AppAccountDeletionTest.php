<?php

use App\Helpdesk\Contracts\AccountDeletionRequestsInterface;
use App\Helpdesk\Models\SupportTicket;
use App\Models\CustomerApiToken;
use App\Models\User;
use App\Services\CustomerApiTokenService;

// DELETE /api/v1/customer/me: the app's "Delete account" (store rule). Same rules as the web settings page.

function deletionToken(User $user): string
{
    return app(CustomerApiTokenService::class)->issue($user, 'Test phone')['plain'];
}

describe('with self-deletion on', function () {
    beforeEach(fn () => config(['app.account_self_delete' => true]));

    it('hard-deletes an account with no orders and signs out every device', function () {
        $user = User::factory()->create(['phone' => '9876511111']);
        $token = deletionToken($user);
        deletionToken($user);

        $this->withToken($token)->deleteJson('/api/v1/customer/me')
            ->assertOk()
            ->assertJsonPath('data.status', 'deleted');

        expect(User::find($user->id))->toBeNull()
            ->and(CustomerApiToken::query()->where('user_id', $user->id)->count())->toBe(0);

        $this->withToken($token)->getJson('/api/v1/customer/me')->assertUnauthorized();
    });

    it('anonymizes an account whose orders are all delivered', function () {
        $user = User::factory()->create(['phone' => '9876522222', 'name' => 'Asha']);
        appTestOrder($user, status: 'delivered');
        $token = deletionToken($user);

        $this->withToken($token)->deleteJson('/api/v1/customer/me')
            ->assertOk()
            ->assertJsonPath('data.status', 'deleted');

        $user->refresh();
        expect($user->isAnonymized())->toBeTrue()
            ->and($user->phone)->toBeNull()
            ->and($user->orders()->count())->toBe(1)
            ->and(CustomerApiToken::query()->where('user_id', $user->id)->count())->toBe(0);
    });

    it('refuses while an order is still open', function () {
        $user = User::factory()->create(['phone' => '9876533333', 'name' => 'Ravi']);
        appTestOrder($user, status: 'placed');
        $token = deletionToken($user);

        $this->withToken($token)->deleteJson('/api/v1/customer/me')
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'account_delete_blocked');

        expect($user->fresh()->name)->toBe('Ravi');
        $this->withToken($token)->getJson('/api/v1/customer/me')->assertOk();
    });

    it('needs a signed-in user', function () {
        $this->deleteJson('/api/v1/customer/me')->assertUnauthorized();
    });
});

describe('with self-deletion off', function () {
    beforeEach(fn () => config(['app.account_self_delete' => false]));

    it('files one support request and keeps the account', function () {
        $user = User::factory()->create(['phone' => '9876544444', 'name' => 'Meera']);
        $token = deletionToken($user);

        $this->withToken($token)->deleteJson('/api/v1/customer/me')
            ->assertStatus(202)
            ->assertJsonPath('data.status', 'requested');
        $this->withToken($token)->deleteJson('/api/v1/customer/me')->assertStatus(202);

        expect($user->fresh()->name)->toBe('Meera')
            ->and(SupportTicket::query()->where('user_id', $user->id)->where('subject', AccountDeletionRequestsInterface::SUBJECT)->count())->toBe(1);
    });

    it('still refuses while an order is open', function () {
        $user = User::factory()->create(['phone' => '9876555555']);
        appTestOrder($user, status: 'packed');

        $this->withToken(deletionToken($user))->deleteJson('/api/v1/customer/me')
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'account_delete_blocked');

        expect(SupportTicket::query()->where('user_id', $user->id)->exists())->toBeFalse();
    });
});
