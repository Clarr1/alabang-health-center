@props(['vital' => null, 'headingId' => 'latest-vitals-title'])

<section class="patient-card min-w-0 !p-5" aria-labelledby="{{ $headingId }}">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 id="{{ $headingId }}" class="text-sm font-semibold">Latest vitals <span class="sr-only">Current Visit Vital Signs</span></h2>
        @if ($vital)
            <p class="flex items-center gap-1.5 text-[10px] text-muted"><svg class="h-3.5 w-3.5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>{{ $vital->recorded_at?->timezone('Asia/Manila')->format('d M Y, h:i A') ?: 'Time not recorded' }} &middot; {{ $vital->recordedBy?->name ?: 'Unknown' }}</p>
        @endif
    </div>
    @if ($vital)
        @php
            $primaryVitals = [
                ['label' => 'Blood pressure (BP)', 'value' => $vital->blood_pressure, 'unit' => 'mmHg', 'icon' => 'M20.8 4.6a5.5 5.5 0 0 0-7.8 0L12 5.7l-1.1-1.1a5.5 5.5 0 0 0-7.8 7.8L12 21l8.8-8.6a5.5 5.5 0 0 0 0-7.8ZM3 12h5l2-4 4 8 2-4h5'],
                ['label' => 'Temperature', 'value' => $vital->temperature, 'unit' => '°C', 'icon' => 'M9 14V5a3 3 0 0 1 6 0v9a5 5 0 1 1-6 0ZM12 8v10'],
                ['label' => 'Pulse', 'value' => $vital->pulse_rate, 'unit' => 'bpm', 'icon' => 'M2 12h5l3-8 4 16 3-8h5'],
            ];
            $secondaryVitals = [
                ['label' => 'Respiratory rate', 'value' => $vital->respiratory_rate, 'unit' => 'breaths/min'],
                ['label' => 'Height', 'value' => $vital->height, 'unit' => 'cm'],
                ['label' => 'Weight', 'value' => $vital->weight, 'unit' => 'kg'],
                ['label' => 'BMI', 'value' => $vital->bmi, 'unit' => ''],
                ['label' => 'Oxygen saturation', 'value' => $vital->oxygen_saturation, 'unit' => '%'],
                ['label' => 'Waistline', 'value' => $vital->waistline, 'unit' => 'cm'],
            ];
        @endphp
        <dl class="mt-5 grid gap-3 sm:grid-cols-3">
            @foreach ($primaryVitals as $measurement)
                <div class="flex min-w-0 items-center gap-3 rounded-lg bg-[#f6f7fa] px-3 py-4">
                    <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-white text-[#a33864]"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="{{ $measurement['icon'] }}"/></svg></span>
                    <div class="min-w-0"><dt class="text-[10px] text-muted">{{ $measurement['label'] }}</dt><dd class="mt-1 flex flex-wrap items-baseline gap-1.5"><span class="break-words text-lg font-semibold">{{ filled($measurement['value']) ? $measurement['value'] : 'Not recorded' }}</span>@if (filled($measurement['value']))<span class="text-[10px] text-muted">{{ $measurement['unit'] }}</span>@endif</dd></div>
                </div>
            @endforeach
        </dl>
        <dl class="mt-5 grid grid-cols-2 gap-x-4 gap-y-5 sm:grid-cols-3">
            @foreach ($secondaryVitals as $measurement)
                <div class="min-w-0 border-l border-line pl-3"><dt class="text-[10px] text-muted">{{ $measurement['label'] }}</dt><dd class="mt-1 text-xs font-medium">{{ filled($measurement['value']) ? $measurement['value'] : 'Not recorded' }} @if (filled($measurement['value']))<span class="font-normal text-muted">{{ $measurement['unit'] }}</span>@endif</dd></div>
            @endforeach
            <div class="col-span-2 min-w-0 border-t border-line pt-4 sm:col-span-3"><dt class="text-[10px] text-muted">Nutritional Status</dt><dd class="mt-1 text-xs font-medium">{{ $vital->nutritional_status ?: 'Not recorded' }} @if ($vital->nutrition_assessment_method)<span class="font-normal text-muted">({{ $vital->nutrition_assessment_method }})</span>@endif</dd></div>
        </dl>
    @else
        <p class="mt-5 rounded-lg bg-[#f6f7fa] p-4 text-xs text-muted">No vital signs have been recorded for this patient.</p>
    @endif
</section>
