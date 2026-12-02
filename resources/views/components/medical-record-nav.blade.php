@props(['active' => 'individual'])
<nav aria-label="Medical record views" class="relative mb-6 flex flex-wrap gap-2 border-b border-line pb-4 text-sm">
    <a href="{{ route('medical-records.index') }}" wire:navigate.hover @if ($active === 'individual') aria-current="page" @endif @class(['patient-button', 'bg-brand-blue' => $active === 'individual', 'bg-white' => $active !== 'individual'])>Individual medical records</a>
    <a href="{{ route('medical-records.families.index') }}" wire:navigate.hover @if ($active === 'family') aria-current="page" @endif @class(['patient-button', 'bg-brand-blue' => $active === 'family', 'bg-white' => $active !== 'family'])>Family medical records</a>
</nav>
