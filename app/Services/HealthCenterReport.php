<?php

namespace App\Services;

use App\Models\MedicalRecord;
use App\Models\PatientInformation;
use App\Models\Queue;
use App\Models\SurveillanceAlert;
use App\Models\SurveillanceClassification;
use App\Models\SurveillanceRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

class HealthCenterReport
{
    public const CHART_KEYS = ['activity', 'diagnoses', 'registrations', 'age', 'sex', 'symptoms', 'syndromes', 'cases'];

    /** @return array{from: string, to: string} */
    public function preset(string $period): array
    {
        $today = CarbonImmutable::now('Asia/Manila')->startOfDay();
        $start = match ($period) {
            'today' => $today,
            'week' => $today->startOfWeek(),
            'year' => $today->startOfYear(),
            default => $today->startOfMonth(),
        };

        return ['from' => $start->toDateString(), 'to' => $today->toDateString()];
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    public function range(string $from, string $to): array
    {
        Validator::make(compact('from', 'to'), [
            'from' => ['required', 'date_format:Y-m-d', 'before_or_equal:to'],
            'to' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('Asia/Manila')->toDateString()],
        ])->validate();
        $start = CarbonImmutable::parse($from, 'Asia/Manila')->startOfDay();
        $end = CarbonImmutable::parse($to, 'Asia/Manila')->startOfDay();
        Validator::make(['to' => $to], ['to' => ['before_or_equal:'.$start->addYears(10)->toDateString()]], ['to.before_or_equal' => 'Choose a date range of ten years or less.'])->validate();

        return [$start, $end];
    }

