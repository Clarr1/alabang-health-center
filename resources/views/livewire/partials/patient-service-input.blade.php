<div class="min-w-0">
    @if ($field['type'] === 'checkboxes')
        <fieldset>
            <legend class="patient-label">{{ $field['label'] }}</legend>
            <div class="flex flex-wrap gap-4 pt-2">
                @foreach ($field['options'] as $option)
                    <label class="inline-flex items-center gap-2 text-sm"><input type="checkbox" wire:model="{{ $path }}" value="{{ $option }}" @disabled($readOnly) class="rounded border-line">{{ $option }}</label>
                @endforeach
            </div>
        </fieldset>
    @else
        <label for="service-{{ str_replace('.', '-', $path) }}" class="patient-label">{{ $field['label'] }}</label>
        @if ($field['type'] === 'select')
            <select id="service-{{ str_replace('.', '-', $path) }}" wire:model="{{ $path }}" @disabled($readOnly) class="patient-input w-full">
                <option value="">Not recorded</option>
                @foreach ($field['options'] as $option)<option value="{{ $option }}">{{ $option }}</option>@endforeach
            </select>
        @elseif ($field['type'] === 'textarea')
            <textarea id="service-{{ str_replace('.', '-', $path) }}" wire:model="{{ $path }}" @readonly($readOnly) rows="3" maxlength="5000" class="patient-input w-full"></textarea>
        @else
            <input id="service-{{ str_replace('.', '-', $path) }}" type="{{ $field['type'] === 'decimal' ? 'number' : $field['type'] }}" wire:model="{{ $path }}" @readonly($readOnly || ($service === 'Pre-Natal' && $path === 'data.fn') || ($service === 'Vaccine' && $path === 'data.family_number'))
                @if (in_array($field['type'], ['decimal', 'number'], true)) min="0" step="{{ $field['type'] === 'decimal' ? 'any' : '1' }}" @endif
                @if ($field['type'] === 'text') maxlength="500" @endif class="patient-input w-full">
        @endif
    @endif
    @error($path)<p role="alert" class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
</div>
