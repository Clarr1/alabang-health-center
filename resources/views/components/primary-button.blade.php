<button {{ $attributes->merge(['type' => 'submit', 'class' => 'patient-button border-transparent bg-brand-pink hover:bg-[#f598ba]']) }}>
    {{ $slot }}
</button>
