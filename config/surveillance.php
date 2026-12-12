<?php

return [
    'email' => [
        'enabled' => (bool) env('SEW_EMAIL_ENABLED', false),
        'recipient' => env('SEW_EMAIL_RECIPIENT', ''),
        'contact' => env('SEW_EMAIL_CONTACT', ''),
    ],
    'demo' => (bool) env('SURVEILLANCE_DEMO', false),
    'demo_password' => env('SURVEILLANCE_DEMO_PASSWORD'),
    'demo_notifications' => [
        'enabled' => (bool) env('SURVEILLANCE_DEMO_NOTIFICATIONS', false),
        'email' => env('SURVEILLANCE_DEMO_EMAIL', ''),
        'mobile' => env('SURVEILLANCE_DEMO_MOBILE', ''),
    ],
    'test_mode' => (bool) env('SURVEILLANCE_TEST_MODE', false),
    /** Initial software-testing minimum; requires local clinical validation. */
    'minimum_case_threshold' => 10,
    /**
     * Upper-tail probabilities after the existing per-run Bonferroni correction.
     * These development presets do not control false positives across future runs.
     */
    'sensitivities' => [
        'low' => ['label' => 'Low Sensitivity', 'alpha' => 0.001, 'watch_alpha' => 0.01],
        'balanced' => ['label' => 'Balanced (Recommended)', 'alpha' => 0.01, 'watch_alpha' => 0.05],
        'high' => ['label' => 'High Sensitivity', 'alpha' => 0.05, 'watch_alpha' => 0.1],
    ],
    'defaults' => [
        'category_thresholds' => [],
        'settings_reviewed' => false,
        'window_hours' => 48,
        'baseline_weeks' => 12,
        'minimum_periods' => 8,
        'minimum_attendance' => 5,
        'minimum_coverage' => 0.8,
        'episode_gap_hours' => 72,
        'alpha' => 0.01,
        'watch_alpha' => 0.05,
        'overdispersion_ratio' => 1.5,
        'frequency_minutes' => 5,
    ],
];
