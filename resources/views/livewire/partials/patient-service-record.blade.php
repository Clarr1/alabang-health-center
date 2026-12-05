<div class="space-y-4 text-sm">
    <x-prescription-links :record="$record" />
    <p class="font-medium">{{ $record->patient_snapshot['name'] ?? 'Patient' }} &middot; Patient #{{ $record->patient_id }} &middot; {{ $record->visit_date->format('M j, Y') }}</p>
    <p class="text-xs text-muted">Recorded by {{ $record->clinician?->name ?? 'Former account' }} &middot; Queue visit #{{ $record->queue_id }}</p>
    @foreach ($sections as $sectionLabel => $fields)
        <section>
            <h4 class="mb-2 font-semibold">{{ $sectionLabel }}</h4>
            <dl class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($fields as $key => $field)
                    @if (filled($record->form_data[$key] ?? null))
                        <div class="min-w-0"><dt class="text-xs text-muted">{{ $field['label'] }}</dt><dd class="mt-1 whitespace-pre-wrap break-words">{{ is_array($record->form_data[$key]) ? implode(', ', $record->form_data[$key]) : $record->form_data[$key] }}</dd></div>
                    @endif
                @endforeach
            </dl>
        </section>
    @endforeach
    @foreach ($repeatingSections as $key => $definition)
        @if (! empty($record->form_data[$key]))
            <section><h4 class="mb-2 font-semibold">{{ $definition['label'] }}</h4>
                @foreach ($record->form_data[$key] as $row)
                    <dl class="mb-3 grid gap-3 rounded-lg border border-line p-3 sm:grid-cols-2 lg:grid-cols-3">
                        @foreach ($definition['fields'] as $fieldKey => $field)
                            <div class="min-w-0"><dt class="text-xs text-muted">{{ $field['label'] }}</dt><dd class="mt-1 break-words">{{ $row[$fieldKey] ?? 'Not recorded' }}</dd></div>
                        @endforeach
                    </dl>
                @endforeach
            </section>
        @endif
    @endforeach
</div>
