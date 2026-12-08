<?php

use App\Models\Admin;
use App\Models\ListingPhoto;
use App\Services\ProductImageResizer;
use App\Stores\Tenancy\MerchantScope;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts.admin')] #[Title('Store photos')] class extends Component
{
    use WithPagination;

    public function removePhoto(int $id): void
    {
        $this->authorize('catalog.qc');

        $photo = ListingPhoto::query()->whereNull('removed_at')->findOrFail($id);
        $admin = Auth::guard('admin')->user();

        Storage::disk('public')->delete($photo->path);
        app(ProductImageResizer::class)->deleteResized($photo);
        $photo->update([
            'removed_by_admin_id' => $admin instanceof Admin ? $admin->id : null,
            'removed_at' => now(),
        ]);

        unset($this->photos);
        session()->flash('status', 'Store photo removed.');
    }

    /** @return LengthAwarePaginator<int, ListingPhoto> */
    #[Computed]
    public function photos(): LengthAwarePaginator
    {
        return ListingPhoto::query()
            ->whereNull('removed_at')
            ->with([
                'listing' => fn ($q) => $q->withoutGlobalScope(MerchantScope::class)->with(['sellerProfile', 'variant.product']),
            ])
            ->latest('id')
            ->paginate(24);
    }
}; ?>

<div class="space-y-6">
    <div>
        <h1 class="text-xl font-bold text-zinc-900 dark:text-white">Store photos</h1>
        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
            Photos added by stores to their own listings. Remove anything misleading or off-brand.
        </p>
    </div>

    @if (session('status'))
        <div class="rounded-lg border border-emerald-300 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 dark:border-emerald-900/60 dark:bg-emerald-950/30 dark:text-emerald-200">
            {{ session('status') }}
        </div>
    @endif

    @if ($this->photos->isEmpty())
        <div class="rounded-xl border border-zinc-200 bg-white p-8 text-center text-sm text-zinc-500 dark:border-zinc-800 dark:bg-zinc-900 dark:text-zinc-400">
            No store photos uploaded yet.
        </div>
    @else
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            @foreach ($this->photos as $photo)
                @php
                    $listing = $photo->listing;
                    $product = $listing?->variant?->product;
                @endphp
                <div wire:key="store-photo-{{ $photo->id }}" class="overflow-hidden rounded-xl border border-zinc-200 bg-white dark:border-zinc-800 dark:bg-zinc-900">
                    <img src="{{ $photo->url(320) }}" alt="{{ $product?->title ?? 'Store photo' }}" class="h-44 w-full object-cover bg-zinc-100 dark:bg-zinc-800">
                    <div class="space-y-2 p-3 text-xs">
                        <div class="font-semibold text-zinc-900 dark:text-white truncate">
                            {{ $product?->title ?? 'Unknown product' }}
                        </div>
                        <div class="text-zinc-500 dark:text-zinc-400 truncate">
                            Store: {{ $listing?->sellerProfile?->store_name ?? 'Unknown' }}
                        </div>
                        <div class="flex items-center justify-between pt-1">
                            <span class="text-zinc-400">{{ $photo->created_at?->diffForHumans() }}</span>
                            <button type="button"
                                    wire:click="removePhoto({{ $photo->id }})"
                                    wire:confirm="Remove this store photo?"
                                    class="rounded-md bg-rose-50 px-2.5 py-1 font-medium text-rose-700 hover:bg-rose-100 dark:bg-rose-950/40 dark:text-rose-300">
                                Remove
                            </button>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>

        <div>
            {{ $this->photos->links() }}
        </div>
    @endif
</div>
