<?php

namespace App\Http\Controllers;

use App\Services\HealthCenterReport;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ReportExportController extends Controller
{
    public function print(Request $request, HealthCenterReport $reports): Response
    {
        return $this->privateResponse(response()->view('reports.print', ['report' => $this->data($request, $reports), 'pdf' => false]));
    }

    public function download(Request $request, HealthCenterReport $reports): Response
    {
        $report = $this->data($request, $reports);
        $document = Pdf::loadView('reports.print', ['report' => $report, 'pdf' => true])->setPaper('a4')
            ->setOption('isRemoteEnabled', false)->setOption('isPhpEnabled', false);

        return $this->privateResponse($document->download('health-center-'.($report['individualChart'] ?? 'report').'-'.$report['from'].'-to-'.$report['to'].'.pdf'));
    }

    /** @return array<string, mixed> */
    private function data(Request $request, HealthCenterReport $reports): array
    {
        Gate::authorize('reports-view');
        $validated = $request->validate(['from' => ['required', 'string'], 'to' => ['required', 'string'], 'chart' => ['nullable', 'string', Rule::in(HealthCenterReport::CHART_KEYS)]]);

        $report = $reports->build($validated['from'], $validated['to']);
        if (isset($validated['chart'])) {
            $key = $validated['chart'];
            $report['individualChart'] = $key;
            $report['title'] = $report['charts'][$key]['title'];
            $report['charts'] = [$key => $report['charts'][$key]];
            $report['notes'] = match ($key) {
                'age', 'sex', 'registrations' => [$report['notes'][0]],
                'diagnoses', 'symptoms' => [$report['notes'][1]],
                'activity' => [$report['notes'][1], $report['notes'][2]],
                default => [$report['notes'][3], $report['notes'][4]],
            };
        }

        return $report;
    }

    private function privateResponse(Response $response): Response
    {
        return $response->header('Cache-Control', 'private, no-store, max-age=0')
            ->header('X-Content-Type-Options', 'nosniff')->header('Referrer-Policy', 'no-referrer');
    }
}
