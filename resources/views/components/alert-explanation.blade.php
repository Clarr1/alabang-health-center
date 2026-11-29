@props(['alert'])

@php
    $explanation = $alert->ai_explanation ?? [];
    $result = $alert->result;
    $calculation = $result?->calculation ?? [];
    $isGenerating = in_array($alert->ai_status, ['pending', 'processing'], true);
    $isCurrentFormat = ($explanation['format_version'] ?? 1) >= 3;
    $syndromeName = $result?->syndrome_name ?? $alert->syndrome;
    $isTestData = (bool) config('surveillance.demo') || preg_match('/\b(?:simulated|sew test|test data)\b/i', $syndromeName) === 1;
    $headline = $explanation['headline'] ?? 'More cases than usual';
    if ($isTestData) {
        $headline = trim(preg_replace('/\s+/', ' ', preg_replace('/\b(?:simulated|sew test|test data)\b/i', '', $headline)));
        $headline = $headline !== '' ? $headline : 'More cases than usual';
    }
    $monitoringStart = $result?->run?->window_start?->setTimezone('Asia/Manila');
    $monitoringEnd = $result?->run?->window_end?->setTimezone('Asia/Manila');
    $monitoringDates = $monitoringStart && $monitoringEnd
        ? $monitoringStart->format('d M Y').' – '.$monitoringEnd->format('d M Y')
        : 'Not recorded';
    $probability = static fn (?float $value): string => $value === null
        ? 'Not recorded'
        : sprintf($value > 0 && $value < 0.001 ? '%.3e' : '%.4g', $value);
@endphp

