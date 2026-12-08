<div class="relative mx-auto max-w-[1440px] px-4 py-7 text-ink sm:px-7 lg:px-8 lg:py-8">
    <header class="mb-6 flex flex-wrap items-start justify-between gap-4">
        <div><h1 class="text-2xl font-semibold tracking-tight">Vital Sign Records</h1><p class="mt-2 text-sm text-muted">Review recorded patient encounters. Dates and times use Asia/Manila (PHT).</p></div>
        <a href="{{ route('patient.vital-signs-form') }}" wire:navigate class="patient-button bg-white text-xs">Back to Vital Signs</a>
    </header>
    <section class="patient-card">
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            <div class="lg:col-span-2"><label for="vitals-search" class="patient-label">Search patient ID, name or family number</label><input id="vitals-search" type="search" wire:model.live.debounce.300ms="search" maxlength="255" class="patient-input w-full" placeholder="Search vital sign records..."></div>
            <div><label for="vitals-category" class="patient-label">BMI category (adults at recording)</label><select id="vitals-category" wire:model.live="bmiCategory" class="patient-input w-full"><option value="">All records</option>@foreach (['Underweight', 'Normal', 'Overweight', 'Obese'] as $category)<option value="{{ $category }}">{{ $category }}</option>@endforeach</select></div>
            <div><label for="vitals-from" class="patient-label">Recorded from</label><input id="vitals-from" type="date" wire:model.live="from" class="patient-input w-full"></div>
            <div><label for="vitals-to" class="patient-label">Recorded through</label><input id="vitals-to" type="date" wire:model.live="to" class="patient-input w-full"></div>
            <div><label for="vitals-size" class="patient-label">Records per page</label><select id="vitals-size" wire:model.live="perPage" class="patient-input w-full">@foreach ([15, 25, 50] as $size)<option value="{{ $size }}">{{ $size }}</option>@endforeach</select></div>
        </div>
        @if ($errors->any())<div role="alert" class="mt-3 text-sm text-red-700">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
        <div class="mt-4 flex items-center gap-3"><button type="button" wire:click="clearFilters" class="patient-button text-xs">Clear filters</button><span wire:loading role="status" class="text-xs text-muted">Loading records...</span></div>
        <div class="mt-5 overflow-x-auto" wire:loading.class="opacity-50" tabindex="0" role="region" aria-label="Vital sign records table">
            <table class="w-full min-w-[1300px] text-left text-xs">
                <caption class="sr-only">One row per vital sign record, newest first</caption>
                <thead class="bg-blush"><tr>@foreach (['Patient ID', 'Patient Name', 'Family Number', 'Date Recorded (PHT)', 'Blood Pressure', 'Temperature', 'Height', 'Weight', 'BMI', 'BMI Category', 'Recorded By', 'Details'] as $heading)<th scope="col" class="px-3 py-3">{{ $heading }}</th>@endforeach</tr></thead>
                <tbody class="divide-y divide-line">
                    @forelse ($records as $record)
                        <tr wire:key="vital-record-{{ $record->vital_id }}">
                            <td class="px-3 py-4">{{ $record->patient_id }}</td>
                            <td class="px-3 py-4 font-semibold">{{ $record->patient ? trim(implode(' ', array_filter([$record->patient->first_name, $record->patient->middle_name, $record->patient->last_name]))) : 'Patient unavailable' }}</td>
                            <td class="px-3 py-4">{{ $record->patient?->household?->family_number ?? 'Not available' }}</td>
                            <td class="whitespace-nowrap px-3 py-4">{{ $record->recorded_at?->timezone('Asia/Manila')->format('M d, Y h:i A') ?? 'Not recorded' }}</td>
                            <td class="whitespace-nowrap px-3 py-4">{{ $record->blood_pressure ? $record->blood_pressure.' mmHg' : 'Not recorded' }}</td>
                            @foreach (['temperature' => '°C', 'height' => 'cm', 'weight' => 'kg', 'bmi' => 'kg/m²'] as $field => $unit)
                                <td class="whitespace-nowrap px-3 py-4">{{ $record->$field !== null ? number_format((float) $record->$field, 1).' '.$unit : 'Not recorded' }}</td>
                            @endforeach
                            <td class="px-3 py-4">{{ $this->categoryFor($record) }}</td>
                            <td class="px-3 py-4">{{ $record->recordedBy?->fullName() ?: 'Staff unavailable' }}</td>
                            <td class="px-3 py-4"><button type="button" wire:click="viewDetails({{ $record->vital_id }})" wire:loading.attr="disabled" class="patient-button whitespace-nowrap text-xs" aria-label="View vital sign record {{ $record->vital_id }}">View Details</button></td>
                        </tr>
                    @empty
                        <tr><td colspan="12" class="p-8 text-center text-muted">{{ $search !== '' || $from !== '' || $to !== '' || $bmiCategory !== '' ? 'No records match the selected filters.' : 'No vital sign records have been recorded yet.' }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <nav class="mt-4 flex flex-wrap items-center justify-between gap-3" aria-label="Vital sign records pagination">
            <p class="text-xs text-muted">Showing {{ $records->firstItem() ?? 0 }}&ndash;{{ $records->lastItem() ?? 0 }} of {{ number_format($records->total()) }} records</p>
            <div class="flex items-center gap-2">
                <button type="button" wire:click="previousPage" wire:loading.attr="disabled" @disabled($records->onFirstPage()) class="patient-button text-xs disabled:cursor-not-allowed disabled:bg-[#f1f3f7]">Previous</button>
                <span aria-current="page" class="rounded-lg bg-brand-blue px-3 py-2 text-xs font-semibold">{{ $records->currentPage() }}</span>
                <button type="button" wire:click="nextPage" wire:loading.attr="disabled" @disabled(! $records->hasMorePages()) class="patient-button text-xs disabled:cursor-not-allowed disabled:bg-[#f1f3f7]">Next page</button>
            </div>
        </nav>
    </section>
    @if ($this->selectedRecord)
        @php($detail = $this->selectedRecord)
        <div x-data x-on:keydown.escape.window="$wire.closeDetails()" x-trap.inert.noscroll="true" class="fixed inset-0 z-50 overflow-y-auto" role="dialog" aria-modal="true" aria-labelledby="vital-detail-title">
            <div class="flex min-h-screen items-center justify-center bg-gray-900/50 px-4 py-8" wire:click.self="closeDetails">
                <section class="patient-card w-full max-w-3xl">
                    <div class="flex items-start justify-between gap-4"><h2 id="vital-detail-title" class="text-base font-semibold">Vital Sign Record #{{ $detail->vital_id }}</h2><button type="button" wire:click="closeDetails" class="patient-button text-xs">Close</button></div>
                    <dl class="mt-5 grid gap-4 text-sm sm:grid-cols-2">
                        @foreach ([
                            'Patient ID' => $detail->patient_id,
                            'Patient Name' => $detail->patient ? trim(implode(' ', array_filter([$detail->patient->first_name, $detail->patient->middle_name, $detail->patient->last_name]))) : null,
                            'Family Number' => $detail->patient?->household?->family_number,
                            'Birthdate' => $detail->patient?->birthdate,
                            'Sex' => $detail->patient?->sex,
                            'Date Recorded (PHT)' => $detail->recorded_at?->timezone('Asia/Manila')->format('M d, Y h:i A'),
                            'Recorded By' => $detail->recordedBy?->fullName(),
                            'Blood Pressure' => $detail->blood_pressure ? $detail->blood_pressure.' mmHg' : null,
                            'BMI Category' => $this->categoryFor($detail),
                            'Nutritional Status' => $detail->nutritional_status,
                            'Nutrition Assessment Method' => $detail->nutrition_assessment_method,
                            'Queue ID' => $detail->queue?->queue_id,
                            'Queue Number' => $detail->queue?->formattedQueueNumber(),
                            'Queue Date' => $detail->queue?->queue_date?->format('M d, Y'),
                            'Service' => $detail->queue ? \App\Models\Queue::serviceLabel($detail->queue->service) : null,
                            'Queue Status' => $detail->queue?->statusLabel(),
                        ] as $label => $value)
                            <div><dt class="font-semibold">{{ $label }}</dt><dd class="mt-1 text-muted">{{ filled($value) ? $value : 'Not available' }}</dd></div>
                        @endforeach
                        @foreach (['temperature' => ['Temperature', '°C'], 'pulse_rate' => ['Pulse Rate', 'bpm'], 'respiratory_rate' => ['Respiratory Rate', 'breaths/min'], 'height' => ['Height', 'cm'], 'weight' => ['Weight', 'kg'], 'bmi' => ['BMI', 'kg/m²'], 'oxygen_saturation' => ['Oxygen Saturation', '%'], 'waistline' => ['Waistline', 'cm']] as $field => [$label, $unit])
                            <div><dt class="font-semibold">{{ $label }}</dt><dd class="mt-1 text-muted">{{ $detail->$field !== null ? number_format((float) $detail->$field, 1).' '.$unit : 'Not recorded' }}</dd></div>
                        @endforeach
                    </dl>
                </section>
            </div>
        </div>
    @endif
</div>
