{{-- What a tool or skill does, under its name. A long one shows its start and
     opens to the whole text, so an editor can read what they are ticking.
     Kept outside the checkbox's label: opening it must not tick anything. --}}
@php($short = \Illuminate\Support\Str::limit($text, 80))
@if($short === $text)
    <div class="item-about">{{ $text }}</div>
@else
    <details class="item-about">
        <summary><span class="item-about-short">{{ $short }}</span> <span class="item-about-toggle"></span></summary>
        <div class="item-about-full">{{ $text }}</div>
    </details>
@endif
