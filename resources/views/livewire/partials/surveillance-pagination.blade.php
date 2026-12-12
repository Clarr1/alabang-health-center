<nav class="mt-4 flex flex-wrap items-center justify-between gap-3" aria-label="Surveillance history pagination">
    <p class="text-xs text-muted">Showing {{ $paginator->firstItem() ?? 0 }}&ndash;{{ $paginator->lastItem() ?? 0 }} of {{ number_format($paginator->total()) }} results</p>
    <div class="flex flex-wrap items-center gap-2">
        <button type="button" wire:click="previousPage('{{ $paginator->getPageName() }}')" wire:loading.attr="disabled" @disabled($paginator->onFirstPage()) class="patient-button px-3 py-2 text-xs disabled:cursor-not-allowed disabled:bg-[#f1f3f7]">Previous</button>
        @foreach ($paginator->getUrlRange(max(1, $paginator->currentPage() - 1), min($paginator->lastPage(), $paginator->currentPage() + 1)) as $page => $url)
            <button type="button" wire:key="{{ $paginator->getPageName() }}-page-{{ $page }}" wire:click="gotoPage({{ $page }}, '{{ $paginator->getPageName() }}')" wire:loading.attr="disabled" aria-label="Go to page {{ $page }}"
                    @if ($page === $paginator->currentPage()) aria-current="page" @endif
                    @class(['patient-button px-3 py-2 text-xs', 'border-brand-blue bg-brand-blue' => $page === $paginator->currentPage()])>{{ $page }}</button>
        @endforeach
        <button type="button" wire:click="nextPage('{{ $paginator->getPageName() }}')" wire:loading.attr="disabled" @disabled(! $paginator->hasMorePages()) class="patient-button px-3 py-2 text-xs disabled:cursor-not-allowed disabled:bg-[#f1f3f7]">Next</button>
    </div>
</nav>
