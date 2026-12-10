<?php

namespace App\Livewire;

use App\Models\FollowUp;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('layouts.app')]
#[Title('Doctor Schedule')]
class DoctorSchedule extends Component
{
    public string $view = 'month';

    public string $date = '';

    public string $doctorId = '';

    public string $status = '';

    public string $from = '';

    public string $to = '';

    public ?int $selectedId = null;

    public function mount(): void
    {
        Gate::authorize('doctor-schedule-view');
        $this->date = now('Asia/Manila')->toDateString();
        if (auth()->user()->role === 'Doctor') {
            $this->doctorId = (string) auth()->id();
        }
    }

    public function updatedDoctorId(): void
    {
        Gate::authorize('doctor-schedule-view');
        if (auth()->user()->role === 'Doctor') {
            $this->doctorId = (string) auth()->id();
        }
    }

    public function setView(string $view): void
    {
        abort_unless(in_array($view, ['month', 'week', 'day', 'list'], true), 422);
        $this->view = $view;
    }

    public function navigate(string $direction): void
    {
        abort_unless(in_array($direction, ['previous', 'next'], true), 422);
        $current = CarbonImmutable::parse($this->date, 'Asia/Manila');
        $target = match ($this->view) {
            'month' => $direction === 'next' ? $current->addMonth() : $current->subMonth(),
            'week' => $direction === 'next' ? $current->addWeek() : $current->subWeek(),
            default => $direction === 'next' ? $current->addDay() : $current->subDay(),
        };
        $this->date = $target->toDateString();
    }

    public function today(): void
    {
        $this->date = now('Asia/Manila')->toDateString();
    }

    public function selectAppointment(int $id): void
    {
        Gate::authorize('doctor-schedule-view');
        $appointment = FollowUp::findOrFail($id);
        if (auth()->user()->role === 'Doctor' && $appointment->responsible_doctor_id !== (int) auth()->id()) {
            abort(403);
        }
        $this->selectedId = $id;
    }

    public function render(): View
    {
        Gate::authorize('doctor-schedule-view');
        $current = CarbonImmutable::parse($this->date, 'Asia/Manila');
        $start = match ($this->view) {
            'week' => $current->startOfWeek(CarbonImmutable::MONDAY),
            'month' => $current->startOfMonth()->startOfWeek(CarbonImmutable::MONDAY),
            default => $current->startOfDay(),
        };
        $end = match ($this->view) {
            'week' => $start->addDays(6)->endOfDay(),
            'month' => $current->endOfMonth()->endOfWeek(CarbonImmutable::SUNDAY),
            default => $current->endOfDay(),
        };
        if ($this->from !== '') {
            $start = CarbonImmutable::parse($this->from, 'Asia/Manila')->startOfDay();
        }
        if ($this->to !== '') {
            $end = CarbonImmutable::parse($this->to, 'Asia/Manila')->endOfDay();
        }

        $query = FollowUp::with(['patient', 'responsibleDoctor'])
            ->where('scheduled_at', '>=', $start->utc())
            ->where('scheduled_at', '<=', $end->utc())
            ->when(auth()->user()->role === 'Doctor', fn ($query) => $query->where('responsible_doctor_id', auth()->id()))
            ->when(auth()->user()->role !== 'Doctor' && $this->doctorId !== '', fn ($query) => $query->where('responsible_doctor_id', (int) $this->doctorId))
            ->when($this->status === 'Scheduled', fn ($query) => $query->where('status', 'Scheduled')->where('scheduled_at', '>=', now('UTC')))
            ->when($this->status === 'Completed', fn ($query) => $query->where('status', 'Completed'))
            ->when($this->status === 'Cancelled', fn ($query) => $query->where('status', 'Cancelled'))
            ->when($this->status === 'No Show', fn ($query) => $query->where(fn ($query) => $query->where('status', 'No Show')->orWhere(fn ($query) => $query->where('status', 'Scheduled')->where('scheduled_at', '<', now('UTC')))));

        $appointments = (clone $query)->orderBy('scheduled_at')->get();
        $selected = $this->selectedId ? FollowUp::with(['patient', 'responsibleDoctor'])->find($this->selectedId) : null;
        $doctors = auth()->user()->role !== 'Doctor'
            ? User::where('role', 'Doctor')->where('is_active', true)->orderBy('last_name')->get()
            : collect();
        $doctorTotals = auth()->user()->role !== 'Doctor'
            ? FollowUp::query()->where('scheduled_at', '>=', $start->utc())->where('scheduled_at', '<=', $end->utc())
                ->selectRaw('responsible_doctor_id, count(*) as total')->whereNotNull('responsible_doctor_id')
                ->groupBy('responsible_doctor_id')->pluck('total', 'responsible_doctor_id')
            : collect();

        $calendarDays = [];
        $cursor = $start;
        while ($cursor->lessThanOrEqualTo($end)) {
            $calendarDays[] = $cursor;
            $cursor = $cursor->addDay();
        }

        return view('livewire.doctor-schedule', compact('appointments', 'selected', 'doctors', 'doctorTotals', 'calendarDays', 'current', 'start', 'end'));
    }
}
