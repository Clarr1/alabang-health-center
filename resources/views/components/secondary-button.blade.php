<button {{ $attributes->merge(['type' => 'button', 'class' => 'patient-button bg-white']) }}>
    {{ $slot }}
</button>