    /** @return array<string, mixed> */
    public function build(string $from, string $to): array
    {
        Gate::authorize('reports-view');
        [$start, $end] = $this->range($from, $to);
        $utcStart = $start->utc();
        $utcEnd = $end->addDay()->utc();
        $monthly = $start->diffInDays($end) > 62;
        $bucket = $monthly ? 'Y-m' : 'Y-m-d';
        $timeline = [];
        for ($date = $monthly ? $start->startOfMonth() : $start; $date <= $end; $date = $monthly ? $date->addMonth() : $date->addDay()) {
            $timeline[$date->format($bucket)] = 0;
        }
        $registrations = $visits = $consultations = $caseTrend = $timeline;
        $cohort = PatientInformation::query()->whereBetween('registration_date', [$from, $to]);
        $ageGroups = array_fill_keys([...array_keys(config('patient-registration.categories')), 'Unknown'], 0);
        $sexGroups = ['Male' => 0, 'Female' => 0, 'Other / not recorded' => 0];
        $ageService = app(PatientCategories::class);
        foreach ((clone $cohort)->selectRaw('birthdate, sex, COUNT(*) as aggregate')->groupBy('birthdate', 'sex')->cursor() as $group) {
            $age = $ageService->age($group->birthdate, $end);
            $category = 'Unknown';
            foreach ($ageService->choices() as $name => $limits) {
                if ($age !== null && $age >= $limits['min_age'] && $age <= $limits['max_age']) {
                    $category = $name;
                    break;
                }
            }
            $ageGroups[$category] += (int) $group->aggregate;
            $sex = match (strtolower(trim((string) $group->sex))) {
                'male' => 'Male', 'female' => 'Female', default => 'Other / not recorded'
            };
            $sexGroups[$sex] += (int) $group->aggregate;
        }
        foreach ((clone $cohort)->selectRaw('registration_date, COUNT(*) as aggregate')->groupBy('registration_date')->get() as $day) {
            $key = substr($day->registration_date, 0, $monthly ? 7 : 10);
            $registrations[$key] += (int) $day->aggregate;
        }
        $queues = Queue::query()->whereBetween('queue_date', [$from, $to]);
        $stages = (clone $queues)->selectRaw('status, COUNT(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status')->map(fn ($count): int => (int) $count)->all();
        foreach ((clone $queues)->selectRaw('queue_date, COUNT(*) as aggregate')->groupBy('queue_date')->get() as $day) {
            $visits[$day->queue_date->format($bucket)] += (int) $day->aggregate;
        }
        $diagnoses = $symptoms = $complaints = [];
        $recordCount = 0;
        $records = MedicalRecord::where('consultation_date', '>=', $from)->where('consultation_date', '<', $end->addDay()->toDateString())
            ->with(['symptoms', 'addendums' => fn ($query) => $query->where('addendum_type', 'correction')->where('status', 'approved')]);
        foreach ($records->lazyById(500, 'medical_record_id') as $record) {
            $recordCount++;
            $consultations[$record->consultation_date->format($bucket)]++;
            $this->increment($diagnoses, $record->effectiveValue('diagnosis'));
            $this->increment($complaints, $record->effectiveValue('chief_complaint'));
            $correctedSymptoms = $record->addendums->where('corrected_field', 'symptoms')->isNotEmpty();
            $names = $correctedSymptoms ? explode(',', (string) $record->effectiveValue('symptoms')) : $record->symptomNames();
            foreach (array_unique(array_map(trim(...), $names)) as $name) {
                $this->increment($symptoms, $name);
            }
        }
        $syndromes = [];
        $matchedEncounters = 0;
        $classified = SurveillanceClassification::query()->join('syndrome_categories', 'syndrome_categories.id', '=', 'surveillance_classifications.syndrome_category_id')
            ->where('matches', true)->where('occurred_at', '>=', $utcStart)->where('occurred_at', '<', $utcEnd)
            ->select('surveillance_classifications.id', 'occurred_at', 'syndrome_categories.name');
        foreach ($classified->cursor() as $case) {
            $matchedEncounters++;
            $this->increment($syndromes, $case->name);
            $caseTrend[$case->occurred_at->setTimezone('Asia/Manila')->format($bucket)]++;
        }
        $alerts = SurveillanceAlert::query()->whereRaw('COALESCE(detected_at, first_detected_at) >= ?', [$utcStart->toDateTimeString()])
            ->whereRaw('COALESCE(detected_at, first_detected_at) < ?', [$utcEnd->toDateTimeString()]);
        $alertStatuses = (clone $alerts)->selectRaw('status, COUNT(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status')->map(fn ($count): int => (int) $count)->all();
        $runs = SurveillanceRun::where('window_end', '>=', $utcStart)->where('window_end', '<', $utcEnd)
            ->withCount('results')->latest('window_end')->latest('id')->limit(10)->get()->map(fn ($run): array => [
                'id' => $run->id, 'date' => $run->window_end->timezone('Asia/Manila')->format('d M Y, h:i A'),
                'status' => $run->status, 'source' => $run->source, 'categories' => $run->results_count, 'eligible' => $run->eligible_cases,
            ])->all();
        $charts = [
            'activity' => $this->chart('Visits and general check-up trends', 'line', array_keys($timeline), [
                ['label' => 'Visits', 'data' => array_values($visits)], ['label' => 'Saved general check-ups', 'data' => array_values($consultations)],
            ], $monthly ? 'Monthly totals' : 'Daily totals'),
            'diagnoses' => $this->ranking('Commonly recorded diagnoses', $diagnoses, 'Top 10 exact diagnosis wordings'),
            'registrations' => $this->chart('Patient registration trends', 'line', array_keys($timeline), [['label' => 'Registered patients', 'data' => array_values($registrations)]], $monthly ? 'Monthly totals' : 'Daily totals'),
            'age' => $this->chart('Patient age categories', 'bar', array_keys($ageGroups), [['label' => 'Patients', 'data' => array_values($ageGroups)]], 'Registered in range; age at range end'),
            'sex' => $this->chart('Patient distribution by sex', 'doughnut', array_keys($sexGroups), [['label' => 'Patients', 'data' => array_values($sexGroups)]], 'Registered in range; recorded sex'),
            'symptoms' => $this->ranking('Most common symptoms', $symptoms, 'Top 10; each symptom counted once per general check-up'),
            'syndromes' => $this->ranking('Detected syndrome distribution', $syndromes, 'Top 10 categories by matching encounters'),
            'cases' => $this->chart('Syndromic encounter trends', 'line', array_keys($timeline), [['label' => 'Matching encounters', 'data' => array_values($caseTrend)]], 'Encounter-category matches, not illness episodes'),
        ];
        $summary = [
            'Registered patients' => array_sum($sexGroups), 'Saved general check-ups' => $recordCount,
            'Completed visits' => $stages['Completed'] ?? 0, 'Unique visiting patients' => (clone $queues)->distinct()->count('patient_id'),
            'Total visits' => array_sum($stages), 'Service days' => (clone $queues)->where('status', 'Completed')->distinct()->count('queue_date'),
            'Detected alerts' => array_sum($alertStatuses), 'Matching syndrome encounters' => $matchedEncounters,
        ];

        return [
            'from' => $from, 'to' => $to, 'rangeLabel' => $start->format('d M Y').' – '.$end->format('d M Y'),
            'generatedAt' => now('Asia/Manila')->format('d M Y, h:i A').' PHT',
            'allPatients' => PatientInformation::count(), 'summary' => $summary, 'charts' => $charts,
            'complaints' => $this->top($complaints), 'stages' => $stages, 'alertStatuses' => $alertStatuses, 'history' => $runs,
            'notes' => [
                'Patient statistics use registration date; age categories are calculated from birthdate at the selected range end. All-time registered patients is a separate lifetime count.',
                'Saved general check-ups use general check-up date and include historical saved records. Draft general check-ups are excluded. Approved correction addendums are applied to clinical wording. Rankings group exact wordings; blank values are omitted.',
                'Visits use queue date. Completed visits and service days reflect the current status of visits in that range; they may differ from saved general check-up counts.',
                'Syndrome statistics count saved matching encounter-category classifications by encounter time, including historical categories. Repeat visits are separate encounters; a general check-up may match multiple syndromes. These are not deduplicated illness episodes or confirmed diseases.',
                'Alerts use detection time (first detection for legacy alerts). Historical checks use monitoring-window end time. Overlapping 48-hour snapshots are never added together. All times use Asia/Manila; daily gaps are shown as zero.',
            ],
        ];
    }

    /** @param array<string, int> $counts */
    private function increment(array &$counts, mixed $value): void
    {
        $label = trim((string) $value);
        if ($label !== '') {
            $counts[$label] = ($counts[$label] ?? 0) + 1;
        }
    }

    /** @param array<string, int> $counts
     * @return array<string, int>
     */
    private function top(array $counts): array
    {
        arsort($counts, SORT_NUMERIC);

        return array_slice($counts, 0, 10, true);
    }

    /** @param array<string, int> $counts
     * @return array<string, mixed>
     */
    private function ranking(string $title, array $counts, string $subtitle): array
    {
        $top = $this->top($counts);

        return $this->chart($title, 'bar', array_keys($top), [['label' => 'Count', 'data' => array_values($top)]], $subtitle, true);
    }

    /** @param array<int, string> $labels
     * @param  array<int, array{label: string, data: array<int, int>}>  $datasets
     * @return array{title: string, type: string, labels: array<int, string>, datasets: array, subtitle: string, horizontal: bool}
     */
    private function chart(string $title, string $type, array $labels, array $datasets, string $subtitle, bool $horizontal = false): array
    {
        return compact('title', 'type', 'labels', 'datasets', 'subtitle', 'horizontal');
    }
}
