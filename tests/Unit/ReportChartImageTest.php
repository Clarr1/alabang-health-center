<?php

use App\Services\ReportChartImage;

it('renders well formed charts with escaped clinical labels', function (string $type, bool $horizontal) {
    $label = '<script>alert("x")</script> & assessment';
    $uri = (new ReportChartImage)->dataUri([
        'type' => $type, 'horizontal' => $horizontal,
        'labels' => [$label, 'Other'],
        'datasets' => [['label' => $label, 'data' => [3, 1]]],
    ]);
    $svg = base64_decode(substr($uri, strlen('data:image/svg+xml;base64,')), true);
    $document = new DOMDocument;
    expect($document->loadXML($svg))->toBeTrue()
        ->and($document->getElementsByTagName('script')->length)->toBe(0)
        ->and($document->getElementsByTagName('text')->length)->toBeGreaterThan(0)
        ->and($svg)->not->toContain('NaN', 'INF');
})->with([['line', false], ['bar', false], ['bar', true], ['doughnut', false]]);

it('handles missing and zero valued chart data without dividing by zero', function (string $type, array $labels, array $values) {
    $uri = (new ReportChartImage)->dataUri([
        'type' => $type, 'horizontal' => false, 'labels' => $labels,
        'datasets' => [['label' => 'Patients', 'data' => $values]],
    ]);
    $svg = base64_decode(substr($uri, strlen('data:image/svg+xml;base64,')), true);
    $document = new DOMDocument;
    expect($document->loadXML($svg))->toBeTrue()->and($svg)->not->toContain('NaN', 'INF');
    if ($type === 'doughnut' || $labels === []) {
        expect($svg)->toContain('No records in this date range.');
    }
})->with([['bar', [], []], ['line', ['2026-11-30'], [0]], ['doughnut', ['Male', 'Female'], [0, 0]]]);

it('renders a complete ring when all patients belong to one category', function () {
    $uri = (new ReportChartImage)->dataUri([
        'type' => 'doughnut', 'horizontal' => false, 'labels' => ['Male', 'Female'],
        'datasets' => [['label' => 'Patients', 'data' => [4, 0]]],
    ]);
    $svg = base64_decode(substr($uri, strlen('data:image/svg+xml;base64,')), true);
    $document = new DOMDocument;
    $document->loadXML($svg);
    expect($document->getElementsByTagName('circle')->length)->toBe(1)
        ->and($svg)->toContain('Male: 4 (100%)', 'Female: 0 (0%)');
});
