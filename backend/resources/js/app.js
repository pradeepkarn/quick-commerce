/*
 * Wishlist (docs/prompts/wishlist-share.md): one list for every heart on the page and the header count.
 * The page gives the saved product ids in <script type="application/json" id="kh-wishlist">; pressing a heart asks
 * the server to save or remove the product and updates every heart at once.
 */
function readSaved() {
    try {
        const el = document.getElementById('kh-wishlist');
        const ids = el ? JSON.parse(el.textContent || '[]') : [];

        return Array.isArray(ids) ? ids.map(Number) : [];
    } catch {
        return [];
    }
}

function wishlistStore() {
    return {
        ids: readSaved(),
        busy: [],
        has(id) {
            return this.ids.includes(Number(id));
        },
        async toggle(id) {
            id = Number(id);
            if (this.busy.includes(id)) {
                return;
            }
            this.busy.push(id);
            try {
                const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
                const response = await fetch(`/wishlist/${id}`, {
                    method: 'POST',
                    headers: { 'X-CSRF-TOKEN': token, 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },
                    credentials: 'same-origin',
                });
                if (response.status === 419) {
                    window.location.reload();

                    return;
                }
                if (!response.ok) {
                    return;
                }
                const data = await response.json();
                this.ids = data.saved ? [...new Set([id, ...this.ids])] : this.ids.filter((x) => x !== id);
                if (data.full) {
                    window.alert('Your wishlist is full. Remove something to save this.');
                }
                window.dispatchEvent(new CustomEvent('wishlist-changed', { detail: { id, saved: data.saved } }));
            } finally {
                this.busy = this.busy.filter((x) => x !== id);
            }
        },
    };
}

function registerWishlist(Alpine) {
    if (!Alpine.store('wishlist')) {
        Alpine.store('wishlist', wishlistStore());
    }
}

if (window.Alpine) {
    registerWishlist(window.Alpine);
} else {
    document.addEventListener('alpine:init', () => registerWishlist(window.Alpine));
}

// After a wire:navigate page change (or signing in), take the list the new page brought
document.addEventListener('livewire:navigated', () => {
    if (window.Alpine?.store('wishlist')) {
        window.Alpine.store('wishlist').ids = readSaved();
    }
});
