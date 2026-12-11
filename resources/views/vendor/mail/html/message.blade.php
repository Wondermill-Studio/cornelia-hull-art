{{--
    The frame of every email the site sends: her name at the head, the
    words, and at the foot her name again with the site's address and,
    when the site has one, its contact address. Laravel's own frame with
    its "© … All rights reserved." taken out. The colours are in
    themes/studio.blade.php (App\Notifications\MailDress).
--}}
@php($dress = \App\Notifications\MailDress::class)
@php($say = \App\Notifications\MailText::class)
<x-mail::layout>
{{-- Header --}}
<x-slot:header>
<x-mail::header :url="$dress::siteUrl()">
{{ $dress::name() }}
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

{{-- Footer: every value is escaped for HTML and for Markdown (MailText). --}}
<x-slot:footer>
<x-mail::footer>
{!! $say::escape($dress::name()) !!}<br>
<a href="{{ $dress::siteUrl() }}">{!! $say::escape($dress::siteAddress()) !!}</a>@if ($dress::contact() !== null) · <a href="mailto:{{ $dress::contact() }}">{!! $say::escape($dress::contact()) !!}</a>@endif

</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
