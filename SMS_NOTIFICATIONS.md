# Syndromic early warning SMS notifications

## Provider and diagnosis

This integration reuses `App\Services\TextBee`, the existing Android/SIM gateway used by follow-ups. No new dependency or SMS provider was introduced. The API and payload match the current official documentation:

- https://textbee.dev/docs/sending-sms/sending-sms
- https://textbee.dev/docs/sending-sms/delivery-status
- https://textbee.dev/docs/devices

The read-only device check on 30 November 2026 accepted the configured credentials, found the configured gateway enabled, and reported a recent heartbeat. No test SMS or CHO SMS was sent during implementation. No persisted Failed/Uncertain follow-up notification was found by that diagnostic, so the cause of the earlier delivery failure cannot be established from retained failure history. SIM balance, SMS permissions, carrier service and actual handset delivery still require a controlled test.

Issues addressed: the previous delivery parser did not distinguish `sent` from API acceptance; the device check only inspected `enabled`, without heartbeat/network checks or useful credential/device error distinctions. Surveillance now distinguishes Submitted, Sent and Delivered, and checks device health before sending. Follow-up delivery parsing retains its previous status behavior through an optional argument. HTTP response bodies, API keys and patient records are never written to notification history or diagnostic output.

## Files and database

- `app/Services/SurveillanceSms.php`: aggregate message formatting, encrypted settings, activation verification, initial notification reservation, controlled testing and audited retries.
- `app/Services/TextBee.php`: shared provider diagnostics, timeouts and safe outcomes; opt-in Sent status for surveillance.
- `app/Jobs/SendSurveillanceSms.php` and `RefreshSurveillanceSms.php`: background send and delivery checks.
- `app/Console/Commands/DispatchSurveillanceSms.php` and `routes/console.php`: durable pending dispatch, interrupted-worker recovery and delivery reconciliation.
- `app/Models/SurveillanceAlert.php`: alert-creation hook with after-commit queue dispatch and encrypted notification cast, hidden from model serialization.
- `app/Models/SurveillanceSetting.php`: encrypted SMS settings, separate from statistical configuration and hidden from serialization.
- `app/Livewire/DetectionSettings.php` and its Blade view: existing Admin settings page, masked paginated history, test controls and retry action.
- `app/Services/AuditLogger.php`: excludes encrypted SMS payload/settings from generic model audit details. Explicit Admin configuration/test/retry events use the existing encrypted Audit Log with masked numbers.
- `tests/Feature/SurveillanceSmsTest.php` and `SyndromicSurveillanceTest.php`: regression coverage.

Migration `2026_11_30_142630_add_sms_notifications_to_surveillance_tables.php` adds encrypted `sms` text to the existing settings table, and `sms_status`, indexed `sms_due_at`, and encrypted `sms_notification` text to existing alerts. No new notification table, model or surveillance alert is created. Preserve APP_KEY to retain access to encrypted history/settings. The migration does not enable sending or backfill historical SMS.

## Configuration and background processes

Keep credentials in the server environment:

```dotenv
QUEUE_CONNECTION=database
TEXTBEE_ENABLED=true
TEXTBEE_API_KEY=your-server-side-api-key
TEXTBEE_DEVICE_ID=your-registered-android-device-id
TEXTBEE_BASE_URL=https://api.textbee.dev/api/v1
```

No CHO number is stored in source or environment defaults. SMS settings default to disabled and Test mode. An enabled follow-up TextBee integration does not automatically enable surveillance SMS.

Install the migration and refresh cached configuration when deploying:

```sh
php artisan migrate --no-interaction
php artisan config:cache
php artisan queue:restart
```

For local development, use separate terminals:

```sh
php artisan schedule:work
php artisan queue:work database --queue=surveillance-sms --sleep=3 --tries=3 --timeout=60
```

For production, run the same worker under your existing process supervisor with automatic restart and a graceful stop allowance greater than 60 seconds. Run `php artisan schedule:run` every minute through the deployment scheduler/cron. Keep the database queue's `retry_after` greater than the worker timeout (the existing database default is 90 seconds). Run only one scheduler per application, with shared database/cache for multiple servers. Other application queues, including `ai-explanations` and follow-up jobs, keep their own workers.

Read-only diagnosis, without sending:

```sh
php artisan surveillance:sms --check --no-interaction
```

## Automatic notification and duplicates

Completed eligible consultations are picked up by the existing scheduled `surveillance:detect --scheduled` workflow at its configured detection interval. The original classification, statistical calculations, historical baseline, rolling 48 hours and Barangay Alabang scope are unchanged. Dashboard refreshes do not send or enqueue SMS.

