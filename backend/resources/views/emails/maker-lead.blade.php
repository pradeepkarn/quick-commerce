{{-- A maker signed up (docs/prompts/artisan-makers.md, A1) --}}
<x-email.layout title="New maker sign-up" :preheader="$details['Name'] ?? ''" audience="admin">
    <h1>New maker sign-up</h1>
    <p>A maker agreed to be contacted and to have a supplier account made for them. Call them, check their work, then mark them active in admin.</p>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin: 8px 0 16px;">
        @foreach ($details as $label => $value)
            <tr>
                <td valign="top" style="padding: 4px 12px 4px 0; font-size: 13px; color: {{ \App\Support\EmailTheme::MUTED }}; white-space: nowrap;">{{ $label }}</td>
                <td valign="top" style="padding: 4px 0; font-size: 14px; color: {{ \App\Support\EmailTheme::TEXT }}; font-weight: 600;">{{ $value }}</td>
            </tr>
        @endforeach
    </table>

    <x-email.button :href="$adminUrl">Open the maker in admin</x-email.button>

    <x-email.note>You get these because "Makers" is ticked in Admin → Settings → Email → Order alerts.</x-email.note>
</x-email.layout>
