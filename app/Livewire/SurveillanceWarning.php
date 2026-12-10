<?php

namespace App\Livewire;

use App\Models\SurveillanceAlert;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

class SurveillanceWarning extends Component
{
    private function nextAlert(): ?SurveillanceAlert
    {
        Gate::authorize('surveillance-review');
        $now = now('UTC');

        return SurveillanceAlert::query()
            ->where('id', '>', auth()->user()->fresh()->surveillance_notification_cursor)
            ->where('status', 'New')
            ->where('detected_at', '>', $now->copy()->subHours(48))
            ->where('detected_at', '<=', $now)
            ->whereHas('result', fn ($query) => $query->whereIn('outcome', ['Alert', 'Signal'])
                ->whereHas('run', fn ($query) => $query->forCurrentMode()->where('status', 'Completed')->where('is_replay', false)))
            ->with('result.run')->oldest('id')->first();
    }

    public function dismiss(int $alertId): void
    {
        Gate::authorize('surveillance-review');
        if ($this->nextAlert()?->id !== $alertId) {
            return;
        }

        auth()->user()->newQuery()->whereKey(auth()->id())
            ->where('surveillance_notification_cursor', '<', $alertId)
            ->update(['surveillance_notification_cursor' => $alertId]);
    }

    public function review(int $alertId): void
    {
        Gate::authorize('surveillance-review');
        if ($this->nextAlert()?->id !== $alertId) {
            return;
        }

        $this->dismiss($alertId);
        $this->redirectRoute('surveillance.investigation', ['alertId' => $alertId], navigate: true);
    }

    public function render(): View
    {
        return view('livewire.surveillance-warning', ['alert' => $this->nextAlert()]);
    }
}
