<?php

use App\Content\Models\ContentMedia;
use App\Content\Models\PersonalisedPageSetting;
use App\Content\Services\MediaUploadService;
use App\Services\AdminActivityLogger;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Admin → Pages → Personalised lamps page: which lamps lead the page and the picture in each slot
 * (from the page builder's media library; an empty slot shows a lamp photo on its own).
 */
new #[Layout('layouts.admin')] #[Title('Personalised lamps page')] class extends Component {
    use WithFileUploads;

    public string $focus = 'baby';

    /** The slot the media picker is open for, or null when it is closed. */
    public ?string $pickingSlot = null;

    public mixed $upload = null;

    public string $altText = '';

    public function mount(): void
    {
        $this->authorize(AdminPermissions::PAGES_MANAGE);
        $this->focus = PersonalisedPageSetting::current()->focus;
    }

    public function updatedFocus(): void
    {
        $this->authorize(AdminPermissions::PAGES_MANAGE);
        if (! array_key_exists($this->focus, PersonalisedPageSetting::FOCUSES)) {
            $this->focus = 'baby';
        }
        $this->save(['focus' => $this->focus]);
        session()->flash('status', 'Saved: '.PersonalisedPageSetting::FOCUSES[$this->focus].'.');
    }

    public function openPicker(string $slot): void
    {
        $this->authorize(AdminPermissions::PAGES_MANAGE);
        abort_unless(array_key_exists($slot, PersonalisedPageSetting::SLOTS), 404);
        $this->pickingSlot = $slot;
        $this->upload = null;
        $this->altText = '';
        $this->resetErrorBag();
    }

    public function closePicker(): void
    {
        $this->pickingSlot = null;
    }

    public function choose(int $mediaId): void
    {
        $this->authorize(AdminPermissions::PAGES_MANAGE);
        if ($this->pickingSlot === null || ! ContentMedia::whereKey($mediaId)->exists()) {
            return;
        }

        $this->setSlot($this->pickingSlot, $mediaId);
        $this->pickingSlot = null;
    }

    public function uploadAndChoose(MediaUploadService $uploads): void
    {
        $this->authorize(AdminPermissions::PAGES_MANAGE);
        $this->validate([
            'upload' => ['required', 'image', 'mimes:png,jpg,jpeg,webp', 'max:5120'],
            'altText' => ['required', 'string', 'max:255'],
        ], [
            'altText.required' => 'Describe the picture in a few words (for Google and screen readers).',
        ]);

        $media = $uploads->upload($this->upload, $this->altText);
        $this->upload = null;
        $this->altText = '';
        $this->choose($media->id);
    }

    public function useAutomatic(string $slot): void
    {
        $this->authorize(AdminPermissions::PAGES_MANAGE);
        $this->setSlot($slot, null);
    }

    protected function setSlot(string $slot, ?int $mediaId): void
    {
        abort_unless(array_key_exists($slot, PersonalisedPageSetting::SLOTS), 404);
        $images = PersonalisedPageSetting::current()->images ?? [];
        if ($mediaId === null) {
            unset($images[$slot]);
        } else {
            $images[$slot] = $mediaId;
        }
        $this->save(['images' => $images]);

        AdminActivityLogger::log('content.personalised_page_picture', null, ['slot' => $slot, 'media_id' => $mediaId], Auth::guard('admin')->user());
        session()->flash('status', PersonalisedPageSetting::SLOTS[$slot].': '.($mediaId ? 'picture saved.' : 'back to a lamp photo picked automatically.'));
    }

    /**
     * @param  array<string, mixed>  $values
     */
    protected function save(array $values): void
    {
        $setting = PersonalisedPageSetting::query()->first() ?? new PersonalisedPageSetting(['focus' => 'baby', 'images' => []]);
        $setting->fill($values)->save();
        unset($this->chosen);
    }

    /**
     * @return \Illuminate\Support\Collection<string, ContentMedia>
     */
    #[Computed]
    public function chosen(): \Illuminate\Support\Collection
    {
        return PersonalisedPageSetting::current()->media();
    }

    /**
     * @return \Illuminate\Support\Collection<int, ContentMedia>
     */
    #[Computed]
    public function library(): \Illuminate\Support\Collection
    {
        return ContentMedia::query()->latest('id')->limit(60)->get();
    }
}; ?>

