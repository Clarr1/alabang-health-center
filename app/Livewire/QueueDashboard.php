<?php

namespace App\Livewire;

use App\Models\FollowUp;
use App\Models\Queue;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

class QueueDashboard extends Component
{
    public function render(): View
    {
        Gate::authorize('queue-view');
        $counts = Queue::whereDate('queue_date', now('Asia/Manila')->toDateString())
            ->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $statistics = [
            'Total Patients Queued Today' => $counts->sum(),
            'Waiting Patients' => $counts->get('Waiting', 0),
            'Patients Called' => $counts->get('Called', 0),
            'Patients Undergoing Vital Signs' => $counts->get('Vital Signs', 0),
            'Patients Ready for Consultation' => $counts->get('Ready for Consultation', 0),
            'Patients In Consultation' => $counts->get('In Consultation', 0),
            'Completed Patients' => $counts->get('Completed', 0),
        ];

        $servingQueues = Queue::query()->with('patient')
            ->whereDate('queue_date', now('Asia/Manila')->toDateString())
            ->whereIn('status', ['Called', 'Vital Signs', 'In Consultation'])
            ->orderBy('queue_number')->get();
        $assessmentQueues = $servingQueues->whereIn('status', ['Called', 'Vital Signs'])->values();
        $consultationQueues = $servingQueues->where('status', 'In Consultation')->values();
        $currentQueues = Queue::query()->with('patient')
            ->whereDate('queue_date', now('Asia/Manila')->toDateString())
            ->whereIn('status', ['Waiting', 'Called', 'Vital Signs', 'Ready for Consultation'])
            ->orderBy('queue_number')
            ->limit(4)
            ->get();

        $todayStart = now('Asia/Manila')->startOfDay()->utc();
        $todayEnd = now('Asia/Manila')->endOfDay()->utc();
        $followUpsTodayQuery = FollowUp::with(['patient', 'messages'])
            ->where('status', 'Scheduled')
            ->whereBetween('scheduled_at', [$todayStart, $todayEnd])
            ->orderBy('scheduled_at');
        $followUpsTodayCount = (clone $followUpsTodayQuery)->count();
        $followUpsToday = (clone $followUpsTodayQuery)->limit(4)->get();
        $deliveredSmsCount = $followUpsTodayQuery->get()->sum(
            fn (FollowUp $followUp): int => $followUp->messages->where('status', 'Delivered')->count()
        );

        return view('livewire.queue-dashboard', compact(
            'statistics',
            'assessmentQueues',
            'consultationQueues',
            'currentQueues',
            'followUpsToday',
            'followUpsTodayCount',
            'deliveredSmsCount',
        ));
    }
}
