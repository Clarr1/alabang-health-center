# SEW email notifications

Admin and active Doctor users can open Syndromic Surveillance > Alert Queue > Investigate, choose Send Alert, review the selected saved alert and recipient, and confirm. Staff cannot view investigations or send email. There is no automatic notification on detection or page refresh. Resending or retrying a confirmed failure requires a new confirmation and creates a separate history entry. Pending, Processing, and Uncertain outcomes block additional sends to the same recipient.

## Configure every environment

Keep secrets in the deployment environment, never source control:

~~~dotenv
RESEND_API_KEY=
MAIL_FROM_ADDRESS=
MAIL_FROM_NAME="Alabang Health Center"
SEW_EMAIL_ENABLED=false
SEW_EMAIL_RECIPIENT=
SEW_EMAIL_CONTACT=
~~~

Supply the actual Resend API key, a sender address on a verified Resend sending domain, and the official City Health Office recipient verified by authorized personnel. SEW_EMAIL_CONTACT is optional official contact information. Enable SEW_EMAIL_ENABLED only after completing configuration. No official recipient has been invented. SEW explicitly uses the resend mailer, so the default MAIL_MAILER may stay unchanged for unrelated application mail. Set MAIL_MAILER=resend only if all application mail should use Resend.

Apply the additive migration using php artisan migrate --no-interaction, then clear cached configuration using php artisan config:clear (or rebuild production config cache). Run php artisan surveillance:email-check. It initializes the installed integration and makes only a read-only authenticated domains request. It never sends email or prints credentials. A sending-only key may reject domain reads: verify its permissions and the sender domain in Resend before enabling. The command checks the returned domain-list page; a paginated account may require checking subsequent pages in the dashboard.

Read-only verification on 6 December 2026 after the local configuration update confirmed that Laravel loaded the API key, the integration initialized, and Resend accepted the authenticated domains request. The account returned no sending domains. The original Gmail sender could not be verified. For the subsequently requested personal-recipient test setup, the ignored local .env now retains the personal recipient in SEW_EMAIL_RECIPIENT and uses MAIL_FROM_ADDRESS=onboarding@resend.dev. SEW email is enabled locally, but no test send is authorized yet. No real email was sent.

## Queue and status

Keep the existing scheduler running and start a dedicated database worker:

~~~sh
php artisan queue:work database --queue=surveillance-email --sleep=3 --tries=1 --timeout=60
~~~

Restart long-running workers when deploying. Stop the obsolete surveillance-sms worker. Keep unrelated follow-up workers and the scheduled surveillance detection command running.

The additive migration adds nullable longText email_notifications to surveillance_alerts. Laravel encrypts the attempt map, preserving separate tokens, alert reference, aggregate snapshot, recipient, subject, user, timestamps, provider ID, status, and sanitized failure. Preserve APP_KEY. Legacy SMS fields remain unchanged. Generic model audit logging excludes encrypted payloads; an explicit audit entry links each manual request to its attempt and alert.

The job atomically claims Pending attempts before contacting Resend and uses the installed resend-laravel transport's Resend-Idempotency-Key header. One job attempt is allowed. Confirmed rejections are Failed and can be retried manually. Network interruptions, unknown errors, or interrupted workers become Uncertain and are never automatically resent. Review the Resend dashboard and reconcile the original attempt with an administrator before any further send. If the original email exists, preserve its ID and actual acceptance/delivery result; only mark it Failed after confirming it was not submitted. Database maintenance must retain the original attempt and audit the administrative correction. Do not blindly retry uncertain requests; Resend's idempotency retention is 24 hours.

Pending attempts remain visible if a worker is stopped; start the worker to process them. Queue dispatch failures are recorded as Failed. A hard worker interruption during submission is detected by the scheduled status command after five minutes.

Accepted means API submission succeeded; it does not mean Delivered. The existing scheduler runs php artisan surveillance:email-status every five minutes, using read-only GET email status requests for accepted attempts up to seven days old. It also detects abandoned Processing attempts. Delivered, opened, or clicked provider events confirm delivery; bounced, failed, suppressed, or complained events are failures. Provider read failures leave acceptance unchanged. No webhook endpoint or webhook secret is required. Read permissions are needed for delivery reconciliation; sending-only keys can leave accepted emails unconfirmed. Older attempts can be investigated in the Resend dashboard.

