<main wire:poll.2s.keep-alive
    x-data="{ fullscreen: false, fullscreenError: '',
        async toggleFullscreen() {
            this.fullscreenError = '';
            try {
                if (document.fullscreenElement) {
                    await document.exitFullscreen();
                } else {
                    await document.documentElement.requestFullscreen();
                }
            } catch (error) {
                this.fullscreenError = 'Fullscreen is unavailable. Use your browser fullscreen option.';
            }
        }
    }"
    x-on:fullscreenchange.document="fullscreen = !!document.fullscreenElement"
    class="flex min-h-screen flex-col bg-blush text-ink">
    <header class="flex flex-wrap items-center justify-between gap-3 border-b border-line bg-white px-4 py-3 sm:px-6 lg:px-8">
        <div class="flex min-w-0 items-center gap-3">
            <img src="{{ asset('images/barangay-alabang.png') }}" alt="" aria-hidden="true" class="h-9 w-9 shrink-0 rounded-full">
            <div><h1 class="text-sm font-semibold sm:text-base">Alabang Health Center</h1><p class="mt-0.5 text-[10px] text-muted sm:text-xs">{{ $displayDate }} &middot; Asia/Manila</p></div>
        </div>
        <button type="button" x-on:click="toggleFullscreen()" x-bind:aria-pressed="fullscreen" class="patient-button bg-white px-3 py-2 text-xs">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M8 3H3v5m13-5h5v5M3 16v5h5m13-5v5h-5"/></svg>
            <span x-text="fullscreen ? 'Exit Fullscreen' : 'Fullscreen'">Fullscreen</span>
        </button>
    </header>
    <p x-cloak x-show="fullscreenError" x-text="fullscreenError" role="alert" class="px-4 py-3 text-sm text-red-700 sm:px-6"></p>

    <div class="grid flex-1 content-start items-start gap-3 px-4 py-5 sm:gap-4 sm:px-6 lg:px-8 md:grid-cols-[minmax(0,1.65fr)_minmax(0,1fr)]">
        <h2 id="now-serving-heading" class="text-lg font-semibold tracking-tight sm:text-xl">Now Serving</h2>
        <h2 id="up-next-heading" class="sr-only text-lg font-semibold tracking-tight md:not-sr-only md:text-xl">Up Next</h2>
        @foreach ($stages as $key => $stage)
            <section wire:key="display-stage-{{ $key }}" aria-labelledby="stage-{{ $key }}" class="flex min-w-0 flex-col rounded-xl border border-line bg-white p-4 sm:p-5">
                <div class="mb-4 flex items-center gap-3">
                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-[#fff2f7] text-[#a33864]">
                        <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            @if ($key === 'vital-signs')<path d="M2 12h5l3-8 4 16 3-8h5"/>@else<path d="M6 3v5a5 5 0 0 0 10 0V3M4 3h4m6 0h4M11 13v3a4 4 0 0 0 8 0v-3"/><circle cx="19" cy="11" r="2"/>@endif
                        </svg>
                    </span>
                    <div><p class="text-[10px] font-medium uppercase tracking-widest text-muted">Proceed to</p><h3 id="stage-{{ $key }}" class="mt-0.5 text-sm font-semibold sm:text-base">{{ $stage['name'] }}</h3></div>
                </div>
                <div aria-live="polite" aria-atomic="true" class="grid content-start gap-2 lg:grid-cols-2">
                    @forelse ($stage['serving'] as $entry)
                        <div wire:key="serving-{{ $displayDay }}-{{ $key }}-{{ $entry['number'] }}"
                            @class(['flex min-h-16 min-w-0 flex-wrap items-center justify-between gap-x-3 gap-y-1 rounded-lg border px-3 py-2', 'border-[#f4a5c4] bg-[#fff2f7]' => $entry['highlighted'], 'border-transparent bg-[#f6f7fa]' => ! $entry['highlighted']])>
                            <p @class(['break-all text-3xl font-semibold tracking-tight tabular-nums', 'text-[#a33864]' => $entry['highlighted'], 'text-ink' => ! $entry['highlighted']])>{{ str_pad((string) $entry['number'], 3, '0', STR_PAD_LEFT) }}</p>
                            <div class="min-w-0"><p class="text-[10px] text-muted">{{ $entry['highlighted'] ? 'Proceed now' : 'Now serving' }}</p><p class="mt-1 flex items-center gap-2 text-xs font-semibold">{{ $stage['name'] }}<svg class="h-4 w-4 shrink-0 text-[#a33864]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="M4 12h16m-6-6 6 6-6 6"/></svg></p></div>
                        </div>
                    @empty
                        <div class="flex min-h-16 items-center gap-4 rounded-lg bg-[#f6f7fa] px-3 py-3 lg:col-span-2"><span class="text-4xl font-medium text-muted" aria-hidden="true">&mdash;</span><p class="text-xs leading-relaxed text-muted sm:text-sm">Nobody is being served here right now.</p></div>
                    @endforelse
                </div>
            </section>
            <section wire:key="up-next-stage-{{ $key }}" aria-labelledby="waiting-{{ $key }}" class="flex min-w-0 flex-col rounded-xl border border-line bg-white p-4 sm:p-5">
                <h3 id="waiting-{{ $key }}" class="mb-4 text-sm font-semibold sm:text-base"><span class="text-muted md:sr-only">Up Next &middot; </span>{{ $stage['name'] }}</h3>
                <div aria-live="polite" aria-atomic="true" class="grid content-start gap-2 [grid-template-columns:repeat(auto-fit,minmax(min(100%,5rem),1fr))]">
                    @forelse ($stage['waiting'] as $number)
                        <p wire:key="waiting-{{ $displayDay }}-{{ $key }}-{{ $number }}" class="flex min-h-14 min-w-0 items-center justify-center rounded-lg bg-[#fff2f7] px-2 py-2 text-center text-3xl font-semibold tracking-tight tabular-nums text-[#a33864]"><span class="break-all">{{ str_pad((string) $number, 3, '0', STR_PAD_LEFT) }}</span></p>
                    @empty
                        <p class="flex min-h-16 items-center justify-center rounded-lg bg-[#f6f7fa] px-3 py-3 text-center text-xs text-muted sm:text-sm">No waiting numbers.</p>
                    @endforelse
                </div>
            </section>
        @endforeach
    </div>

    <footer class="flex flex-wrap items-center justify-between gap-3 border-t border-line bg-white px-4 py-5 text-[11px] sm:px-6 sm:text-xs lg:px-8">
        <p class="flex items-center gap-2 leading-relaxed"><svg class="h-4 w-4 shrink-0 text-muted" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v6m0-10v1"/></svg>Please proceed to the service area shown beside your number.</p>
        <p class="font-semibold">Alabang Health Center</p>
    </footer>
</main>
