<?php

namespace App\Livewire;

use App\Models\AuditLog;
use App\Models\FollowUp;
use App\Models\PatientInformation;
use App\Models\Queue;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('layouts.app')]
#[Title('Admin Dashboard')]
class AdminDashboard extends Component
{
    public string $search = '';

    public string $recordStatus = 'Active';

    public function render(): View
    {
        Gate::authorize('manage-accounts');

        $today = now('Asia/Manila');
        $queueCounts = Queue::query()->whereDate('queue_date', $today->toDateString())
            ->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $followUps = FollowUp::query()->where('status', 'Scheduled')
            ->whereBetween('scheduled_at', [$today->copy()->startOfDay()->utc(), $today->copy()->endOfDay()->utc()]);
        $statistics = [
            'arrivals' => $queueCounts->sum(),
            'completed' => $queueCounts->get('Completed', 0),
            'waiting' => $queueCounts->get('Waiting', 0) + $queueCounts->get('Ready for Consultation', 0),
            'assessment' => $queueCounts->get('Called', 0) + $queueCounts->get('Vital Signs', 0),
            'consultation' => $queueCounts->get('In Consultation', 0),
            'followUps' => (clone $followUps)->count(),
            'delivered' => (clone $followUps)->whereHas('messages', fn (Builder $query): Builder => $query->where('status', 'Delivered'))->count(),
            'activeStaff' => User::query()->where('is_active', true)->count(),
            'totalStaff' => User::query()->count(),
        ];
        $search = mb_substr(trim($this->search), 0, 255);
        $patients = PatientInformation::query()
            ->withMax('vitalSigns', 'recorded_at')
            ->withMax('medicalRecords', 'consultation_date')
            ->when($this->recordStatus !== '', fn (Builder $query): Builder => $query->where('status', $this->recordStatus))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('patient_id', 'like', "%{$search}%")
                        ->orWhere(function (Builder $query) use ($search): void {
                            foreach (preg_split('/\s+/u', $search, -1, PREG_SPLIT_NO_EMPTY) as $namePart) {
                                $query->where(function (Builder $query) use ($namePart): void {
                                    $query->where('first_name', 'like', "%{$namePart}%")
                                        ->orWhere('middle_name', 'like', "%{$namePart}%")
                                        ->orWhere('last_name', 'like', "%{$namePart}%");
                                });
                            }
                        });
                });
            })
            ->latest('patient_id')->limit(3)->get();
        $recordStatuses = PatientInformation::query()->whereNotNull('status')->where('status', '!=', '')
            ->distinct()->orderBy('status')->pluck('status');
        $recentActivity = AuditLog::query()->with('user')->latest('created_at')->latest('id')->limit(3)->get();

        return view('livewire.admin-dashboard', compact('statistics', 'patients', 'recordStatuses', 'recentActivity', 'today'));
    }
}
