@props(['details', 'run'])

<details class="mt-3 rounded-lg border border-line bg-white p-3 text-xs" wire:ignore.self>
    <summary class="cursor-pointer font-semibold">Detection Reliability Details <span class="font-normal text-muted">({{ count($details['failures']) }} failed checks)</span></summary>
    <div class="mt-3 space-y-4">
        <p class="text-muted">Saved detection window @if (isset($run->settings['window_hours']))({{ $run->settings['window_hours'] }} hours)@endif: {{ $run->window_start->setTimezone('Asia/Manila')->format('d M Y H:i') }} to {{ $run->window_end->setTimezone('Asia/Manila')->format('d M Y H:i') }} PHT. Window end excluded. Requirements below use this check's saved settings.</p>
        <p class="break-words">{{ $details['expected_explanation'] }}</p>
        @if ($details['stored_reason'])<p class="break-words text-muted"><span class="font-semibold">Recorded detection explanation:</span> {{ $details['stored_reason'] }}</p>@endif
        <dl class="grid gap-3 sm:grid-cols-2">
            @foreach ($details['checks'] as $check)
                <div class="min-w-0 rounded-lg bg-blush p-3">
                    <dt class="flex flex-wrap items-center justify-between gap-2 font-semibold">{{ $check['label'] }}
                        <span @class(['rounded-full px-2 py-1 text-[10px]', 'bg-green-100 text-green-800' => $check['state'] === 'Passed', 'bg-red-100 text-red-800' => $check['state'] === 'Failed', 'bg-gray-100 text-gray-700' => in_array($check['state'], ['Unavailable', 'Not applicable'], true)])>{{ $check['state'] }}</span>
                    </dt>
                    <dd class="mt-2 break-words font-medium">{{ $check['value'] }}</dd>
                    <dd class="mt-1 break-words leading-relaxed text-muted">{{ $check['explanation'] }}</dd>
                </div>
            @endforeach
        </dl>
    </div>
</details>
