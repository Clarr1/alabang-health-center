<section class="patient-card mt-5" aria-labelledby="prescription-decision-title">
    <h2 id="prescription-decision-title" class="text-sm font-semibold">Does this patient need a prescription?</h2>
    <div class="mt-3 space-y-3 text-sm">
        @can('prescriptions-create')
            <label class="flex items-center gap-2"><input type="radio" wire:model.live="prescriptionDecision" value="yes" class="border-line">Yes, create a prescription.</label>
        @else
            <p class="text-xs text-muted">Only a Doctor account can prescribe. A doctor must complete this visit if medication is needed.</p>
        @endcan
        <label class="flex items-center gap-2"><input type="radio" wire:model.live="prescriptionDecision" value="no" class="border-line">No, no prescription is needed.</label>
    </div>
    <x-input-error :messages="$errors->get('prescriptionDecision')" class="mt-2" />
    @if ($prescriptionDecision === 'yes')
        <div class="mt-5 border-t border-line pt-4">
            <h3 class="text-sm font-semibold">Digital prescription</h3>
            <dl class="mt-3 grid gap-3 text-xs sm:grid-cols-2">
                <div><dt class="text-muted">Patient</dt><dd>{{ trim(implode(' ', array_filter([$patient->first_name, $patient->middle_name, $patient->last_name]))) }}</dd></div>
                <div><dt class="text-muted">Prescribing personnel</dt><dd>{{ auth()->user()->fresh()->prescriptionName() }}</dd></div>
                <div><dt class="text-muted">Date of birth / Sex</dt><dd>{{ $patient->birthdate ?: 'Not recorded' }} / {{ $patient->sex ?: 'Not recorded' }}</dd></div>
                <div><dt class="text-muted">Prescription date</dt><dd>{{ now('Asia/Manila')->format('d M Y') }}</dd></div>
                <div class="sm:col-span-2"><dt class="text-muted">Address</dt><dd>{{ $patient->address ?: 'Not recorded' }}</dd></div>
            </dl>
            <p class="mt-3 text-xs text-muted">Enter the medication and directions you intend to prescribe. Fields marked * are required. Saving finalizes the prescription.</p>
            <x-input-error :messages="$errors->get('medications')" class="mt-2" />
            @foreach ($medications as $index => $medication)
                <fieldset wire:key="prescription-medication-{{ $index }}" class="mt-4 rounded-lg border border-line p-4">
                    <legend class="px-2 text-sm font-semibold">Medication {{ $index + 1 }}</legend>
                    <div class="grid gap-4 sm:grid-cols-2">
                        @foreach (\App\Models\PrescriptionMedication::FIELDS as $field => $label)
                            <div @class(['sm:col-span-2' => $field === 'instructions'])>
                                <label for="medication-{{ $index }}-{{ $field }}" class="patient-label">{{ $label }} {{ in_array($field, ['name', 'dosage', 'frequency', 'duration', 'quantity'], true) ? '*' : '' }}</label>
                                @if ($field === 'instructions')
                                    <textarea id="medication-{{ $index }}-{{ $field }}" wire:model="medications.{{ $index }}.{{ $field }}" maxlength="2000" rows="3" class="patient-input w-full"></textarea>
                                @else
                                    <input id="medication-{{ $index }}-{{ $field }}" type="text" wire:model="medications.{{ $index }}.{{ $field }}" maxlength="{{ $field === 'quantity' ? 100 : 255 }}" class="patient-input w-full">
                                @endif
                                <x-input-error :messages="$errors->get('medications.'.$index.'.'.$field)" class="mt-2" />
                            </div>
                        @endforeach
                    </div>
                    <button type="button" wire:click="removeMedication({{ $index }})" wire:loading.attr="disabled" class="patient-button mt-3 bg-white text-xs">Remove medication {{ $index + 1 }}</button>
                </fieldset>
            @endforeach
            <button type="button" wire:click="addMedication" wire:loading.attr="disabled" @disabled(count($medications) >= 30) class="patient-button mt-4 bg-brand-blue text-xs">Add medication</button>
        </div>
    @endif
</section>
