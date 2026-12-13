{{--
    The plain-text part of every email, for a mail program that shows no
    HTML: the same head and foot as the HTML part
    (../html/message.blade.php), in words alone.
--}}
@php($dress = \App\Notifications\MailDress::class)
<x-mail::layout>
    {{-- Header --}}
    <x-slot:header>
        <x-mail::header :url="$dress::siteUrl()">
            {{ $dress::name() }}
        </x-mail::header>
    </x-slot:header>

    {{-- Body --}}
    {{ $slot }}

    {{-- Subcopy --}}
    @isset($subcopy)
        <x-slot:subcopy>
            <x-mail::subcopy>
                {{ $subcopy }}
            </x-mail::subcopy>
        </x-slot:subcopy>
    @endisset

    {{-- Footer --}}
    <x-slot:footer>
        {{-- At the margin: in plain text an indent is part of the words. --}}
        <x-mail::footer>
{{ $dress::name() }}
{{ $dress::siteAddress() }}@if ($dress::contact() !== null) · {{ $dress::contact() }}@endif

        </x-mail::footer>
    </x-slot:footer>
</x-mail::layout>
