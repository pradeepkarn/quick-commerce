{{-- A maker alert for the owner (docs/prompts/artisan-makers.md, A3) --}}
<x-email.layout :title="$headline" :preheader="$headline" audience="admin">
    <h1>{{ $headline }}</h1>

    @if ($note)
        <x-email.panel>{{ $note }}</x-email.panel>
    @endif

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin: 8px 0 16px;">
        @foreach ($rows as $label => $value)
            <tr>
                <td valign="top" style="padding: 4px 12px 4px 0; font-size: 13px; color: {{ \App\Support\EmailTheme::MUTED }}; white-space: nowrap;">{{ $label }}</td>
                <td valign="top" style="padding: 4px 0; font-size: 14px; color: {{ \App\Support\EmailTheme::TEXT }}; font-weight: 600;">{{ $value }}</td>
            </tr>
        @endforeach
    </table>

    <x-email.button :href="$adminUrl">Open in admin</x-email.button>

    <x-email.note>You get these because "Makers" is ticked in Admin → Settings → Email → Order alerts.</x-email.note>
</x-email.layout>