API references: [idempotency](https://resend.com/changelog/idempotency-keys), [email status retrieval](https://resend.com/docs/api-reference/emails/retrieve-email), [domains](https://resend.com/docs/api-reference/domains/list-domains).

## Privacy and checks

The branded email includes only the saved alert's reference, syndrome, classification, aggregate counts/baseline/threshold, 48-hour detection period, detection time, investigation status, fixed location, optional official contact, and a disclaimer that this does not confirm an outbreak. Patient case lists and free-text investigation notes are excluded.

Run the affected tests:

~~~sh
php artisan test --compact tests/Feature/SurveillanceEmailTest.php tests/Feature/SurveillanceSmsTest.php tests/Feature/SyndromicSurveillanceTest.php tests/Feature/FollowUpsTest.php
~~~

Automated tests fake provider responses and never send real email. A real send must be explicitly initiated from the investigation confirmation after configuration is verified. This task does not deploy the application or reset the database.

## Implementation inventory and verification

Added:

- app/Services/SurveillanceEmail.php: configuration checks, aggregate snapshots, confirmation validation, atomic duplicate protection, encrypted attempt history, audit linkage.
- app/Jobs/SendSurveillanceEmail.php: dedicated database queue job, one atomic claim, Resend submission, sanitized outcomes, interrupted-worker handling.
- app/Mail/SurveillanceAlertMail.php and resources/views/mail/surveillance-alert.blade.php: branded aggregate email and Resend idempotency header.
- app/Console/Commands/VerifySurveillanceEmail.php: read-only credential and sender-domain verification.
- app/Console/Commands/ReconcileSurveillanceEmail.php: read-only delivery polling and stale Processing detection.
- database/migrations/2026_12_06_052943_add_email_notifications_to_surveillance_alerts_table.php: nullable encrypted-history storage, applied locally. No new tables.
- tests/Feature/SurveillanceEmailTest.php: permissions, selected-alert confirmation, resends, stale confirmation, double submission, credential/configuration failure, actual mail transport with mocked SDK transport, privacy, encryption, and delivery status.
- SEW_EMAIL_NOTIFICATIONS.md: environment and deployment instructions, verification results, file inventory.

Updated:

- app/Livewire/SyndromicSurveillance.php and resources/views/livewire/syndromic-surveillance.blade.php: selected-alert Send Alert action, existing modal component, explicit resend confirmation, history with user and timestamps.
- app/Livewire/DetectionSettings.php and resources/views/livewire/detection-settings.blade.php: retired SMS controls replaced with email configuration summary.
- app/Models/SurveillanceAlert.php: removed automatic SMS enqueue; encrypted and hidden email history. Existing explanation enqueue remains.
- app/Providers/AppServiceProvider.php: surveillance-notify gate for active Admin and Doctor accounts.
- app/Services/AuditLogger.php: excludes email payload from generic audit serialization.
- app/Services/SurveillanceSms.php, app/Jobs/SendSurveillanceSms.php, app/Jobs/RefreshSurveillanceSms.php, app/Console/Commands/DispatchSurveillanceSms.php: inert compatibility boundaries for old callers and queued jobs.
- routes/console.php: removed SEW SMS scheduling; added read-only email status scheduling. Detection and follow-up schedules retained.
- config/mail.php, config/surveillance.php, .env.example: sender-name default and environment configuration. Local ignored .env received blank missing placeholders and the sender display name before the user supplied updated credentials; no secret is committed.
- tests/Feature/SurveillanceSmsTest.php and tests/Feature/SyndromicSurveillanceTest.php: disabled legacy SMS coverage and detection regression expectations.
- README.md and SMS_NOTIFICATIONS.md: current email workflow and retirement guidance.

Pre-existing composer.json and composer.lock changes providing resend/resend-laravel 1.7.0 were retained untouched. No dependencies were added or changed during this work. Statistical detection engine source was not changed.

Verification: 149 passing tests across SurveillanceEmailTest, SurveillanceSmsTest, SyndromicSurveillanceTest, FollowUpsTest, RoleAccessTest, and ScheduledSurveillanceTest (956 assertions across those runs). A final focused email/SMS rerun passed all 26 tests and 114 assertions. Pint, npm.cmd run build, and git diff --check passed. The migration ran successfully locally. Authenticated GET /domains accepted the configured key and returned no domains. No real email was sent; real submission and mailbox delivery remain untested until sender and recipient configuration is complete. Browser interaction was not manually exercised; Livewire rendering and action boundaries are covered by tests. The complete suite remains a separate check: php artisan test --compact.

## Temporary personal-recipient testing

Keep the personal test recipient only in the ignored local .env using SEW_EMAIL_RECIPIENT. Use MAIL_FROM_ADDRESS=onboarding@resend.dev and MAIL_FROM_NAME="Alabang Health Center" until a custom sending domain is verified. Resend allows its shared testing sender to email only the address associated with the Resend account. A successful read-only domains request verifies the API key, but does not establish that the configured recipient owns that account. Confirm that association before explicitly approving a test send. Configuration verification never sends email.

For production, replace MAIL_FROM_ADDRESS with an address on the verified health-center sending domain and SEW_EMAIL_RECIPIENT with the authorized official CHO address. Clear or rebuild Laravel configuration cache afterward and restart any long-running email workers. Recipient selection remains environment-driven; personal addresses are not stored in source code or .env.example. See [Resend testing sender restrictions](https://resend.com/docs/knowledge-base/403-error-resend-dev-domain).
