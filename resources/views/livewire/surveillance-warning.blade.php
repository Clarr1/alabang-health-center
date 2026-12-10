<div wire:poll.30s>
    @if ($alert)
        <div wire:key="surveillance-warning-{{ $alert->id }}" x-data x-trap.inert.noscroll="true"
             x-on:keydown.escape.stop.prevent="$wire.dismiss({{ $alert->id }})"
             role="alertdialog" aria-modal="true" aria-labelledby="surveillance-warning-title" aria-describedby="surveillance-warning-description"
             class="fixed inset-0 z-[70] overflow-y-auto overscroll-contain bg-slate-900/[0.45]">
            <div class="flex min-h-full items-center justify-center p-4 sm:p-8">
                <section class="w-full max-w-2xl overflow-hidden rounded-2xl border border-[#f0a8b1] bg-white text-ink shadow-2xl">
                    <header class="bg-[#a91024] px-5 py-6 text-white sm:px-8 sm:py-7">
                        <div class="flex flex-wrap items-center gap-2.5">
                            <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-white text-[#b0162b] sm:mr-1">
                                <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linejoin="round" d="m12 3 10 18H2L12 3Z"/><path stroke-linecap="round" d="M12 9v5m0 3h.01"/></svg>
                            </span>
                            <span class="rounded-full bg-[#ffe5e8] px-3 py-1.5 text-xs font-semibold uppercase leading-none text-[#a91024]">Review required</span>
                            @if (($alert->result->run->settings['test_mode'] ?? false) || config('surveillance.demo') || preg_match('/\b(?:simulated|sew test|test data)\b/i', $alert->result->syndrome_name))
                                <span class="rounded-full border border-white/50 px-3 py-1.5 text-xs font-semibold uppercase leading-none text-white">Test data</span>
                            @endif
                        </div>
                        <h2 id="surveillance-warning-title" class="mt-5 text-2xl font-semibold leading-tight sm:text-[32px]">Possible outbreak signal</h2>
                        <p id="surveillance-warning-description" class="mt-3 break-words text-sm leading-relaxed text-rose-100 sm:text-base">Syndromic surveillance detected more {{ $alert->result->syndrome_name }} cases than expected in {{ $alert->scope }}.</p>
                    </header>
                    <div class="space-y-5 px-5 py-6 sm:px-8">
                        <div class="rounded-2xl bg-[#faf7f8] p-4 sm:p-5">
                            <dl class="grid grid-cols-2 gap-4">
                                <div class="min-w-0"><dt class="text-sm text-muted">Observed cases</dt><dd class="mt-2 break-words text-3xl font-semibold tabular-nums text-[#b0162b]">{{ $alert->result->observed }}</dd></div>
                                <div class="min-w-0"><dt class="text-sm text-muted">Historically expected</dt><dd class="mt-2 break-words text-3xl font-semibold tabular-nums">{{ $alert->result->expected !== null ? number_format($alert->result->expected, 2) : 'Unavailable' }}</dd></div>
                            </dl>
                            <p class="mt-5 text-xs leading-relaxed text-muted sm:text-sm">48-hour window · {{ $alert->result->run->window_start->setTimezone('Asia/Manila')->format('d M, H:i') }} – {{ $alert->result->run->window_end->setTimezone('Asia/Manila')->format('d M Y, H:i') }} PHT</p>
                        </div>
                        <div class="rounded-xl border border-[#f6b5bf] bg-[#fff1f2] p-4 text-sm leading-relaxed text-[#a91024] sm:text-base">
                            <p class="font-semibold">This is not a confirmed outbreak or diagnosis.</p>
                            <p class="mt-1">Healthcare staff should review the signal before taking further action.</p>
                        </div>
                        <p class="text-xs leading-relaxed text-muted">Detected {{ $alert->detected_at->setTimezone('Asia/Manila')->format('d M Y, H:i') }} PHT · {{ $alert->result->outcome === 'Signal' ? 'Below-minimum statistical signal' : 'Statistical alert' }}</p>
                        <div class="flex flex-wrap justify-end gap-3">
                            <button type="button" wire:click="dismiss({{ $alert->id }})" wire:loading.attr="disabled" class="min-h-12 rounded-lg border border-line bg-white px-5 py-3 text-sm font-semibold transition-colors hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-[#a91024] focus:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50">Dismiss</button>
                            <button type="button" wire:click="review({{ $alert->id }})" wire:loading.attr="disabled" class="min-h-12 rounded-lg border border-[#a91024] bg-[#a91024] px-5 py-3 text-sm font-semibold text-white transition-colors hover:border-[#8e0d1d] hover:bg-[#8e0d1d] focus:outline-none focus:ring-2 focus:ring-[#a91024] focus:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50">Review alert</button>
                        </div>
                    </div>
                </section>
            </div>
        </div>
    @endif
</div>
