{{-- Display only: the background runner does the work. Built from Filament's
     own components because the panel loads only Filament's precompiled CSS. --}}
<x-filament::callout
    :color="$retryingAt !== null ? 'danger' : 'primary'"
    :icon="$retryingAt !== null ? 'heroicon-o-exclamation-triangle' : 'heroicon-o-arrow-path'"
    :heading="$retryingAt !== null ? 'Paused: Wikimedia asked us to slow down' : 'Running in the background'"
>
    <x-slot name="description">
        {{ $waiting }} queries waiting &middot; runner last ran {{ $lastRan }}@if ($retryingAt !== null) &middot; retrying at {{ $retryingAt }}@endif
    </x-slot>
</x-filament::callout>
