@php
    $category = $this->bmiCategory;
    $categoryClasses = match ($category) {
        'Underweight' => 'border-blue-200 bg-blue-50 text-blue-800',
        'Normal' => 'border-green-200 bg-green-50 text-green-800',
        'Overweight' => 'border-amber-200 bg-amber-50 text-amber-800',
        'Obese' => 'border-red-200 bg-red-50 text-red-800',
        default => 'border-line bg-blush text-muted',
    };
@endphp
<div class="mt-3 text-xs" role="status" aria-live="polite" aria-atomic="true">
    @if ($category !== '---')
        <span class="mr-2 text-muted">BMI classification:</span>
        <span class="inline-flex rounded-full border px-3 py-1 font-semibold {{ $categoryClasses }}">{{ $category }}</span>
        @if ($category === 'Age-specific assessment required')
            <p class="mt-2 leading-relaxed text-muted">A clinician must use an age- and sex-appropriate growth assessment. Adult BMI categories do not apply to patients under 20.</p>
        @endif
    @else
        <p class="text-muted">Enter valid height and weight to calculate BMI and its classification.</p>
    @endif
</div>
