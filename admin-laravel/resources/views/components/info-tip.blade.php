{{-- The explanation behind a setting, one hover, focus or tap away. Goes after a label, never inside one, so a click on it does not toggle what the label names. --}}
@props(['text', 'label' => 'More about this'])
<button type="button" class="info-tip btn btn-link p-0 align-baseline" tabindex="0"
        data-bs-toggle="popover" data-bs-trigger="hover focus" data-bs-placement="auto"
        data-bs-content="{{ $text }}" aria-label="{{ $label }}"><i class="bi bi-info-circle" aria-hidden="true"></i></button>