<div class="alert-explanation-layout grid items-start gap-5 xl:grid-cols-[minmax(0,1.8fr)_minmax(0,1fr)]" aria-label="AI-Generated Explanation" @if ($isGenerating) wire:poll.10s @endif>
    <section class="patient-card min-w-0 space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line pb-5">
        <h3 class="text-lg font-semibold">AI-Generated Explanation</h3>
        <span class="rounded-full bg-[#eef6ff] px-4 py-1.5 text-xs font-medium text-[#3e658b]">{{ ucfirst($alert->ai_status ?? 'Not generated') }}</span>
    </div>

    @if ($isGenerating)
        <p role="status" class="rounded-lg bg-blue-50 p-3 text-sm text-ink">
            {{ $alert->ai_status === 'processing' ? 'Preparing a clear explanation of this alert.' : 'Waiting for the queue worker to generate an explanation.' }}
            @if ($explanation) Your previously saved explanation remains available below. @endif
        </p>
    @elseif ($alert->ai_status === 'failed')
        <div role="status" class="space-y-3 rounded-lg bg-red-50 p-3 text-sm text-red-800">
            <p>The explanation could not be generated. {{ $alert->ai_error }}</p>
            @if ($explanation)<p>Your previously saved explanation remains available below.</p>@endif
            @can('surveillance-review')
                <button type="button" wire:click="retryExplanation({{ $alert->id }})" wire:loading.attr="disabled" wire:target="retryExplanation" class="patient-button">Retry Generation</button>
            @endcan
        </div>
    @endif

    @if ($explanation)
        <div class="space-y-3">
            <div class="flex flex-wrap items-center gap-2">
                <p class="text-xs font-semibold uppercase tracking-wide text-muted">Alert Summary</p>
                @if ($isTestData)<span class="rounded-full bg-[#fffaed] px-4 py-1.5 text-[11px] font-medium text-[#9b620d]">TEST DATA</span>@endif
            </div>
            <h4 class="break-words text-2xl font-semibold leading-snug">{{ $headline }}</h4>
            <dl>
                <dt class="text-xs text-muted">Detected syndrome (saved classification)</dt>
                <dd class="mt-1 break-words text-sm font-medium">{{ $syndromeName }}</dd>
            </dl>
            @if ($result)
                <dl class="grid gap-3 rounded-xl bg-[#fff3f8] p-4 sm:grid-cols-3">
                    <div class="min-w-0">
                        <dt class="text-xs font-medium text-ink">Observed cases</dt>
                        <dd class="mt-1 text-3xl font-semibold text-ink">{{ $result->observed }}</dd>
                        <dd class="mt-1 text-xs text-ink">Reported in this monitoring period</dd>
                    </div>
                    <div class="min-w-0">
                        <dt class="text-xs font-medium text-muted">Expected cases</dt>
                        <dd class="mt-1 text-2xl font-semibold" title="Saved baseline: {{ $result->expected }}">{{ $result->expected === null ? 'Not recorded' : ($result->expected > 0 && $result->expected < 0.01 ? sprintf('%.3g', $result->expected) : number_format($result->expected, 2)) }}</dd>
                        <dd class="mt-1 text-xs text-muted">Based on historical records</dd>
                    </div>
                    <div class="min-w-0">
                        <dt class="text-xs font-medium text-muted">Monitoring dates</dt>
                        <dd class="mt-2 text-sm font-semibold">{{ $monitoringDates }}</dd>
                    </div>
                </dl>
            @endif
            <p class="max-w-3xl whitespace-pre-line break-words text-sm leading-relaxed">{{ $explanation['overview'] }}</p>
            @unless ($isCurrentFormat)
                <p class="text-xs text-muted">This saved explanation uses the earlier wording. Regenerate it to request the clearer format.</p>
            @endunless
        </div>

        <div>
            <h4 class="text-sm font-semibold">What Does This Mean?</h4>
            <p class="mt-2 max-w-3xl whitespace-pre-line break-words text-sm leading-relaxed">{{ $explanation['public_health_implications'] }}</p>
        </div>

        @if (isset($explanation['why_generated']))
            <div>
                <h4 class="text-sm font-semibold">Why Was This Alert Generated?</h4>
                <p class="mt-2 max-w-3xl whitespace-pre-line break-words text-sm leading-relaxed">{{ $explanation['why_generated'] }}</p>
            </div>
        @endif


    @elseif (! $isGenerating && $alert->ai_status !== 'failed')
        <p class="text-sm text-muted">This historical alert predates automatic AI explanations.</p>
    @endif



    @if ($alert->ai_status === 'completed' && $explanation)
        @can('surveillance-review')
            <div class="flex flex-wrap items-center gap-4 border-t border-line pt-5">
                <button type="button" wire:click="regenerateExplanation({{ $alert->id }}, '{{ $alert->ai_generation_token }}')" wire:confirm="Generate a new explanation using the current wording? Your saved explanation remains available if generation fails." wire:loading.attr="disabled" wire:target="regenerateExplanation" class="patient-button border-transparent bg-brand-pink text-xs">Regenerate Explanation</button>
                <p class="text-xs text-muted">Requests a new AI explanation. Refreshing this page keeps the saved version.</p>
            </div>
        @endcan
    @endif

    </section>
    <aside class="min-w-0 space-y-5" aria-label="Recommended investigation actions">
        @if ($explanation)
            <section class="patient-card">
                <h3 class="text-lg font-semibold">Recommended Actions</h3><p class="mt-2 text-xs leading-relaxed text-muted">Use the health center's investigation process.</p>
                <ol class="mt-4 divide-y divide-line">
                    @foreach ($explanation['suggested_actions'] as $action)
                        <li class="flex items-start gap-4 py-5"><span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-[#fff2f7] text-xs font-semibold text-[#a33864]">{{ str_pad((string) $loop->iteration, 2, '0', STR_PAD_LEFT) }}</span><p class="min-w-0 break-words text-sm leading-relaxed">{{ $action }}</p></li>
                    @endforeach
                </ol>
            </section>
        @endif
        <section class="rounded-xl border border-amber-200 bg-[#fffaed] p-5 text-[#9b620d]">
            <h3 class="text-base font-semibold">Important Reminder</h3><p class="mt-3 text-sm leading-relaxed">{{ \App\Services\SyndromicAlertExplainer::DISCLAIMER }}</p>
        </section>
    </aside>
    @if ($result)
        <details wire:key="explanation-technical-{{ $alert->id }}" wire:ignore.self class="rounded-xl border border-line bg-white text-sm xl:col-span-2">
            <summary class="cursor-pointer p-5 font-medium">Technical Details <span class="ml-5 text-xs font-normal text-muted">Saved detection and explanation details</span></summary>
            <div class="space-y-4 border-t border-line p-4">
                <p class="text-xs leading-relaxed text-muted">Saved values from the statistical engine. Display values are rounded for readability; the original calculations remain unchanged. Hover over a probability to see its full saved value.</p>
                <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    <div><dt class="text-xs text-muted">Statistical model</dt><dd class="mt-1 font-medium">{{ $result->model ?? 'Not recorded' }}</dd></div>
                    <div><dt class="text-xs text-muted">Approved rule version</dt><dd class="mt-1">{{ $result->syndrome_rule_version_id ?? 'Not recorded' }}</dd></div>
                    <div><dt class="text-xs text-muted">Engine outcome</dt><dd class="mt-1">{{ $result->outcome }}</dd></div>
                    <div><dt class="text-xs text-muted">Current case count</dt><dd class="mt-1">{{ $result->observed }}</dd></div>
                    <div><dt class="text-xs text-muted">Expected cases from historical baseline</dt><dd class="mt-1" title="Saved value: {{ $result->expected }}">{{ $result->expected !== null ? number_format($result->expected, 2) : 'Not recorded' }}</dd></div>
                    <div><dt class="text-xs text-muted">Minimum case requirement</dt><dd class="mt-1">{{ $calculation['minimum_case_threshold'] ?? 'Not recorded for this historical alert' }}</dd></div>
                    <div><dt class="text-xs text-muted">Unadjusted probability (p-value)</dt><dd class="mt-1" title="Saved value: {{ $result->probability }}">{{ $probability($result->probability) }}</dd></div>
                    <div><dt class="text-xs text-muted">Adjusted probability (p-value)</dt><dd class="mt-1" title="Saved value: {{ $result->adjusted_probability }}">{{ $probability($result->adjusted_probability) }}</dd></div>
                    <div><dt class="text-xs text-muted">Alert probability threshold (alpha)</dt><dd class="mt-1" title="Saved value: {{ $result->run?->settings['alpha'] ?? '' }}">{{ $probability($result->run?->settings['alpha'] ?? null) }}</dd></div>
                    <div><dt class="text-xs text-muted">Watch probability threshold</dt><dd class="mt-1" title="Saved value: {{ $result->run?->settings['watch_alpha'] ?? '' }}">{{ $probability($result->run?->settings['watch_alpha'] ?? null) }}</dd></div>
                    <div><dt class="text-xs text-muted">Comparable historical periods</dt><dd class="mt-1">{{ count($calculation['baseline_periods'] ?? []) }}</dd></div>
                    <div><dt class="text-xs text-muted">Variation in historical counts (dispersion)</dt><dd class="mt-1">{{ isset($calculation['dispersion']) ? number_format($calculation['dispersion'], 2) : 'Not recorded' }}</dd></div>
                    <div><dt class="text-xs text-muted">Current structured symptom coverage</dt><dd class="mt-1">{{ isset($calculation['current_coverage']) ? number_format(100 * $calculation['current_coverage'], 1).'%' : 'Not recorded' }}</dd></div>
                </dl>
                <p class="text-sm leading-relaxed">{{ $result->reason }}</p>
                <p class="text-xs leading-relaxed text-muted">{{ $calculation['seasonality'] ?? 'Seasonal comparison not recorded' }}. {{ $calculation['multiplicity'] ?? 'Multiple-category adjustment not recorded' }} across {{ $calculation['family_size'] ?? 'unrecorded' }} categories. Baseline adjusted for attendance.</p>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs">
                        <caption class="pb-2 text-left font-semibold">Historical baseline periods (Asia/Manila)</caption>
                        <thead class="bg-blush"><tr><th scope="col" class="p-2">Period start</th><th scope="col" class="p-2">Cases</th><th scope="col" class="p-2">Eligible encounters</th><th scope="col" class="p-2">Symptom coverage</th></tr></thead>
                        <tbody>
                            @forelse ($calculation['baseline_periods'] ?? [] as $period)
                                <tr><td class="p-2">{{ isset($period['start']) ? \Carbon\CarbonImmutable::parse($period['start'])->setTimezone('Asia/Manila')->format('d M Y H:i') : 'Not recorded' }}</td><td class="p-2">{{ $period['count'] ?? 'Not recorded' }}</td><td class="p-2">{{ $period['attendance'] ?? 'Not recorded' }}</td><td class="p-2">{{ isset($period['coverage']) ? number_format($period['coverage'] * 100, 1).'%' : 'Not recorded' }}</td></tr>
                            @empty
                                <tr><td colspan="4" class="p-2 text-muted">No baseline periods were recorded.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if (! $isCurrentFormat && isset($explanation['statistical_interpretation']))
                    <div><h4 class="text-sm font-semibold">Previously Saved AI Statistical Interpretation</h4><p class="mt-2 whitespace-pre-line break-words text-sm leading-relaxed">{{ $explanation['statistical_interpretation'] }}</p></div>
                @endif
                <dl class="grid gap-4 sm:grid-cols-2">
                    <div><dt class="text-xs text-muted">Exact monitoring period (Asia/Manila)</dt><dd class="mt-1">{{ $monitoringStart?->format('d M Y H:i:s') ?? 'Not recorded' }} – {{ $monitoringEnd?->format('d M Y H:i:s') ?? 'Not recorded' }}</dd></div>
                    @if ($alert->ai_generated_at)<div><dt class="text-xs text-muted">Explanation generated (Asia/Manila)</dt><dd class="mt-1">{{ $alert->ai_generated_at->setTimezone('Asia/Manila')->format('d M Y H:i:s') }}</dd></div>@endif
                </dl>
                @if (isset($explanation['what_happened']))
                    <div><h4 class="text-sm font-semibold">Previously Saved Context</h4><p class="mt-2 whitespace-pre-line break-words text-sm leading-relaxed">{{ $explanation['what_happened'] }}</p></div>
                @endif
                @if ($alert->ai_model)<p class="text-xs text-muted">Saved explanation model: {{ $alert->ai_model }}</p>@endif
            </div>
        </details>
    @endif
</div>
