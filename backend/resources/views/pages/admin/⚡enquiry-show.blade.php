<?php

use App\Enquiries\Enums\EnquiryStatus;
use App\Enquiries\Models\Enquiry;
use App\Enquiries\Services\EnquiryService;
use App\Services\AdminActivityLogger;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One bulk or corporate enquiry: the full sheet (printable), its files, its support case and its status.
 */
new #[Layout('layouts.admin')] #[Title('Bulk & corporate enquiry')] class extends Component {
    #[Locked]
    public int $enquiryId;

    public function mount(Enquiry $enquiry): void
    {
        $this->enquiryId = $enquiry->id;
    }

    public function setStatus(string $status, EnquiryService $enquiries): void
    {
        $this->authorize(AdminPermissions::SUPPORT_REPLY);
        $new = EnquiryStatus::tryFrom($status);
        abort_if($new === null, 422);
        $enquiry = Enquiry::findOrFail($this->enquiryId);
        $enquiries->setStatus($enquiry, $new);

        AdminActivityLogger::log('enquiry.status_changed', null, ['enquiry' => $enquiry->reference, 'status' => $new->value], Auth::guard('admin')->user());
        session()->flash('status', 'Status: '.$new->label().'.');
        unset($this->enquiry);
    }

    #[Computed]
    public function enquiry(): Enquiry
    {
        return Enquiry::with('user')->findOrFail($this->enquiryId);
    }
}; ?>

@php
    $enquiry = $this->enquiry;
@endphp
<div class="space-y-6" data-test="enquiry-sheet">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between print:hidden">
        <div>
            <a href="{{ route('admin.enquiries.index') }}" wire:navigate class="text-xs font-semibold text-zinc-500 hover:text-zinc-800 dark:hover:text-zinc-200">← Enquiries</a>
            <h2 class="mt-1 text-2xl font-bold tracking-tight text-zinc-900 dark:text-white">{{ $enquiry->reference }}</h2>
            <p class="text-sm text-zinc-500">Received @datetime($enquiry->created_at) from {{ $enquiry->user?->name }}</p>
        </div>
        <div class="flex flex-wrap gap-2">
            @if ($enquiry->ticket_number)
                <a href="{{ route('admin.support.show', $enquiry->ticket_number) }}" wire:navigate class="rounded-lg bg-zinc-900 px-3 py-1.5 text-xs font-semibold text-white hover:bg-zinc-700 dark:bg-white dark:text-zinc-900" data-test="ticket-link">Open the conversation ({{ $enquiry->ticket_number }})</a>
            @endif
            <button type="button" onclick="window.print()" class="rounded-lg border border-zinc-300 px-3 py-1.5 text-xs font-semibold text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-200">Print</button>
        </div>
    </div>

    @if (session('status'))
        <p class="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-800 print:hidden">{{ session('status') }}</p>
    @endif

    @can('support.reply')
        <div class="flex flex-wrap items-center gap-2 text-xs print:hidden">
            <span class="text-zinc-500">Status:</span>
            @foreach (EnquiryStatus::cases() as $s)
                <button type="button" wire:click="setStatus('{{ $s->value }}')" data-test="status-{{ $s->value }}"
                        class="rounded-lg px-3 py-1.5 font-semibold {{ $enquiry->status === $s ? 'bg-amber-500 text-zinc-950' : 'border border-zinc-300 text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-200' }}">{{ $s->label() }}</button>
            @endforeach
        </div>
    @endcan

    <dl class="grid gap-x-8 gap-y-4 rounded-xl border border-zinc-200 bg-white p-5 text-sm sm:grid-cols-2 dark:border-zinc-800 dark:bg-zinc-900">
        @php
            $rows = [
                'For' => Enquiry::KINDS[$enquiry->kind] ?? $enquiry->kind,
                'Company' => $enquiry->company_name,
                'GSTIN' => $enquiry->gstin,
                'Purchase order number needed' => $enquiry->isCompany() ? ($enquiry->needs_po ? 'Yes' : 'No') : null,
                'Occasion' => Enquiry::OCCASIONS[$enquiry->occasion] ?? $enquiry->occasion,
                'Pieces' => number_format($enquiry->quantity),
                'Personalisation' => Enquiry::PERSONALISATION[$enquiry->personalisation] ?? $enquiry->personalisation,
                'Needed by' => $enquiry->needed_by?->format('j M Y') ?? 'No fixed date',
                'Delivery' => (Enquiry::DELIVERY[$enquiry->delivery] ?? $enquiry->delivery).($enquiry->delivery_count ? ' ('.$enquiry->delivery_count.' addresses)' : ''),
                'Cities' => $enquiry->delivery_cities,
                'Budget per piece' => $enquiry->budget_per_piece ? '₹'.number_format($enquiry->budget_per_piece) : null,
                'Packaging' => Enquiry::PACKAGING[$enquiry->packaging] ?? $enquiry->packaging,
                'Customer' => $enquiry->user?->name.($enquiry->user?->phone ? ' · +91 '.$enquiry->user->phone : '').($enquiry->user?->email ? ' · '.$enquiry->user->email : ''),
            ];
        @endphp
        @foreach ($rows as $label => $value)
            @if ($value !== null && $value !== '')
                <div><dt class="text-[11px] font-bold uppercase tracking-wider text-zinc-500">{{ $label }}</dt><dd class="mt-0.5 text-zinc-900 dark:text-white">{{ $value }}</dd></div>
            @endif
        @endforeach
        <div class="sm:col-span-2">
            <dt class="text-[11px] font-bold uppercase tracking-wider text-zinc-500">Designs</dt>
            <dd class="mt-0.5 text-zinc-900 dark:text-white">
                @forelse ($enquiry->products ?? [] as $p)
                    <span class="block">• {{ $p['title'] }} <span class="text-xs text-zinc-500">(product {{ $p['product_id'] }})</span></span>
                @empty
                    <span class="text-zinc-500">None picked from the shop</span>
                @endforelse
                @if ($enquiry->custom_design) <span class="mt-1 block">Described: {{ $enquiry->custom_design }}</span> @endif
            </dd>
        </div>
        @if ($enquiry->notes)
            <div class="sm:col-span-2"><dt class="text-[11px] font-bold uppercase tracking-wider text-zinc-500">Notes</dt><dd class="mt-0.5 whitespace-pre-line text-zinc-900 dark:text-white">{{ $enquiry->notes }}</dd></div>
        @endif
        <div class="sm:col-span-2">
            <dt class="text-[11px] font-bold uppercase tracking-wider text-zinc-500">Files</dt>
            <p class="mt-0.5 text-[11px] text-zinc-500">Files come from the customer. They always download (never open in the browser); open names lists in a spreadsheet with care.</p>
            <dd class="mt-1 space-y-1">
                @forelse ($enquiry->files ?? [] as $i => $file)
                    <a href="{{ route('admin.enquiries.file', [$enquiry, $i]) }}" class="block text-emerald-700 hover:underline dark:text-emerald-400" data-test="enquiry-file">
                        {{ ['logo' => 'Logo', 'names' => 'Names list', 'reference' => 'Reference picture'][$file['kind']] ?? 'File' }}: {{ $file['name'] }}
                        <span class="text-xs text-zinc-500">({{ number_format($file['size'] / 1024) }} KB, download)</span>
                    </a>
                @empty
                    <span class="text-zinc-500">No files</span>
                @endforelse
            </dd>
        </div>
    </dl>
</div>
