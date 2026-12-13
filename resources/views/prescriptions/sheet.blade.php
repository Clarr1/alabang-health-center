<article class="prescription-sheet" aria-label="Prescription document">
    @if (\App\Services\DemoSafety::fictionalPatient($patient))
        <p style="border:2px solid #9c1830;padding:12px;color:#9c1830;font-weight:bold;">FICTIONAL DEMO - INVALID FOR CLINICAL USE OR DISPENSING</p>
    @endif
    <header class="document-header">
        <h2>Prescription</h2>
        <p class="doctor-name">{{ $prescription->doctor_name }}</p>
        <p class="center-name">ALABANG HEALTH CENTER</p>
        <p class="center-address">Barangay Alabang, Muntinlupa City</p>
    </header>
    <table class="patient-details" aria-label="Patient information">
        <tbody>
            <tr>
                <td><span class="field-label">Patient name:</span> <span class="value">{{ trim(implode(' ', array_filter([$patient->first_name, $patient->middle_name, $patient->last_name]))) }}</span></td>
                <td class="demographic"><span class="field-label">Age:</span> <span class="value">{{ $age === null ? 'Not recorded' : $age.' years' }}</span></td>
            </tr>
            <tr>
                <td><span class="field-label">Address:</span> <span class="value">{{ $patient->address ?: 'Not recorded' }}</span></td>
                <td class="demographic"><span class="field-label">Sex:</span> <span class="value">{{ $patient->sex ?: 'Not recorded' }}</span></td>
            </tr>
            <tr><td colspan="2"><span class="field-label">Patient ID:</span> <span class="value">{{ $patient->patient_id }}</span></td></tr>
            <tr><td colspan="2"><span class="field-label">Service / visit:</span> <span class="value">{{ $prescription->serviceName() }} / #{{ $prescription->originRecord()->getKey() }} / Queue #{{ $prescription->originRecord()->queue_id }}</span></td></tr>
        </tbody>
    </table>
    <table class="order-heading" role="presentation">
        <tr><td class="rx">&#8478;</td><td class="issue-date">Prescription date<strong>{{ $prescription->prescribed_on->format('d M Y') }}</strong></td></tr>
    </table>
    <section aria-label="Current prescription">
        @if ($prescription->latestApprovedCorrection())
            <section class="instructions">
                <h3>Current prescription (approved correction)</h3>
                <p>{{ $prescription->effectiveSummary() }}</p>
            </section>
        @else
            <table class="medication-table" aria-label="Prescribed medications">
                <thead><tr><th class="medication-column" scope="col">Medication</th><th class="directions-column" scope="col">Directions</th><th class="quantity-column" scope="col">Quantity</th><th class="refills-column" scope="col">Refills</th></tr></thead>
                <tbody>
                    @foreach ($prescription->medications as $medication)
                        <tr>
                            <td><strong>{{ $medication->name }}</strong>@if ($medication->strength)<br>{{ $medication->strength }}@endif</td>
                            <td>{{ implode(', ', array_filter([$medication->dosage, $medication->route, $medication->frequency, $medication->duration], fn ($value) => filled($value))) }}</td>
                            <td>{{ $medication->quantity }}</td>
                            <td aria-label="Refills not recorded">&mdash;</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <section class="instructions" aria-label="Additional instructions">
                <h3>Additional instructions</h3>
                @forelse ($prescription->medications->filter(fn ($medication) => filled($medication->instructions)) as $medication)
                    <p><strong>{{ trim($medication->name.' '.$medication->strength) }}:</strong> {{ $medication->instructions }}</p>
                @empty
                    <p>No additional instructions recorded.</p>
                @endforelse
            </section>
        @endif
    </section>
    @if ($prescription->latestApprovedCorrection())
        <section class="instructions" aria-label="Original prescription history">
            <h3>Original prescription (retained history)</h3>
            <p>{{ $prescription->recordSummary() }}</p>
        </section>
    @endif
    @foreach ($prescription->addendums as $addendum)
        <section class="instructions">
            <h3>{{ ucfirst($addendum->addendum_type) }} addendum &middot; {{ ucfirst($addendum->status) }} &middot; {{ $addendum->created_at->format('d M Y') }}</h3>
            <p>{{ $addendum->content }}</p>
            @if ($addendum->addendum_type === 'correction')
                <p>Original: {{ $addendum->original_value }}</p>
                <p>{{ match ($addendum->status) { 'approved' => 'Approved correction', 'rejected' => 'Rejected correction', default => 'Proposed correction (awaiting approval)' } }}: {{ $addendum->corrected_value }}</p>
            @endif
        </section>
    @endforeach
    <footer class="signature-area">
        <div class="signature">
            <p class="signature-name">{{ $prescription->doctor_name }}</p>
        </div>
        <table class="document-footer" role="presentation"><tr><td>ALABANG HEALTH CENTER</td></tr></table>
    </footer>
</article>
