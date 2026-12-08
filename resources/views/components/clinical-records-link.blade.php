@props(['route', 'label'])
<a href="{{ route($route) }}" wire:navigate class="patient-button inline-flex items-center gap-2 bg-white text-xs">
    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5H6a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-3M9 5V3h6v2M9 5h6M8 11h8M8 15h8M8 19h5" /></svg>
    {{ $label }}
</a>
