<div wire:poll.10s x-data="{ queueOpen: false, historyOpen: false }" class="relative mx-auto max-w-[1440px] px-4 py-7 text-ink sm:px-7 lg:px-8 lg:py-8">
        <img src="{{ asset('images/barangay-alabang.png') }}" alt="" aria-hidden="true" class="pointer-events-none absolute right-4 top-5 w-[440px] max-w-[70%] rounded-full opacity-[0.035]">
    <div class="relative mb-6 flex flex-wrap items-start justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight sm:text-[28px]">{{ $service }} workspace</h1>
            <p class="mt-2 text-sm text-muted">{{ $service === 'Vaccine' ? 'Document immunizations and review patient history before completing the visit.' : 'Document prenatal care and review patient history before completing the visit.' }}</p>
        </div>
            <div class="flex flex-wrap items-center gap-2">
                <button type="button" x-on:click="queueOpen = !queueOpen" x-bind:aria-expanded="queueOpen || ! $wire.queueId" aria-controls="service-patient-selection" class="patient-button bg-white text-xs">{{ $service }} queue</button>
                @if ($selectedQueue)<span class="inline-flex items-center gap-1.5 rounded-full bg-[#fff2f7] px-3 py-2 text-[10px] font-medium text-[#a33864]"><span class="h-1.5 w-1.5 rounded-full bg-current" aria-hidden="true"></span>{{ $readOnly ? 'Completed' : 'Unsaved' }}</span>@endif
            </div>
    </div>
    @if (session('success'))<div role="status" class="my-5 rounded-lg border border-green-200 bg-green-50 p-4 text-sm text-green-800">{{ session('success') }}</div>@endif
    @if ($errors->any())
        <div role="alert" class="my-5 rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-800">
            @foreach ($errors->all() as $message)<p>{{ $message }}</p>@endforeach
        </div>
    @endif
    <section id="service-patient-selection" x-cloak x-show="queueOpen || ! $wire.queueId" class="patient-card relative mt-5">
        <div class="mb-5 flex flex-wrap items-end gap-4">
            <div class="min-w-0 flex-1">
                <label for="service-patient-search" class="patient-label">Patient name or Patient ID</label>
                <input id="service-patient-search" type="search" wire:model.live.debounce.300ms="search" class="patient-input w-full" maxlength="255">
                @error('search')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
            </div>
            <label class="patient-button"><input type="checkbox" wire:model.live="showHistory" class="rounded border-line"> Include queue history</label>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full min-w-[600px] text-left text-sm">
                <thead class="bg-blush"><tr><th class="p-3">Queue</th><th class="p-3">Patient</th><th class="p-3">Service</th><th class="p-3">Date / time</th><th class="p-3">Status</th><th class="p-3">Action</th></tr></thead>
                <tbody class="divide-y divide-line">
                    @forelse ($queues as $queue)
                        <tr wire:key="service-visit-{{ $queue->queue_id }}">
                            <td class="p-3 font-semibold">{{ $queue->formattedQueueNumber() }}</td>
                            <td class="p-3">{{ $queue->patient?->first_name }} {{ $queue->patient?->middle_name }} {{ $queue->patient?->last_name }}<span class="mt-1 block text-xs text-muted">Patient #{{ $queue->patient_id }}</span></td>
                            <td class="p-3">{{ $queue->service }}</td>
                            <td class="p-3">{{ $queue->queue_date->format('M j, Y') }}<span class="mt-1 block text-xs text-muted">{{ $queue->created_at->timezone('Asia/Manila')->format('h:i A') }} &middot; Asia/Manila</span></td>
                            <td class="p-3"><span class="rounded-full px-3 py-1 text-xs {{ $queue->badgeClasses() }}">{{ $queue->statusLabel() }}</span></td>
                            <td class="p-3">
                                @if ($queue->status === 'Completed' || ($queue->queue_date->toDateString() === now('Asia/Manila')->toDateString() && ($queue->status === 'Called' || ($queue->status === 'In Consultation' && (int) $queue->consulting_doctor_id === (int) auth()->id()))))
                                    <button type="button" wire:click="openVisit({{ $queue->queue_id }})" x-on:click="queueOpen = false; historyOpen = false" wire:loading.attr="disabled" @disabled($queueId !== null) class="patient-button text-xs disabled:opacity-50">{{ $queue->status === 'Completed' ? 'View record' : ($queue->status === 'Called' ? 'Start '.$service : 'Resume form') }}</button>
                                @elseif ($queue->status === 'Waiting')
                                    <span class="text-xs text-muted">Awaiting staff call</span>
                                @elseif ($queue->status === 'In Consultation')
                                    <span class="text-xs text-muted">Assigned to another clinician</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="p-6 text-center text-muted">No matching {{ $service }} visits.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $queues->links() }}</div>
    </section>
    @if ($selectedQueue)
        @include('livewire.partials.service-workspace-summary')
        <section class="relative mt-5" aria-labelledby="service-form-title">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div><h2 id="service-form-title" class="text-xl font-semibold">{{ $service === 'Vaccine' ? 'EPI-ITR Form' : 'Pre-Natal Record' }}</h2>
                    <p class="mt-1 text-sm text-muted">Queue {{ $selectedQueue->formattedQueueNumber() }} &middot; {{ $selectedQueue->queue_date->format('M j, Y') }} &middot; {{ $selectedQueue->statusLabel() }}</p>
                </div>
                <button type="button" wire:click="closeVisit" @if (! $readOnly) wire:confirm="Close this form? Unsaved entries will be discarded. You can resume this visit later." @endif class="patient-button text-xs">Close form</button>
            </div>
            @if ($readOnly)
                <p role="status" class="my-5 text-sm text-green-800">Completed record. Previous visits are preserved; this form is read-only.</p>
            @else
                <p class="my-5 text-xs leading-relaxed text-muted">Record the available findings. Blank fields mean not recorded. Review any history carried forward before saving.</p>
            @endif
            <form wire:submit="saveVisit" class="space-y-4">
                <x-form-progress :title="$service.' details'" :label="$service.' form sections'" class="service-progress" />
                @foreach ($sections as $sectionLabel => $fields)
                    <x-disclosure :name="'service-'.$queueId.'-'.\Illuminate\Support\Str::slug($sectionLabel)" :open="true" :reveal="$errors->any()" class="patient-card">
                        <summary class="text-sm font-semibold">{{ $sectionLabel }}</summary>
                        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                            @foreach ($fields as $key => $field)
                                @include('livewire.partials.patient-service-input', ['path' => 'data.'.$key])
                            @endforeach
                        </div>
                    </x-disclosure>
                @endforeach
                @foreach ($repeatingSections as $key => $definition)
                    <x-disclosure :name="'service-'.$queueId.'-'.$key" :open="true" :reveal="$errors->any()" class="patient-card">
                        <summary class="font-semibold">{{ $definition['label'] }}</summary>
                        @if ($key === 'immunizations')<p class="mb-4 text-sm text-muted">Enter each antigen and dose or age column from the paper record with its administration date. Previous recorded doses are shown below.</p>@endif
                        <div class="space-y-4">
                            @foreach ($data[$key] ?? [] as $index => $row)
                                <fieldset wire:key="{{ $queueId }}-{{ $key }}-{{ $index }}" class="rounded-lg border border-line p-4">
                                    <legend class="px-2 text-sm font-medium">Entry {{ $index + 1 }}</legend>
                                    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                                        @foreach ($definition['fields'] as $fieldKey => $field)
                                            @include('livewire.partials.patient-service-input', ['path' => 'data.'.$key.'.'.$index.'.'.$fieldKey])
                                        @endforeach
                                    </div>
                                    @if (! $readOnly)<button type="button" wire:click="removeRow('{{ $key }}', {{ $index }})" class="patient-button mt-3 text-xs text-red-700">Remove entry {{ $index + 1 }}</button>@endif
                                </fieldset>
                            @endforeach
                            @if (! $readOnly)<button type="button" wire:click="addRow('{{ $key }}')" class="patient-button text-xs">Add {{ $key === 'immunizations' ? 'dose' : 'entry' }}</button>@endif
                            @error('data.'.$key)<p class="text-sm text-red-700">{{ $message }}</p>@enderror
                        </div>
                    </x-disclosure>
                @endforeach
                @if ($service === 'Pre-Natal')
                    <x-disclosure :name="'service-advice-'.$queueId" class="patient-card">
                        <summary class="font-semibold">Advice printed on reference form</summary>
                        <div class="grid gap-4 text-sm sm:grid-cols-2">
                            <div><h3 class="mb-2 font-semibold">Advice</h3>@foreach (\App\Services\PatientServiceForms::PRINTED_ADVICE as $advice)<p class="mb-2">{{ $advice }}</p>@endforeach</div>
                            <div><h3 class="mb-2 font-semibold">Avoid</h3>@foreach (\App\Services\PatientServiceForms::PRINTED_AVOID as $advice)<p class="mb-2">{{ $advice }}</p>@endforeach</div>
                        </div>
                    </x-disclosure>
                @endif
                @if (! $readOnly)<div class="patient-card flex flex-wrap items-center justify-between gap-4 border-t border-line pt-4"><p class="text-xs text-muted">Review all entries before completing this visit.</p><button type="submit" wire:loading.attr="disabled" wire:target="saveVisit" wire:confirm="Save this {{ $service }} record and complete the queue visit?" class="patient-button bg-brand-pink text-xs">Save and complete {{ $service }} visit</button></div>@endif
            </form>
        </section>
        <section id="service-history" x-ref="historySection" x-cloak x-show="historyOpen" class="patient-card relative mt-5 scroll-mt-5" aria-labelledby="service-history-title">
            <h2 id="service-history-title" class="mb-4 text-lg font-semibold">Previous {{ $service }} records</h2>
            <p class="mb-4 text-xs text-muted">Latest 20 records for this patient. Use Include queue history above to find older visits.</p>
            @forelse ($previousRecords as $record)
                <x-disclosure :name="'service-history-'.$record->id" class="mb-3">
                    <summary class="font-semibold">{{ $record->visit_date->format('M j, Y') }} &middot; {{ $service }} record #{{ $record->id }}</summary>
                    @include('livewire.partials.patient-service-record')
                </x-disclosure>
            @empty
                <p class="text-sm text-muted">No previous {{ $service }} clinical records.</p>
            @endforelse
            @if ($service === 'Vaccine')
                <h3 class="mb-3 mt-6 font-semibold">Vaccination history</h3>
                <div class="overflow-x-auto"><table class="w-full min-w-[500px] text-left text-sm">
                    <thead class="bg-blush"><tr><th class="p-3">Antigen</th><th class="p-3">Dose / age</th><th class="p-3">Date</th><th class="p-3">Status</th><th class="p-3">Administered by</th></tr></thead>
                    <tbody class="divide-y divide-line">@forelse ($previousDoses as $dose)<tr><td class="p-3">{{ $dose->vaccine_name }}</td><td class="p-3">{{ $dose->dose }}</td><td class="p-3">{{ $dose->administered_at?->format('M j, Y') ?? 'Not recorded' }}</td><td class="p-3">{{ $dose->status }}</td><td class="p-3">{{ $dose->administered_by ?: 'Not recorded' }}</td></tr>@empty<tr><td colspan="5" class="p-4 text-muted">No vaccination history recorded.</td></tr>@endforelse</tbody>
                </table></div>
            @endif
        </section>
    @endif
</div>
