@php
    $latestVital = $selectedQueue->patient->vitalSigns()->with('recordedBy')->latest('recorded_at')->latest('vital_id')->first();
    $latestServiceRecord = $previousRecords->first();
    $latestDose = $previousDoses->first(fn ($dose) => $dose->status === 'Completed' && $dose->administered_at !== null);
@endphp

<section class="patient-card relative mb-5 mt-5 flex flex-wrap items-center justify-between gap-5 !p-5" aria-label="Patient Details">
    <div class="flex min-w-0 items-center gap-4">
        <x-patient-avatar :sex="$snapshot['sex']" class="h-16 w-16 shrink-0 sm:h-20 sm:w-20" />
        <div class="min-w-0">
            <h2 class="break-words text-lg font-semibold tracking-tight">{{ $snapshot['name'] }}</h2>
            <div class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-2 text-[11px] text-muted">
                <span class="rounded bg-[#f6f7fa] px-2 py-1 font-medium text-ink">Patient #{{ $patientId }}</span>
                <span>{{ $snapshot['sex'] ?: 'Sex not recorded' }}</span>
                <span class="border-l border-line pl-3">{{ $snapshot['age'] === null ? 'Age not recorded' : $snapshot['age'].' years' }}</span>
                <span class="border-l border-line pl-3">{{ $snapshot['birthday'] ? \Illuminate\Support\Carbon::parse($snapshot['birthday'])->format('d M Y') : 'Birthday not recorded' }}</span>
                <span class="border-l border-line pl-3">Family Number {{ ($data['family_number'] ?? $selectedQueue->patient->household?->family_number) ?: 'Not recorded' }}</span>
            </div>
            <p class="mt-1 break-words text-[11px] leading-relaxed text-muted">{{ $snapshot['address'] ?: 'Address not recorded' }} &middot; {{ $snapshot['contact_number'] ?: 'No contact number' }}</p>
        </div>
    </div>
    <div class="w-full border-t border-line pt-4 text-[11px] sm:w-auto sm:min-w-48 sm:border-l sm:border-t-0 sm:pl-5 sm:pt-0">
        <div class="flex items-center justify-between gap-5"><span class="text-muted">Queue</span><span class="rounded-lg bg-[#fff2f7] px-4 py-1 text-xl font-semibold text-[#a33864]">{{ $selectedQueue->formattedQueueNumber() }}</span></div>
        <p class="mt-3 text-muted">{{ $selectedQueue->queue_date->format('d M Y') }} &middot; {{ $selectedQueue->created_at->timezone('Asia/Manila')->format('h:i A') }}</p>
    </div>
</section>

<div class="relative mb-5 grid items-start gap-5 lg:grid-cols-[minmax(0,1.8fr)_minmax(0,1fr)]">
    <x-latest-vitals :vital="$latestVital" heading-id="service-vitals-title" />
    <aside class="min-w-0 space-y-5" aria-label="{{ $service }} history and review">
        <section class="patient-card !p-5" aria-labelledby="service-relevant-history-title">
            <h2 id="service-relevant-history-title" class="text-sm font-semibold">Relevant history</h2>
            <p class="mt-3 text-[11px] leading-relaxed text-muted">{{ $service === 'Vaccine' ? "Review previous immunizations and visit records before recording today's doses." : "Review previous Pre-Natal visits and findings before documenting today's care." }}</p>
            @if ($latestDose)
                <p class="mt-4 rounded-lg bg-[#fff2f7] px-3 py-3 text-xs font-medium leading-relaxed">{{ $latestDose->administered_at->format('d M Y') }}: {{ $latestDose->vaccine_name }} &middot; Dose / age {{ $latestDose->dose }}</p>
                <p class="mt-2 text-xs leading-relaxed text-muted">Administered by {{ $latestDose->administered_by ?: 'Not recorded' }}</p>
            @elseif ($latestServiceRecord)
                <p class="mt-4 rounded-lg bg-[#fff2f7] px-3 py-3 text-xs font-medium leading-relaxed">{{ $latestServiceRecord->visit_date->format('d M Y') }}: Previous {{ $service }} visit</p>
                @if ($service === 'Pre-Natal')<p class="mt-2 line-clamp-3 break-words text-xs leading-relaxed text-muted">{{ $latestServiceRecord->form_data['remarks'] ?? 'No remarks recorded.' }}</p>@endif
            @else
                <p class="mt-4 text-xs text-muted">{{ $service === 'Vaccine' ? 'No previous vaccination records.' : 'No previous Pre-Natal records.' }}</p>
            @endif
            <div class="mt-3 flex flex-wrap gap-2">
                <button type="button" x-on:click="historyOpen = true; $nextTick(() => $refs.historySection.scrollIntoView({ block: 'start', behavior: 'smooth' }))" aria-controls="service-history" class="patient-button px-3 py-2 text-xs">View Details</button>
                <button type="button" x-on:click="historyOpen = !historyOpen; if (historyOpen) $nextTick(() => $refs.historySection.scrollIntoView({ block: 'start', behavior: 'smooth' }))" x-bind:aria-expanded="historyOpen" aria-controls="service-history" class="patient-button px-3 py-2 text-xs">Open full history</button>
            </div>
        </section>
        <section class="flex gap-3 rounded-lg border border-line bg-blush/80 px-4 py-4 text-xs">
            <svg class="mt-0.5 h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v6m0-10v1"/></svg>
            <div><h3 class="font-semibold">Review before finalizing</h3><p class="mt-2 text-[11px] leading-relaxed text-muted">Completing saves this {{ $service === 'Vaccine' ? 'vaccination' : 'Pre-Natal' }} record and updates the queue to Completed. Confirm all entries before saving.</p></div>
        </section>
    </aside>
</div>
