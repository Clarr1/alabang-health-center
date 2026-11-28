@props(['value'])

<label {{ $attributes->merge(['class' => 'patient-label']) }}>
    {{ $value ?? $slot }}
</label>
