@foreach (app(\App\Services\PatientClinicalHistory::class)->sections($record, $original ?? false) as $title => $fields)
    <section @class(['mt-5' => ! ($modal ?? false), 'mt-8 border-t border-line pt-5' => $modal ?? false])>
        <h3 @class(['font-semibold', 'text-sm' => ! ($modal ?? false), 'text-base text-ink' => $modal ?? false])>{{ $title }}</h3>
        <dl @class(['grid text-sm sm:grid-cols-2', 'mt-3 gap-4' => ! ($modal ?? false), 'mt-4 gap-x-8 gap-y-5 lg:grid-cols-3' => $modal ?? false])>
            @foreach ($fields as $label => $value)
                <div class="entry"><dt class="field-label font-medium text-muted">{{ $label }}</dt><dd class="value mt-1 whitespace-pre-line break-words">{{ $value }}</dd></div>
            @endforeach
        </dl>
    </section>
@endforeach
