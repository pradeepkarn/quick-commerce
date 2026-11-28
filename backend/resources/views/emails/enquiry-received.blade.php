<x-email.layout :title="'New bulk enquiry '.$enquiry->reference" :preheader="$enquiry->quantity.' pieces'.($enquiry->company_name ? ' for '.$enquiry->company_name : '')" audience="admin">
    <h1>New bulk enquiry {{ $enquiry->reference }}</h1>
    <p>
        <strong>{{ $enquiry->quantity }} pieces</strong>
        {{ $enquiry->company_name ? 'for '.$enquiry->company_name : '' }}
        ({{ \App\Enquiries\Models\Enquiry::OCCASIONS[$enquiry->occasion] ?? $enquiry->occasion }}){{ $enquiry->needed_by ? ', needed by '.$enquiry->needed_by->format('j M Y') : '' }}.
    </p>
    <x-email.button :href="$url">Open the enquiry</x-email.button>
    <x-email.note>Reply to the customer in the enquiry's support case.</x-email.note>
</x-email.layout>
