@props(['active'])
<nav aria-label="Syndromic Surveillance" class="flex flex-wrap gap-2 rounded-2xl border border-line bg-white p-2">
    @foreach (['surveillance.index' => 'Overview', 'surveillance.alerts' => 'Surveillance Alerts', 'surveillance.definitions' => 'Syndrome Categories', 'surveillance.settings' => 'Detection Settings', 'surveillance.history' => 'Surveillance History'] as $name => $label)
        @if (($name !== 'surveillance.definitions' || auth()->user()->can('surveillance-approve')) && ($name !== 'surveillance.settings' || auth()->user()->can('surveillance-manage')))
            <a href="{{ route($name) }}" wire:navigate @if ($active === $name) aria-current="page" @endif @class(['inline-flex min-h-11 items-center justify-center rounded-xl px-6 py-3 text-sm font-medium transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-pink-400', 'bg-[#fff2f7] text-[#a33864]' => $active === $name, 'text-muted hover:bg-blush' => $active !== $name])>{{ $label }}</a>
        @endif
    @endforeach
</nav>
