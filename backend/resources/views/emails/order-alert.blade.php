{{-- The owner's order alert (docs/prompts/order-alerts.md, R3) --}}
<x-email.layout :title="$headline" :preheader="$rows['Order'] ?? ''" audience="admin">
    <h1>{{ $headline }}</h1>

    @if ($note)
        <x-email.panel tone="warning">{{ $note }}</x-email.panel>
    @endif

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin: 8px 0 16px;">
        @foreach ($rows as $label => $value)
            <tr>
                <td valign="top" style="padding: 4px 12px 4px 0; font-size: 13px; color: {{ \App\Support\EmailTheme::MUTED }}; white-space: nowrap;">{{ $label }}</td>
                <td valign="top" style="padding: 4px 0; font-size: 14px; color: {{ \App\Support\EmailTheme::TEXT }}; font-weight: 600;">{{ $value }}</td>
            </tr>
        @endforeach
    </table>

    <x-email.button :href="$adminUrl">Open the order in admin</x-email.button>

    <x-email.note>You get these alerts because this address is set in Admin → Settings → Email → Order alerts.</x-email.note>
</x-email.layout>
