@props(['title', 'backRoute', 'headings', 'records', 'filtered'])
<header class="mb-6 flex flex-wrap items-start justify-between gap-4">
    <div><h1 class="text-2xl font-semibold tracking-tight">{{ $title }}</h1><p class="mt-2 text-sm text-muted">Review historical patient encounters. Dates and times use Asia/Manila (PHT).</p></div>
    <a href="{{ route($backRoute) }}" wire:navigate class="patient-button bg-white text-xs">Back to Workspace</a>
</header>
<section class="patient-card">
    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
        <div class="lg:col-span-2"><label for="history-search" class="patient-label">Search patient ID, name or family number</label><input id="history-search" type="search" wire:model.live.debounce.300ms="search" maxlength="255" class="patient-input w-full" placeholder="Search records..."></div>
        <div><label for="history-size" class="patient-label">Records per page</label><select id="history-size" wire:model.live="perPage" class="patient-input w-full">@foreach ([15, 25, 50] as $size)<option value="{{ $size }}">{{ $size }}</option>@endforeach</select></div>
        <div><label for="history-from" class="patient-label">Visit date from</label><input id="history-from" type="date" wire:model.live="from" class="patient-input w-full"></div>
        <div><label for="history-to" class="patient-label">Visit date through</label><input id="history-to" type="date" wire:model.live="to" class="patient-input w-full"></div>
        {{ $filters }}
    </div>
    @if ($errors->any())<div role="alert" class="mt-3 text-sm text-red-700">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
    <div class="mt-4 flex items-center gap-3"><button type="button" wire:click="clearFilters" class="patient-button text-xs">Clear filters</button><span wire:loading role="status" class="text-xs text-muted">Loading records...</span></div>
    <div class="mt-5 overflow-x-auto" wire:loading.class="opacity-50" tabindex="0" role="region" aria-label="{{ $title }} table">
        <table class="w-full min-w-[1300px] text-left text-xs">
            <caption class="sr-only">{{ $title }}: one row per visit, newest first</caption>
            <thead class="bg-blush"><tr>@foreach ($headings as $heading)<th scope="col" class="px-3 py-3">{{ $heading }}</th>@endforeach</tr></thead>
            <tbody class="divide-y divide-line">
                @if ($records->isEmpty())
                    <tr><td colspan="{{ count($headings) }}" class="p-8 text-center text-muted">{{ $filtered ? 'No records match the selected filters.' : 'No records have been recorded yet.' }}</td></tr>
                @else
                    {{ $slot }}
                @endif
            </tbody>
        </table>
    </div>
    <nav class="mt-4 flex flex-wrap items-center justify-between gap-3" aria-label="{{ $title }} pagination">
        <p class="text-xs text-muted">Showing {{ $records->firstItem() ?? 0 }}&ndash;{{ $records->lastItem() ?? 0 }} of {{ number_format($records->total()) }} records</p>
        <div class="flex items-center gap-2">
            <button type="button" wire:click="previousPage" wire:loading.attr="disabled" @disabled($records->onFirstPage()) class="patient-button text-xs disabled:cursor-not-allowed disabled:bg-[#f1f3f7]">Previous</button>
            <span aria-current="page" class="rounded-lg bg-brand-blue px-3 py-2 text-xs font-semibold">{{ $records->currentPage() }}</span>
            <button type="button" wire:click="nextPage" wire:loading.attr="disabled" @disabled(! $records->hasMorePages()) class="patient-button text-xs disabled:cursor-not-allowed disabled:bg-[#f1f3f7]">Next page</button>
        </div>
    </nav>
</section>
