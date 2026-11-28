@props(['steps' => [], 'current' => 1, 'action' => null, 'label' => 'Form sections', 'title' => 'Details'])

@if (count($steps))
    <nav {{ $attributes->class(['form-progress']) }} aria-label="{{ $label }}">
        <ol class="form-progress-list">
            @foreach ($steps as $number => $step)
                <li class="form-progress-item">
                    @if ($action && $number < $current)
                        <button type="button" wire:click="{{ $action }}({{ $number }})" wire:loading.attr="disabled" class="form-progress-step">
                            <span class="form-progress-number">{{ $number }}</span><span>{{ $step }}</span>
                        </button>
                    @else
                        <span class="form-progress-step" @if ($number === $current) aria-current="step" @endif>
                            <span class="form-progress-number">{{ $number }}</span><span>{{ $step }}</span>
                        </span>
                    @endif
                </li>
            @endforeach
        </ol>
    </nav>
@else
    <nav {{ $attributes->class(['form-progress']) }} aria-label="{{ $label }}" x-data="formProgress(@js($title))">
        <ol class="form-progress-list">
            <template x-for="(step, index) in steps" :key="step.key">
                <li class="form-progress-item">
                    <button type="button" class="form-progress-step" x-on:click="goTo(index)" x-bind:aria-current="active === index ? 'step' : null">
                        <span class="form-progress-number" x-text="index + 1"></span><span x-text="step.title"></span>
                    </button>
                </li>
            </template>
        </ol>
    </nav>
@endif
