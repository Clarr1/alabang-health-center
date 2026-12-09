<div wire:poll.60s class="mx-auto max-w-5xl px-4 py-10 sm:px-6 lg:px-8">
    <div class="mb-8">
        <h1 class="text-2xl font-bold text-gray-900">Patient Information and Vital Signs</h1>
        <p class="mt-2 text-sm text-gray-600">Register a patient and record their vital signs in one form.</p>
    </div>

    @if (session('success'))
        <div class="mb-6 rounded-md border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-700">
            {{ session('success') }}
        </div>
    @endif

    @if ($errors->any())
        <div class="mb-6 rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
            <ul class="list-disc space-y-1 pl-5">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($registeredPatientId !== null)
        <button type="button" wire:click="resetForm" class="rounded-md bg-blue-600 px-5 py-3 font-semibold text-white">Register another patient</button>
    @else
    <form wire:submit.prevent="save" class="space-y-8">
        <x-form-progress title="Patient and vital signs" />
        <x-disclosure name="combined-patient" :open="true" class="patient-card">
            <summary class="text-sm font-semibold">Patient Information</summary>

            <div class="grid gap-5 md:grid-cols-2">

                <div>
                    <label for="registration_date" class="patient-label">Registration Date</label>
                    <input id="registration_date" type="date" wire:model.defer="registration_date" class="patient-input w-full">
                </div>

                <div>
                    <label for="first_name" class="patient-label">First Name</label>
                    <input id="first_name" type="text" wire:model.defer="first_name" class="patient-input w-full">
                </div>

                <div>
                    <label for="last_name" class="patient-label">Last Name</label>
                    <input id="last_name" type="text" wire:model.defer="last_name" class="patient-input w-full">
                </div>

                <div>
                    <label for="middle_name" class="patient-label">Middle Name</label>
                    <input id="middle_name" type="text" wire:model.defer="middle_name" class="patient-input w-full">
                </div>

                <div>
                    <label for="sex" class="patient-label">Sex</label>
                    <select id="sex" wire:model.defer="sex" class="patient-input w-full">
                        <option value="Male">Male</option>
                        <option value="Female">Female</option>
                    </select>
                </div>

                <div>
                    <label for="birthdate" class="patient-label">Birthdate</label>
                    <input id="birthdate" type="date" wire:model.live="birthdate" max="{{ now('Asia/Manila')->toDateString() }}" required class="patient-input w-full">
                </div>

                <div>
                    <label for="age" class="patient-label">Age (calculated)</label>
                    <output id="age" for="birthdate" aria-live="polite" class="block w-full rounded-md border border-gray-300 px-3 py-2">{{ $age === '' ? 'Enter birthdate first' : $age }}</output>
                </div>

                <div class="md:col-span-2">
                    <label for="address" class="patient-label">Address</label>
                    <textarea id="address" wire:model.defer="address" rows="3" class="patient-input w-full"></textarea>
                </div>

                <div>
                    <label for="contact_number" class="patient-label">Mobile Number <span aria-hidden="true">*</span></label>
                    <input id="contact_number" type="tel" maxlength="20" required wire:model.defer="contact_number" class="patient-input w-full">
                </div>

                <div>
                    <label for="emergency_contact_first_name" class="patient-label">Emergency Contact First Name <span aria-hidden="true">*</span></label>
                    <input id="emergency_contact_first_name" type="text" maxlength="255" required wire:model="emergency_contact_first_name" class="patient-input w-full">
                    <x-input-error :messages="$errors->get('emergency_contact_first_name')" />
                </div>
                <div>
                    <label for="emergency_contact_last_name" class="patient-label">Emergency Contact Last Name <span aria-hidden="true">*</span></label>
                    <input id="emergency_contact_last_name" type="text" maxlength="255" required wire:model="emergency_contact_last_name" class="patient-input w-full">
                    <x-input-error :messages="$errors->get('emergency_contact_last_name')" />
                </div>
                <div>
                    <label for="emergency_contact_middle_initial" class="patient-label">Middle Initial</label>
                    <input id="emergency_contact_middle_initial" type="text" maxlength="1" wire:model.live="emergency_contact_middle_initial" pattern="[A-Za-z]" class="patient-input w-full">
                    <x-input-error :messages="$errors->get('emergency_contact_middle_initial')" />
                </div>

                <div>
                    <label for="status" class="patient-label">Status</label>
                    <select id="status" wire:model.defer="status" class="patient-input w-full">
                        <option value="Active">Active</option>
                        <option value="Inactive">Inactive</option>
                        <option value="Follow-up">Follow-up</option>
                    </select>
                </div>
            </div>
        </x-disclosure>

        <x-disclosure name="combined-vitals" :open="true" class="patient-card">
            <summary class="text-sm font-semibold">Vital Signs</summary>

            <div class="grid gap-5 md:grid-cols-2">
                <div>
                    <label for="blood_pressure" class="patient-label">Blood Pressure</label>
                    <input id="blood_pressure" type="text" wire:model.defer="blood_pressure" placeholder="e.g. 120/80" class="patient-input w-full">
                </div>

                <div>
                    <label for="temperature" class="patient-label">Temperature</label>
                    <input id="temperature" type="number" step="0.1" min="25" max="45" wire:model.defer="temperature" class="patient-input w-full">
                </div>

                <div>
                    <label for="pulse_rate" class="patient-label">Pulse Rate</label>
                    <input id="pulse_rate" type="number" min="0" max="220" wire:model.defer="pulse_rate" class="patient-input w-full">
                </div>

                <div>
                    <label for="respiratory_rate" class="patient-label">Respiratory Rate</label>
                    <input id="respiratory_rate" type="number" min="0" max="80" wire:model.defer="respiratory_rate" class="patient-input w-full">
                </div>

                <div>
                    <label for="height" class="patient-label">Height (cm)</label>
                    <input id="height" type="number" step="0.01" min="20" max="300" wire:model.live="height" class="patient-input w-full">
                </div>

                <div>
                    <label for="weight" class="patient-label">Weight (kg)</label>
                    <input id="weight" type="number" step="0.01" min="0.1" max="500" wire:model.live="weight" class="patient-input w-full">
                </div>

                <div>
                    <label for="bmi" class="patient-label">BMI</label>
                    <input id="bmi" type="text" value="{{ $bmi !== '' && $bmi !== null ? number_format((float) $bmi, 2, '.', '') : '' }}" class="patient-input w-full bg-[#e9ebf0]" readonly>
                    @include('livewire.partials.bmi-classification')
                </div>

                <div>
                    <label for="recorded_at" class="patient-label">Recorded At</label>
                    <input id="recorded_at" type="datetime-local" value="{{ $recorded_at }}" readonly class="patient-input w-full">
                </div>
            </div>
        </x-disclosure>

        <x-disclosure name="combined-nutrition" :open="true" class="patient-card"><summary class="text-sm font-semibold">Additional measurements and nutrition</summary><x-additional-vital-fields /></x-disclosure>

        <div class="flex justify-end">
            <button type="submit" wire:loading.attr="disabled" class="patient-button bg-brand-pink" wire:target="save">
                Save Patient & Vital Signs
            </button>
        </div>
    </form>
    @endif
</div>
