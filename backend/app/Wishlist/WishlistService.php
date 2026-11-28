<?php

namespace App\Wishlist;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * The shopper's wishlist (docs/prompts/wishlist-share.md): in the session for guests, in the database once signed in.
 * Signing in moves the guest list into the account without adding a product twice.
 */
class WishlistService
{
    public const SESSION_KEY = 'wishlist';

    public const GUEST_LIMIT = 100;

    public const USER_LIMIT = 200;

    /**
     * Saved product ids, newest first.
     *
     * @return list<int>
     */
    public function ids(): array
    {
        $user = $this->user();
        if ($user !== null) {
            return array_values(WishlistItem::where('user_id', $user->id)->orderByDesc('created_at')->orderByDesc('id')
                ->pluck('product_id')->map(fn ($id) => (int) $id)->all());
        }

        $saved = $this->guestList();
        arsort($saved);

        return array_map('intval', array_keys($saved));
    }

    public function has(int $productId): bool
    {
        $user = $this->user();

        return $user !== null
            ? WishlistItem::where('user_id', $user->id)->where('product_id', $productId)->exists()
            : array_key_exists($productId, $this->guestList());
    }

    public function count(): int
    {
        $user = $this->user();

        return $user !== null ? WishlistItem::where('user_id', $user->id)->count() : count($this->guestList());
    }

    /**
     * Saves the product, or removes it when it is already saved. Returns whether it is saved now.
     */
    public function toggle(int $productId): bool
    {
        if ($this->has($productId)) {
            $this->remove($productId);

            return false;
        }

        return $this->add($productId);
    }

    /**
     * Saves the product unless it is already saved or the list is full. Returns whether it is saved.
     */
    public function add(int $productId): bool
    {
        $user = $this->user();
        if ($user !== null) {
            if (WishlistItem::where('user_id', $user->id)->where('product_id', $productId)->exists()) {
                return true;
            }
            if (WishlistItem::where('user_id', $user->id)->count() >= self::USER_LIMIT) {
                return false;
            }
            WishlistItem::query()->insertOrIgnore(['user_id' => $user->id, 'product_id' => $productId, 'created_at' => now(), 'updated_at' => now()]);

            return true;
        }

        $saved = $this->guestList();
        if (! array_key_exists($productId, $saved)) {
            if (count($saved) >= self::GUEST_LIMIT) {
                return false;
            }
            $saved[$productId] = now()->getTimestamp();
            session()->put(self::SESSION_KEY, $saved);
        }

        return true;
    }

    public function remove(int $productId): void
    {
        $user = $this->user();
        if ($user !== null) {
            WishlistItem::where('user_id', $user->id)->where('product_id', $productId)->delete();

            return;
        }

        $saved = $this->guestList();
        unset($saved[$productId]);
        session()->put(self::SESSION_KEY, $saved);
    }

    /**
     * Moves the guest list into the account: products already saved there are not added again (the older saved date
     * is kept), the account's limit is respected, and the session list is cleared.
     */
    public function mergeGuestIntoUser(User $user): int
    {
        $saved = $this->guestList();
        session()->forget(self::SESSION_KEY);
        if ($saved === []) {
            return 0;
        }

        return DB::transaction(function () use ($user, $saved) {
            $existing = WishlistItem::where('user_id', $user->id)->get()->keyBy('product_id');
            $room = max(0, self::USER_LIMIT - $existing->count());
            asort($saved); // oldest first, so a full list keeps the earliest saves
            $added = 0;

            foreach ($saved as $productId => $savedAt) {
                $when = CarbonImmutable::createFromTimestamp((int) $savedAt);
                $item = $existing->get($productId);
                if ($item !== null) {
                    if ($item->created_at !== null && $when->lessThan($item->created_at)) {
                        $item->forceFill(['created_at' => $when])->save();
                    }

                    continue;
                }
                if ($room <= 0) {
                    break;
                }
                $added += WishlistItem::query()->insertOrIgnore(['user_id' => $user->id, 'product_id' => (int) $productId, 'created_at' => $when, 'updated_at' => now()]);
                $room--;
            }

            return $added;
        });
    }

    /**
     * @return array<int, int> product id => saved at (unix time)
     */
    private function guestList(): array
    {
        $saved = session()->get(self::SESSION_KEY, []);
        if (! is_array($saved)) {
            return [];
        }

        $clean = [];
        foreach ($saved as $productId => $savedAt) {
            if (is_numeric($productId) && (int) $productId > 0) {
                $clean[(int) $productId] = is_numeric($savedAt) ? (int) $savedAt : 0;
            }
        }

        return $clean;
    }

    private function user(): ?User
    {
        $user = Auth::guard('web')->user();

        return $user instanceof User ? $user : null;
    }
}
