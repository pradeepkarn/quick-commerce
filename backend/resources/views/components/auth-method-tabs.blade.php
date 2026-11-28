{{-- Switch between signing in by mobile number and by email; the page shows one form at a time ($tab in x-data) --}}
<div role="tablist" aria-label="{{ __('Sign-in method') }}" class="grid grid-cols-2 gap-1 rounded-lg bg-zinc-100 p-1 dark:bg-zinc-800">
    @foreach (['mobile' => __('Mobile number'), 'email' => __('Email')] as $value => $label)
        <button type="button" role="tab" data-test="tab-{{ $value }}"
                x-on:click="tab = '{{ $value }}'"
                x-bind:aria-selected="tab === '{{ $value }}'"
                x-bind:class="tab === '{{ $value }}' ? 'bg-white text-zinc-900 shadow-xs dark:bg-zinc-700 dark:text-white' : 'text-zinc-500 hover:text-zinc-800 dark:text-zinc-400 dark:hover:text-zinc-200'"
                class="rounded-md px-3 py-1.5 text-sm font-medium transition">
            {{ $label }}
        </button>
    @endforeach
</div>
