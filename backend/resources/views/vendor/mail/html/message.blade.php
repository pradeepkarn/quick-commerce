{{-- Laravel's own emails (verify email, password reset): the Khilauna logo, colours and footer, like every other email --}}
<x-mail::layout>
{{-- Header --}}
<x-slot:header>
<x-mail::header :url="url('/')">
<x-brand.logo area="email" isEmail="true" />
</x-mail::header>
</x-slot:header>

{{-- Body --}}
{!! $slot !!}

{{-- Subcopy --}}
@isset($subcopy)
<x-slot:subcopy>
<x-mail::subcopy>
{!! $subcopy !!}
</x-mail::subcopy>
</x-slot:subcopy>
@endisset

{{-- Footer --}}
<x-slot:footer>
<x-mail::footer>
[{{ parse_url(url('/'), PHP_URL_HOST) }}]({{ url('/') }}) · [Help & support]({{ route('support.index') }})<br>
© {{ date('Y') }} {{ brand_name() }}. Toys, baby gifts and personalised lamps.
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
