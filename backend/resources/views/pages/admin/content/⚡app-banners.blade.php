<?php

use App\Content\Enums\AppBannerLinkType;
use App\Content\Models\AppBanner;
use App\Content\Services\AppBannerService;
use App\Content\Services\MediaUploadService;
use App\Models\Category;
use App\Models\Product;
use App\Services\AdminActivityLogger;
use App\Support\AdminPermissions;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

/*
| Customer app home banners (docs/prompts/customer-theme-chunk-c.md): the carousel at the top of the app's home
| screen. Each banner links to a category, product, search, collection or https web link, and can have start and
| end dates (entered in IST). Images go into the content media library and get phone-sized WebP copies.
*/
new #[Layout('layouts.admin')] #[Title('App banners')] class extends Component {
    use WithFileUploads;

    public bool $showForm = false;

    public ?int $editingId = null;

    /** @var \Livewire\Features\SupportFileUploads\TemporaryUploadedFile|null */
    public $upload = null;

    public ?int $mediaId = null;

    public string $alt_text = '';

    public string $link_type = 'category';

    public string $link_value = '';

    public string $productSearch = '';

    public string $starts_at = '';

    public string $ends_at = '';

    public bool $is_active = true;

    public function mount(): void
    {
        $this->authorize(AdminPermissions::PAGES_VIEW);
    }

    public function create(): void
    {
        $this->authorize(AdminPermissions::PAGES_MANAGE);
        $this->resetForm();
        $this->showForm = true;
    }

    public function edit(int $id): void
    {
        $this->authorize(AdminPermissions::PAGES_MANAGE);
        $banner = AppBanner::query()->findOrFail($id);
        $tz = (string) config('app.display_timezone', 'Asia/Kolkata');

        $this->resetForm();
        $this->editingId = $banner->id;
        $this->mediaId = $banner->content_media_id;
        $this->alt_text = $banner->alt_text;
        $this->link_type = $banner->link_type->value;
        $this->link_value = $banner->link_value;
        $this->starts_at = $banner->starts_at?->setTimezone($tz)->format('Y-m-d\TH:i') ?? '';
        $this->ends_at = $banner->ends_at?->setTimezone($tz)->format('Y-m-d\TH:i') ?? '';
        $this->is_active = $banner->is_active;
        $this->showForm = true;
    }

    public function cancel(): void
    {
        $this->resetForm();
    }

    public function updatedLinkType(): void
    {
        $this->link_value = '';
        $this->productSearch = '';
        $this->resetValidation('link_value');
    }

    public function pickProduct(int $id): void
    {
        $this->link_value = (string) $id;
        $this->productSearch = '';
    }

    public function save(): void
    {
        $this->authorize(AdminPermissions::PAGES_MANAGE);

        $this->validate([
            'upload' => [$this->mediaId === null ? 'required' : 'nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'alt_text' => ['required', 'string', 'max:160'],
            'link_type' => ['required', 'string'],
            'link_value' => ['required', 'string', 'max:500'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date'],
        ], [
            'upload.required' => 'Upload an image for the banner.',
            'alt_text.required' => 'Describe the banner in a few words (read out to blind shoppers).',
            'link_value.required' => 'Say where the banner goes.',
        ]);

        $mediaId = $this->mediaId;
        if ($this->upload !== null) {
            $mediaId = app(MediaUploadService::class)->upload($this->upload, $this->alt_text)->id;
        }

        $adminId = Auth::guard('admin')->id();
        $banner = app(AppBannerService::class)->save([
            'content_media_id' => (int) $mediaId,
            'alt_text' => $this->alt_text,
            'link_type' => $this->link_type,
            'link_value' => $this->link_value,
            'starts_at' => $this->starts_at,
            'ends_at' => $this->ends_at,
            'is_active' => $this->is_active,
        ], $this->editingId ? AppBanner::query()->findOrFail($this->editingId) : null, $adminId ? (int) $adminId : null);

        AdminActivityLogger::log($this->editingId ? 'app_banner.updated' : 'app_banner.created', $banner, [
            'link_type' => $banner->link_type->value,
            'link_value' => $banner->link_value,
        ]);

        session()->flash('status', $this->editingId ? 'Banner saved.' : 'Banner added.');
        $this->resetForm();
        unset($this->banners);
    }

    public function move(int $id, int $direction): void
    {
        $this->authorize(AdminPermissions::PAGES_MANAGE);
        app(AppBannerService::class)->move(AppBanner::query()->findOrFail($id), $direction);
        unset($this->banners);
    }

    public function toggle(int $id): void
    {
        $this->authorize(AdminPermissions::PAGES_MANAGE);
        $banner = AppBanner::query()->findOrFail($id);
        $banner->update(['is_active' => ! $banner->is_active]);
        AdminActivityLogger::log('app_banner.toggled', $banner, ['is_active' => $banner->is_active]);
        unset($this->banners);
    }

    public function delete(int $id): void
    {
        $this->authorize(AdminPermissions::PAGES_MANAGE);
        $banner = AppBanner::query()->findOrFail($id);
        AdminActivityLogger::log('app_banner.deleted', $banner, ['link_type' => $banner->link_type->value]);
        $banner->delete();
        if ($this->editingId === $id) {
            $this->resetForm();
        }
        session()->flash('status', 'Banner removed. Its image stays in the media library.');
        unset($this->banners);
    }

    /** @return Collection<int, AppBanner> */
    #[Computed]
    public function banners(): Collection
    {
        return AppBanner::query()->with('media')->orderBy('sort_order')->orderBy('id')->get();
    }

    /** @return array<int, string> Active categories as "Parent › Child", by id */
    #[Computed]
    public function categoryOptions(): array
    {
        $all = Category::query()->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get()->keyBy('id');
        $label = function (Category $c) use ($all): string {
            $parent = $c->parent_id ? $all->get($c->parent_id) : null;

            return $parent ? $parent->name.' › '.$c->name : $c->name;
        };

        return $all->map($label)->sort()->all();
    }

    /** @return Collection<int, Product> */
    #[Computed]
    public function productResults(): Collection
    {
        $term = trim($this->productSearch);
        if (mb_strlen($term) < 2) {
            return new Collection;
        }

        return Product::query()->where('title', 'like', '%'.$term.'%')->orderBy('title')->limit(10)->get(['id', 'title']);
    }

    public function linkLabel(AppBanner|null $banner = null): string
    {
        $type = $banner ? $banner->link_type : AppBannerLinkType::tryFrom($this->link_type);
        $value = $banner ? $banner->link_value : $this->link_value;
        if ($type === null || $value === '') {
            return '';
        }

        return match ($type) {
            AppBannerLinkType::Category => $this->categoryOptions[(int) $value] ?? 'Category #'.$value.' (inactive)',
            AppBannerLinkType::Product => Product::query()->whereKey((int) $value)->value('title') ?? 'Product #'.$value,
            AppBannerLinkType::Collection => AppBannerService::COLLECTIONS[$value] ?? $value,
            AppBannerLinkType::Search => '“'.$value.'”',
            AppBannerLinkType::Url => $value,
        };
    }

    public function shapeWarning(): ?string
    {
        if ($this->upload === null) {
            return null;
        }
        $size = @getimagesize($this->upload->getRealPath());

        return $size ? app(AppBannerService::class)->shapeWarning((int) $size[0], (int) $size[1]) : null;
    }

    private function resetForm(): void
    {
        $this->reset(['showForm', 'editingId', 'upload', 'mediaId', 'alt_text', 'link_type', 'link_value', 'productSearch', 'starts_at', 'ends_at', 'is_active']);
        $this->resetValidation();
    }
}; ?>

@php
    $tz = (string) config('app.display_timezone', 'Asia/Kolkata');
    $canManage = auth('admin')->user()?->can(\App\Support\AdminPermissions::PAGES_MANAGE);
    $input = 'block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 dark:border-zinc-700 dark:bg-zinc-950 dark:text-white';
    $label = 'block text-xs font-bold uppercase tracking-wider text-zinc-600 dark:text-zinc-400 mb-1.5';
@endphp

<div class="space-y-6">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h1 class="text-xl font-bold text-zinc-900 dark:text-white">App banners</h1>
            <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                The swipeable banners at the top of the customer app's home screen. Up to {{ \App\Content\Services\AppBannerService::MAX_ON_HOME }} live banners show, in this order.
                A banner linking to a product or category a store doesn't sell is hidden for that store's shoppers.
            </p>
        </div>
        @if ($canManage && ! $showForm)
            <button type="button" wire:click="create" class="btn-primary" data-test="add-banner">Add banner</button>
        @endif
    </div>

    @if (session('status'))
        <div class="rounded-lg border border-emerald-300 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 dark:border-emerald-900/60 dark:bg-emerald-950/30 dark:text-emerald-200">
            {{ session('status') }}
        </div>
    @endif

    @if ($showForm)
        <form wire:submit="save" class="space-y-4 rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900" data-test="banner-form">
            <h2 class="text-sm font-bold text-zinc-900 dark:text-white">{{ $editingId ? 'Edit banner' : 'New banner' }}</h2>

            <div class="grid gap-4 md:grid-cols-2">
                <div>
                    <label class="{{ $label }}" for="upload">Image</label>
                    <input id="upload" type="file" wire:model="upload" accept="image/png,image/jpeg,image/webp" class="block w-full text-sm text-zinc-700 dark:text-zinc-300" />
                    <p class="mt-1 text-xs text-zinc-500">PNG, JPG or WebP, up to 5 MB. Best at {{ \App\Content\Services\AppBannerService::RECOMMENDED_WIDTH }} x {{ \App\Content\Services\AppBannerService::RECOMMENDED_HEIGHT }} (wide 20:9).</p>
                    <div wire:loading wire:target="upload" class="mt-1 text-xs text-zinc-500">Uploading…</div>
                    @error('upload') <span class="mt-1 block text-xs text-red-600">{{ $message }}</span> @enderror
                    @if ($warning = $this->shapeWarning())
                        <p class="mt-1 text-xs font-medium text-amber-700 dark:text-amber-400" data-test="shape-warning">{{ $warning }}</p>
                    @endif
                    @if ($upload && $upload->isPreviewable())
                        <img src="{{ $upload->temporaryUrl() }}" alt="" class="mt-2 aspect-[20/9] w-full max-w-sm rounded-lg object-cover" />
                    @elseif ($mediaId && ($media = \App\Content\Models\ContentMedia::find($mediaId)))
                        <img src="{{ $media->url() }}" alt="" class="mt-2 aspect-[20/9] w-full max-w-sm rounded-lg object-cover" />
                    @endif
                </div>

                <div class="space-y-4">
                    <div>
                        <label class="{{ $label }}" for="alt_text">Short description</label>
                        <input id="alt_text" type="text" wire:model="alt_text" maxlength="160" placeholder="e.g. Diwali sweets, up to 30% off" class="{{ $input }}" />
                        @error('alt_text') <span class="mt-1 block text-xs text-red-600">{{ $message }}</span> @enderror
                    </div>

                    <div>
                        <label class="{{ $label }}" for="link_type">Opens</label>
                        <select id="link_type" wire:model.live="link_type" class="{{ $input }}">
                            @foreach (\App\Content\Enums\AppBannerLinkType::cases() as $type)
                                <option value="{{ $type->value }}">{{ $type->label() }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        @if ($link_type === 'category')
                            <label class="{{ $label }}" for="link_value">Category</label>
                            <select id="link_value" wire:model="link_value" class="{{ $input }}">
                                <option value="">Pick a category</option>
                                @foreach ($this->categoryOptions as $id => $name)
                                    <option value="{{ $id }}">{{ $name }}</option>
                                @endforeach
                            </select>
                        @elseif ($link_type === 'product')
                            <label class="{{ $label }}" for="productSearch">Product</label>
                            @if ($link_value !== '')
                                <p class="mb-1.5 text-sm font-medium text-zinc-900 dark:text-white">{{ $this->linkLabel() }}</p>
                            @endif
                            <input id="productSearch" type="search" wire:model.live.debounce.300ms="productSearch" placeholder="Type 2+ letters of the product name" class="{{ $input }}" />
                            @if ($this->productResults->isNotEmpty())
                                <ul class="mt-1 divide-y divide-zinc-100 rounded-lg border border-zinc-200 text-sm dark:divide-zinc-800 dark:border-zinc-700">
                                    @foreach ($this->productResults as $product)
                                        <li><button type="button" wire:click="pickProduct({{ $product->id }})" class="w-full px-3 py-2 text-left hover:bg-zinc-50 dark:hover:bg-zinc-800">{{ $product->title }}</button></li>
                                    @endforeach
                                </ul>
                            @endif
                        @elseif ($link_type === 'collection')
                            <label class="{{ $label }}" for="link_value">Collection</label>
                            <select id="link_value" wire:model="link_value" class="{{ $input }}">
                                <option value="">Pick a collection</option>
                                @foreach (\App\Content\Services\AppBannerService::COLLECTIONS as $key => $name)
                                    <option value="{{ $key }}">{{ $name }}</option>
                                @endforeach
                            </select>
                        @elseif ($link_type === 'search')
                            <label class="{{ $label }}" for="link_value">Search words</label>
                            <input id="link_value" type="text" wire:model="link_value" maxlength="60" placeholder="e.g. sweets" class="{{ $input }}" />
                        @else
                            <label class="{{ $label }}" for="link_value">Web link</label>
                            <input id="link_value" type="url" wire:model="link_value" placeholder="https://" class="{{ $input }}" />
                        @endif
                        @error('link_value') <span class="mt-1 block text-xs text-red-600">{{ $message }}</span> @enderror
                    </div>
                </div>
            </div>

            <div class="grid gap-4 sm:grid-cols-3">
                <div>
                    <label class="{{ $label }}" for="starts_at">Starts (IST, optional)</label>
                    <input id="starts_at" type="datetime-local" wire:model="starts_at" class="{{ $input }}" />
                    @error('starts_at') <span class="mt-1 block text-xs text-red-600">{{ $message }}</span> @enderror
                </div>
                <div>
                    <label class="{{ $label }}" for="ends_at">Ends (IST, optional)</label>
                    <input id="ends_at" type="datetime-local" wire:model="ends_at" class="{{ $input }}" />
                    @error('ends_at') <span class="mt-1 block text-xs text-red-600">{{ $message }}</span> @enderror
                </div>
                <label class="flex items-center gap-2 self-end pb-2 text-sm text-zinc-700 dark:text-zinc-300">
                    <input type="checkbox" wire:model="is_active" class="rounded border-zinc-300" /> Switched on
                </label>
            </div>

            <div class="flex justify-end gap-2 border-t border-zinc-200 pt-4 dark:border-zinc-800">
                <button type="button" wire:click="cancel" class="btn-secondary">Cancel</button>
                <button type="submit" class="btn-primary" wire:loading.attr="disabled">{{ $editingId ? 'Save banner' : 'Add banner' }}</button>
            </div>
        </form>
    @endif

    @if ($this->banners->isEmpty())
        <div class="rounded-xl border border-zinc-200 bg-white p-8 text-center text-sm text-zinc-500 dark:border-zinc-800 dark:bg-zinc-900 dark:text-zinc-400">
            No banners yet. The app home starts with the category grid until you add one.
        </div>
    @else
        <div class="space-y-3">
            @foreach ($this->banners as $banner)
                @php
                    $now = now();
                    [$statusText, $statusClass] = match (true) {
                        ! $banner->is_active => ['Off', 'bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300'],
                        $banner->ends_at !== null && $banner->ends_at->lessThanOrEqualTo($now) => ['Ended', 'bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300'],
                        $banner->starts_at !== null && $banner->starts_at->greaterThan($now) => ['Scheduled', 'bg-sky-100 text-sky-900 dark:bg-sky-950 dark:text-sky-200'],
                        default => ['Live', 'bg-emerald-100 text-emerald-900 dark:bg-emerald-950 dark:text-emerald-200'],
                    };
                @endphp
                <div wire:key="banner-{{ $banner->id }}" class="flex flex-wrap items-center gap-4 rounded-xl border border-zinc-200 bg-white p-3 text-sm dark:border-zinc-800 dark:bg-zinc-900" data-test="banner-row">
                    <img src="{{ $banner->media->url() }}" alt="{{ $banner->alt_text }}" class="aspect-[20/9] w-40 shrink-0 rounded-lg object-cover" />
                    <div class="min-w-0 flex-1 space-y-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="rounded-md px-2 py-0.5 text-xs font-semibold {{ $statusClass }}">{{ $statusText }}</span>
                            <span class="font-semibold text-zinc-900 dark:text-white">{{ $banner->alt_text }}</span>
                        </div>
                        <p class="text-xs text-zinc-600 dark:text-zinc-400">Opens {{ mb_strtolower($banner->link_type->label()) }}: {{ $this->linkLabel($banner) }}</p>
                        <p class="text-xs text-zinc-500">
                            {{ $banner->starts_at ? 'From '.$banner->starts_at->setTimezone($tz)->format('d M Y, g:i A') : 'From now' }}
                            · {{ $banner->ends_at ? 'until '.$banner->ends_at->setTimezone($tz)->format('d M Y, g:i A') : 'no end date' }}
                        </p>
                    </div>
                    @if ($canManage)
                        <div class="flex flex-wrap items-center gap-1.5">
                            <button type="button" wire:click="move({{ $banner->id }}, -1)" @disabled($loop->first) aria-label="Move up" class="btn-secondary px-2 disabled:opacity-30">↑</button>
                            <button type="button" wire:click="move({{ $banner->id }}, 1)" @disabled($loop->last) aria-label="Move down" class="btn-secondary px-2 disabled:opacity-30">↓</button>
                            <button type="button" wire:click="toggle({{ $banner->id }})" class="btn-secondary">{{ $banner->is_active ? 'Switch off' : 'Switch on' }}</button>
                            <button type="button" wire:click="edit({{ $banner->id }})" class="btn-secondary">Edit</button>
                            <button type="button" wire:click="delete({{ $banner->id }})" wire:confirm="Remove this banner from the app?" class="btn-secondary text-red-700 dark:text-red-400">Delete</button>
                        </div>
                    @endif
                </div>
            @endforeach
        </div>
    @endif
</div>