<div class="space-y-6">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <a href="{{ route('admin.pages.index') }}" wire:navigate class="text-xs font-semibold text-zinc-500 hover:text-zinc-800 dark:hover:text-zinc-200">← Pages</a>
            <h2 class="mt-1 text-2xl font-bold tracking-tight text-zinc-900 dark:text-white">Personalised lamps page</h2>
            <p class="text-sm text-zinc-500 dark:text-zinc-400">Choose the pictures on the story page. A slot without a picture shows a lamp photo from the shop.</p>
        </div>
        <a href="{{ route('personalised-lamps') }}" target="_blank" rel="noopener" class="rounded-lg border border-zinc-300 bg-white px-3 py-1.5 text-xs font-semibold text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-200">View the page ↗</a>
    </div>

    @if (session('status'))
        <p class="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-800 dark:border-emerald-900/50 dark:bg-emerald-950/30 dark:text-emerald-300" data-test="status">{{ session('status') }}</p>
    @endif

    <section class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900">
        <h3 class="text-sm font-bold text-zinc-900 dark:text-white">Which lamps lead the page</h3>
        <p class="mt-1 text-xs text-zinc-500">Decides the order of the lamps on the page and which lamp photos fill the slots below.</p>
        <div class="mt-3 flex flex-wrap gap-3">
            @foreach (PersonalisedPageSetting::FOCUSES as $value => $label)
                <label class="flex cursor-pointer items-center gap-2 rounded-lg border px-3 py-2 text-sm {{ $focus === $value ? 'border-amber-400 bg-amber-50 font-semibold dark:bg-amber-950/30' : 'border-zinc-200 dark:border-zinc-700' }}">
                    <input type="radio" wire:model.live="focus" value="{{ $value }}" class="text-amber-600" /> {{ $label }}
                </label>
            @endforeach
        </div>
    </section>

    <section class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
        @foreach (PersonalisedPageSetting::SLOTS as $slot => $label)
            @php($media = $this->chosen->get($slot))
            <div class="overflow-hidden rounded-xl border border-zinc-200 bg-white dark:border-zinc-800 dark:bg-zinc-900" wire:key="slot-{{ $slot }}" data-test="slot-{{ $slot }}">
                <div class="aspect-video bg-zinc-100 dark:bg-zinc-800">
                    @if ($media)
                        <img src="{{ $media->webpUrl() ?? $media->url() }}" alt="{{ $media->alt_text }}" class="h-full w-full object-cover" loading="lazy" />
                    @else
                        <div class="flex h-full items-center justify-center p-4 text-center text-xs text-zinc-500">A lamp photo is picked automatically</div>
                    @endif
                </div>
                <div class="space-y-2 p-3">
                    <p class="text-sm font-semibold text-zinc-900 dark:text-white">{{ $label }}</p>
                    @if ($media) <p class="truncate text-xs text-zinc-500">{{ $media->alt_text }}</p> @endif
                    <div class="flex gap-2">
                        <button type="button" wire:click="openPicker('{{ $slot }}')" class="rounded-lg bg-zinc-900 px-3 py-1.5 text-xs font-semibold text-white hover:bg-zinc-700 dark:bg-white dark:text-zinc-900">{{ $media ? 'Change picture' : 'Choose picture' }}</button>
                        @if ($media)
                            <button type="button" wire:click="useAutomatic('{{ $slot }}')" class="rounded-lg border border-zinc-300 px-3 py-1.5 text-xs font-semibold text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-200">Use a lamp photo</button>
                        @endif
                    </div>
                </div>
            </div>
        @endforeach
    </section>

    @if ($pickingSlot)
        <div class="fixed inset-0 z-50 flex items-end justify-center bg-black/50 p-0 sm:items-center sm:p-6" wire:keydown.escape.window="closePicker" data-test="picker">
            <div class="flex max-h-[90vh] w-full max-w-3xl flex-col rounded-t-2xl bg-white shadow-xl sm:rounded-2xl dark:bg-zinc-900" @click.outside="$wire.closePicker()">
                <div class="flex items-center justify-between border-b border-zinc-200 px-4 py-3 dark:border-zinc-800">
                    <p class="text-sm font-bold text-zinc-900 dark:text-white">{{ PersonalisedPageSetting::SLOTS[$pickingSlot] }}</p>
                    <button type="button" wire:click="closePicker" class="rounded-full p-1.5 hover:bg-zinc-100 dark:hover:bg-zinc-800" aria-label="Close">✕</button>
                </div>
                <div class="min-h-0 flex-1 space-y-4 overflow-y-auto p-4">
                    <form wire:submit="uploadAndChoose" class="space-y-2 rounded-xl border border-dashed border-zinc-300 p-3 dark:border-zinc-700">
                        <p class="text-xs font-semibold text-zinc-700 dark:text-zinc-300">Upload a new picture (PNG, JPG or WebP, up to 5 MB)</p>
                        <input type="file" wire:model="upload" accept="image/png,image/jpeg,image/webp" class="block w-full text-xs" />
                        @error('upload') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                        <input type="text" wire:model="altText" placeholder="What the picture shows, e.g. Baby photo lamp glowing on a bedside table" class="w-full rounded-lg border border-zinc-300 px-3 py-1.5 text-sm dark:border-zinc-700 dark:bg-zinc-800" />
                        @error('altText') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                        <button type="submit" class="rounded-lg bg-amber-500 px-3 py-1.5 text-xs font-bold text-zinc-950 hover:bg-amber-400" wire:loading.attr="disabled">Upload and use</button>
                    </form>

                    <p class="text-xs font-semibold text-zinc-700 dark:text-zinc-300">Or choose from the media library</p>
                    <div class="grid grid-cols-3 gap-2 sm:grid-cols-5">
                        @forelse ($this->library as $item)
                            <button type="button" wire:click="choose({{ $item->id }})" wire:key="m-{{ $item->id }}" title="{{ $item->alt_text }}" data-test="library-item"
                                    class="aspect-square overflow-hidden rounded-lg border border-zinc-200 hover:ring-2 hover:ring-amber-500 dark:border-zinc-700">
                                <img src="{{ $item->webpUrl() ?? $item->url() }}" alt="{{ $item->alt_text }}" class="h-full w-full object-cover" loading="lazy" />
                            </button>
                        @empty
                            <p class="col-span-full text-xs text-zinc-500">No pictures yet. Upload one above.</p>
                        @endforelse
                    </div>
                </div>
            </div>
        </div>
    @endif
</div>