A newly committed engine alert reserves one notification on that alert's existing row. It must have an Alert or Signal outcome, an observed count above expected, and adjusted probability meeting the saved run's alpha. Signal is the existing statistically significant below-minimum safeguard. Minimum cases alone, Watch, Normal and Insufficient Data never qualify. Existing eligibility rules continue excluding draft/cancelled/incomplete and otherwise invalid consultations.

SMS enqueueing is independent of the existing explanatory AI job. SMS and AI do not calculate detection results. Provider failures cannot change alert status or roll back a completed detection.

The alert's existing fingerprint/overlap rules prevent repeated alerts. A transaction and row lock reserve its sole initial notification. A separate durable Processing claim prevents duplicate/overlapping jobs from making another send. Updating or reviewing an alert does not create another notification. Messages contain only the saved syndrome, observed and expected counts, actual detection window in Asia/Manila, location and signal level. They include the early-warning disclaimer and no patient-level data. Category text is sanitized and capped at 100 characters; TextBee/Android handles multipart SMS as documented by the provider. Verify multipart delivery and SIM billing during the controlled test.

Pending queue insertion failures are recovered by `surveillance:sms` every minute. Device-check connection failures, stale heartbeat/network failures and send HTTP 429 are safe to retry because no send was accepted. Automatic attempts are capped at three, deferred by 60/300/900 seconds and scheduler granularity. Permanent rejections become Failed. Send timeouts, HTTP 5xx responses and malformed success responses are Uncertain, since a send might already have happened; they are never resent automatically. An interrupted Processing claim becomes Uncertain after five minutes. Do not retry ambiguous outcomes through `queue:retry`; inspect TextBee history first.

Submitted means the API returned a verified batch ID. Delivery reconciliation polls that batch/recipient every five minutes, for at most 576 checks (about 48 hours). Sent requires the phone's sent report. Delivered requires the carrier's delivered report. Confirmation timestamps reflect when this application first observed those reports, not an invented provider send time. Carrier delivery reports may never arrive; Sent remains Sent. Exhausted checks retain history and the last known state without resending.

## Admin setup and safe testing

1. Open **Syndromic Surveillance > Detection Settings** as an active Admin.
2. Enter the official CHO number and a different, authorized test number in `+639XXXXXXXXX` format. Save enabled **Test** mode. Test mode cannot target the configured CHO number. The Admin must ensure the designated test number is authorized and is not an unverified CHO number under another label.
3. Use **Check provider and device (no SMS)**. Keep the Android phone online, its gateway enabled, SMS permissions granted, SIM service/credit available, and battery restrictions disabled as appropriate.
4. For a controlled send, select an existing significant alert with no previous SMS and use **Queue SMS to test recipient**. This uses actual saved aggregate values and consumes that alert's initial notification. If a new alert was recorded as Failed while SMS was disabled, use its Admin-only **Retry failed SMS** action after saving Test mode. Do not create synthetic clinical records in the live database just to produce a test alert. If no qualifying alert exists, wait for one; the fictional detection preview never sends SMS.
5. Run the worker and scheduler, then refresh SMS notification history. Verify the test handset received the complete multipart message. Submitted alone does not prove sending. Preserve Failed/Uncertain history for investigation. A confirmed Failed, never-sent message can be retried; Sent, Delivered, Submitted, Processing and Uncertain cannot.
6. Before Operational mode, obtain authorized personnel's verification of the official CHO number and permission to send operational warnings. A Sent/Delivered Test notification from the current credentials/device/base URL and designated test number within seven days is required. Check the authorization box and save Operational mode. A fresh device check must pass. Provider configuration changes invalidate the saved verification and suppress sending until testing/activation is repeated.
7. New qualifying alerts now queue to CHO. Existing alerts are not automatically replayed. Disabling SMS or changing the recipient/mode/provider suppresses mismatched queued sends for Admin review. No escalation resends are implemented.

Only active Admin can access these settings/history/actions. History masks recipient numbers, retains messages and failure outcomes, and supports pagination. Recipient changes, controlled tests and retries appear in the existing Audit Log. Livewire rechecks authorization on each action.

## Verification

```sh
php artisan test --compact tests/Feature/SurveillanceSmsTest.php tests/Feature/SyndromicSurveillanceTest.php tests/Feature/FollowUpsTest.php tests/Feature/DetectionSettingsTest.php tests/Feature/SurveillanceThresholdTest.php tests/Feature/SurveillanceMigrationTest.php tests/Feature/AlertExplanationTest.php tests/Feature/AuditLogsTest.php
```

Automated tests fake HTTP and queues. They cover significant and ordinary detection, duplicate claims/reentrant jobs, invalid numbers, permission boundaries, test/operational verification, retries, timeout ambiguity, offline-device deferral, worker interruption, encryption, rendering and rollback. They do not prove a live SIM or handset delivery. Real CHO notifications must remain disabled until the authorized controlled test and verification above are completed.
