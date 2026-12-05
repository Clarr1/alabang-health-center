<div wire:poll.30s>
    @if ($alert)
        <aside wire:key="surveillance-warning-{{ $alert->id }}" role="status" aria-live="polite" aria-atomic="true" aria-labelledby="surveillance-warning-title"
               class="fixed bottom-4 right-4 z-40 max-h-[calc(100dvh-2rem)] w-[calc(100%-2rem)] max-w-[410px] overflow-y-auto rounded-xl border border-line bg-white p-5 text-ink shadow-xl sm:bottom-6 sm:right-6">
            <div class="flex flex-wrap items-center gap-2">
                <span class="rounded-lg bg-amber-50 p-2 text-amber-700">
                    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path stroke-linejoin="round" d="m12 3 10 18H2L12 3Z"/><path stroke-linecap="round" d="M12 9v5m0 3h.01"/></svg>
                </span>
                <span class="rounded-full bg-amber-50 px-2 py-1 text-[9px] font-semibold uppercase text-amber-800">Review required</span>
                @if (config('surveillance.demo') || preg_match('/\b(?:simulated|sew test|test data)\b/i', $alert->result->syndrome_name))
                    <span class="rounded-full bg-pink-50 px-2 py-1 text-[9px] font-semibold uppercase text-pink-800">Test data</span>
                @endif
            </div>
            <h2 id="surveillance-warning-title" class="mt-4 text-xl font-semibold leading-tight">Possible outbreak signal</h2>
            <p class="mt-2 text-xs leading-relaxed text-muted">Syndromic surveillance detected more {{ $alert->result->syndrome_name }} cases than expected in {{ $alert->scope }}.</p>
            <div class="mt-4 rounded-lg bg-[#f6f7fb] p-3">
                <dl class="grid grid-cols-2 gap-3">
                    <div><dt class="text-[10px] text-muted">Observed cases</dt><dd class="mt-1 text-lg font-semibold">{{ $alert->result->observed }}</dd></div>
                    <div><dt class="text-[10px] text-muted">Historically expected</dt><dd class="mt-1 text-lg font-semibold">{{ $alert->result->expected !== null ? number_format($alert->result->expected, 2) : 'Unavailable' }}</dd></div>
                </dl>
                <p class="mt-2 text-[10px] leading-relaxed text-muted">48-hour window · {{ $alert->result->run->window_start->setTimezone('Asia/Manila')->format('d M, H:i') }} – {{ $alert->result->run->window_end->setTimezone('Asia/Manila')->format('d M Y, H:i') }} PHT</p>
            </div>
            <p class="mt-2 text-[10px] leading-relaxed text-muted">Detected {{ $alert->detected_at->setTimezone('Asia/Manila')->format('d M Y, H:i') }} PHT · {{ $alert->result->outcome === 'Signal' ? 'Below-minimum statistical signal' : 'Statistical alert' }}</p>
            <div class="mt-3 rounded-lg bg-amber-50 p-3 text-xs leading-relaxed text-amber-800">
                <p class="font-semibold">This is not a confirmed outbreak or diagnosis.</p>
                <p class="mt-1">Healthcare staff should review the signal before taking further action.</p>
            </div>
            <div class="mt-4 flex justify-end gap-2">
                <button type="button" wire:click="dismiss({{ $alert->id }})" wire:loading.attr="disabled" class="rounded-md border border-line px-4 py-2 text-xs font-medium hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-brand-blue disabled:opacity-50">Dismiss</button>
                <button type="button" wire:click="review({{ $alert->id }})" wire:loading.attr="disabled" class="rounded-md bg-brand-pink px-4 py-2 text-xs font-semibold hover:bg-pink-200 focus:outline-none focus:ring-2 focus:ring-brand-blue disabled:opacity-50">Review alert</button>
            </div>
        </aside>
    @endif
</div>
