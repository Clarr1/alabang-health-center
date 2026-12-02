<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

In addition, [Laracasts](https://laracasts.com) contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

You can also watch bite-sized lessons with real-world projects on [Laravel Learn](https://laravel.com/learn), where you will be guided through building a Laravel application from scratch while learning PHP fundamentals.

## Agentic Development

Laravel's predictable structure and conventions make it ideal for AI coding agents like Claude Code, Cursor, and GitHub Copilot. Install [Laravel Boost](https://laravel.com/docs/ai) to supercharge your AI workflow:

```bash
composer require laravel/boost --dev

php artisan boost:install
```

Boost provides your agent 15+ tools and skills that help agents build Laravel applications while following best practices.

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).

## Syndromic surveillance (development)

The dedicated **Syndromic Surveillance** page monitors verified residents of Barangay Alabang, Muntinlupa City. It stores signals for internal review. It does not diagnose disease, certify clinical rules, or confirm outbreaks. Admin can enable queued CHO SMS notifications for new statistically significant alerts; see [SMS notification setup](SMS_NOTIFICATIONS.md). SMS is disabled by default and requires verified configuration.

### Setup

Use the existing PHP 8.4 / Laravel 13 / Livewire 3 installation; no new dependencies are required.

```sh
php artisan migrate --no-interaction
npm run build
```

The migration is additive. Existing prototype surveillance alerts and audit events are reused and preserved; old alerts are shown read only to reviewers and excluded from new calculations. Existing intake/model/delivery tables are left intact. Legacy intake records marked synthetic are excluded; free-text-trained model artifacts are not approved structured-symptom definitions and are not imported. Existing residence values become **Unverified** and historical encounter timestamps remain untouched. In patient registration/editing, authorized staff must explicitly confirm **Barangay Alabang, Muntinlupa City** against the patient's address. Unknown and outside-scope residences are excluded. Address changes invalidate an unchanged residence verification; save and verify the updated address before including the patient again. Verification time and account are recorded. No address keyword inference is used.

Administrators create syndrome definitions under **Definitions & settings**, selecting existing structured symptoms and the minimum number of distinct matches. A doctor or authorized administrator reviews and approves each version. An explicit historical application date permits backfilling only previously unclassified encounters. Chief complaints, custom free text, and diagnosis wording are not classification inputs. The doctor's diagnosis remains unchanged; the existing application has no separate suspected/probable/confirmed diagnosis field.

Optional category names can be installed with `php artisan db:seed --class=SyndromeCategorySeeder --no-interaction`. They are inactive and have no mappings or approvals. This seeder creates no patient data and is not run automatically.

Administrators must separately review the statistical configuration for development testing. Until then results are **Insufficient Data**. The shipped thresholds, baseline length, episode gap, coverage requirements, and matching algorithm require local clinical/statistical validation before operational use; saving test settings is not that validation.

### Automated and manual execution

Configure the system scheduler to invoke the following from the project directory every minute:

```sh
php artisan schedule:run
```

On Windows, create a recurring Task Scheduler task invoking `php.exe` with `artisan schedule:run` and set this project as its working directory. For local testing, `php artisan schedule:work` keeps the scheduler running. Herd already serves the website; do not start an additional HTTP server.

The scheduled `surveillance:detect --scheduled` command checks the database-configured detection interval (60 minutes by default), with scheduler and shared cache locks preventing overlap. The cache backend must be persistent and shared across scheduler/application processes; use the project's database or Redis cache in deployment. Do not use an array cache outside tests. A detection lock expires after 60 minutes; configure execution limits below that duration. Failed runs retain an error record and report details to the application log; related results, classifications, and alerts roll back atomically. Investigate failures and retry; no operations are silently discarded.

The scheduled task performs detection synchronously. SMS notifications require the dedicated database queue worker described in [SMS notification setup](SMS_NOTIFICATIONS.md). Existing follow-up queue workers remain separate. A manually initiated CLI evaluation is available with `php artisan surveillance:detect` (logged as **Console**); administrators can also use **Run manual detection** (logged as **Manual**, including the initiating account). Scheduled runs are logged as **Scheduled**. Repeated page visits do not run detection.

### Data and model assumptions

- New completed consultations receive a UTC encounter timestamp in the existing queue transaction. A precise timestamp is assigned only when the Manila consultation date matches the visit. Backdated clinical entries remain supported; records with no reliable encounter time are excluded from surveillance. Legacy records qualify only when `created_at` reliably agrees with their Manila consultation date. Missing/contradictory timestamps, missing or mismatched vital-sign relationships, canceled/incomplete queues, invalid diagnoses, unverified residence, and records at or beyond the window end are excluded. Records without structured symptoms do not become syndrome cases and reduce coverage.
- Each consultation/category is classified once, including nonmatches. The snapshot preserves symptom names/IDs, approved rule version, approval identity, and encounter time. Category deactivation stops new classification and detection. Rule changes create immutable new versions; past classifications are not rewritten. Detection uses only the currently approved version, so changed definitions must accumulate sufficient comparable history again. Reliable unclassified historical records may be classified when the approved application date covers them.
- Counts represent illness episodes per patient and syndrome. Consecutive matching encounters separated by less than the configurable gap (72 hours by default) remain one episode; the first encounter timestamps that episode. Exactly the configured gap begins another episode. The same patient may contribute to different syndromes. This is a configurable operational approximation; explicit illness-onset/episode identifiers are not present in the source system. Healthcare personnel must validate this approximation locally.
- The default monitoring interval is `[end - 48 hours, end)`, evaluated at minute precision. Historical windows have identical duration and weekday/time, shifted by whole weeks, and never overlap the current window. The lookback is 12 weeks, requiring at least eight reliable historical periods by default. Missing or low-attendance periods are not inserted as zero observations. Every accepted period must meet minimum encounter attendance and structured classification coverage (defaults five encounters and 80%). Current coverage must also pass. All-zero historical syndrome counts return **Insufficient Data**, avoiding an unjustifiably certain zero-rate model.
- Expected count is the historical syndrome episode rate per eligible encounter multiplied by current eligible encounter attendance. Attendance counts encounters while the numerator counts illness episodes; changes in repeat-visit patterns can affect this approximation. The model assumes a reasonably stable rate across comparable periods. For lookbacks below 60 weeks, only recent weekday effects are considered; annual seasonality cannot be estimated. At 60–104 weeks, comparable weekdays are additionally restricted to within 45 calendar days of the current annual season. This simple seasonal approach and attendance adjustment require local validation and do not model long-term trends or population changes.
- Poisson upper-tail probability is `P(X >= observed)`. A Pearson residual dispersion estimate checks variance beyond Poisson's mean/variance relationship. Above the configured tolerance (1.5 by default), a negative-binomial count model is moment-matched with size `expected / (dispersion - 1)`. Otherwise Poisson is used. Numerically stable regularized gamma/beta functions evaluate tails, with explicit errors for invalid/nonconvergent calculations. Model selection, fitting uncertainty, sparse counts, independence of episodes, and reporting consistency require statistical review. Reference definitions: [NIST Poisson distribution](https://www.itl.nist.gov/div898/handbook/eda/section3/eda366j.htm), [FAO negative-binomial distribution](https://www.fao.org/4/x6602e/x6602e0d.htm).
- Bonferroni adjusts the probability by the number of active, approved syndrome categories in a run. An increase with adjusted probability at or below `alpha` (default 0.01) is **Alert**; at or below `watch_alpha` (default 0.05) is **Watch**; otherwise **Normal**. Reliability failures are **Insufficient Data**. This correction controls comparison multiplicity within a run, not across an unlimited sequence of correlated rolling runs. Neither outcome proves an outbreak. See [CDC's overview of syndromic surveillance](https://www.cdc.gov/mmwr/preview/mmwrhtml/su5301a3.htm) for the role of investigation.

Results store the selected model, raw/adjusted probability, expected/observed counts, approved version, dispersion/size, exact periods, coverage, attendance record IDs, episode classification IDs, residence-verification evidence, and settings snapshot. Trend charts use these saved results; they do not recompute counts. Total eligible patients is a distinct-patient metric for the window, separate from potentially overlapping syndrome episode totals.

Alerts use a rule-and-case-set fingerprint. Re-evaluating the same case set cannot create another alert. Shrinking subsets are suppressed; overlapping signals remain one active investigation while an alert is New, Under Review, or Escalated. Original alert evidence remains unchanged; subsequent detections are retained in the results/trend history. A new disjoint case cluster can create a new alert, and closed investigations can receive a new alert when additional cases appear. Reopening and review actions preserve an append-only review history. Optimistic versions reject stale concurrent review submissions, and foreign keys restrict deletion of referenced source records.

Administrators manage configuration and manual runs. Doctors and administrators approve definitions, inspect individual alert cases, assign reviewers, add investigation notes, and record Under Review, Reviewed, Escalated, Dismissed, or Resolved outcomes. Health staff have aggregate dashboard/alert access only. Every server action rechecks authorization; detailed cases and investigation notes are omitted from staff Livewire responses. Administrative actions store before/after settings or definition evidence in the audit trail. Existing User & Roles account management controls these roles.

### Validation with simulated data

```sh
php artisan test --compact tests/Feature/SyndromicSurveillanceTest.php tests/Unit/SurveillanceStatisticsTest.php
```

Tests use the existing in-memory SQLite configuration and factories with explicit **SIMULATED** labels. They never seed simulated patients into the application database. Coverage includes historical backfill, immutable classification versions, scope and encounter validity, exact window boundaries, repeat illness visits, coverage and zero baselines, normal/watch/alert outcomes, multiplicity, stable Poisson and overdispersed negative-binomial tails, duplicate/overlap prevention, review permissions/history, scheduling, transactional failures, and absence of mail/notifications/HTTP calls. Database migrations and locking should also be exercised against the deployment's MySQL and shared cache before operational rollout.

### Restoration to scheduled detection — 2 December 2026

Git inspection identified `8f9ac91` as the last committed pre-real-time implementation. Its earlier monitoring-state, correction, chart, RBAC, and SMS changes were already committed and were retained. The Reverb extension was an uncommitted working-tree change. Before restoring it, the full changed/untracked source files, binary Git patch, HEAD, status, and private environment file were saved under `storage/app/private/pre-realtime-restore-20261202-152848/`.

Current behavior:

- Completed consultations are classified synchronously through `QueueWorkflow`; saving a consultation does not start detection or enqueue a detection job.
- The existing scheduler invokes `surveillance:detect --scheduled` every minute. That command and the engine honor the saved detection frequency (currently five minutes). The rolling window remains 48 hours, with the original minute-aligned timestamps, classification, baseline, statistical calculation, and overlap handling.
- The dashboard uses its original `wire:poll.60s` refresh. Chart.js, the Case pattern over time chart, chart payloads, filters, review drafts, and alert investigations remain available. Polling reads saved results without performing detection or reloading the whole page.
- Original incident and SMS eligibility is restored: statistically significant below-minimum `Signal` outcomes may create internal incidents and qualify for the existing initial-notification safeguard. Watch/Normal/Insufficient Data and reaching a case count alone do not qualify. See `SMS_NOTIFICATIONS.md` for the retained SMS workflow.
- Original medical-record/addendum behavior remains. The later correction-form improvement allowing an empty replacement symptom list is retained; the next scheduled calculation applies approved corrections without overwriting original clinical evidence.

Restored files: `app/Services/QueueWorkflow.php`, `SurveillanceEngine.php`, `SurveillanceReview.php`, `SurveillanceSms.php`, `app/Models/MedicalRecordAddendum.php`, `app/Livewire/SyndromicSurveillance.php`, `resources/views/livewire/syndromic-surveillance.blade.php`, `resources/js/app.js`, `bootstrap/app.php`, `config/queue.php`, `config/surveillance.php`, dependency manifests/locks, `.env.example`, SMS documentation, and the original affected syndrome/SMS tests. Only the real-time correction hook was removed from `MedicalRecordDetails.php`; its separate symptom-removal validation and view hint remain.

Removed runtime files: `app/Services/SurveillanceUpdates.php`, `app/Jobs/ProcessSurveillanceConsultation.php`, `app/Events/SurveillanceUpdated.php`, `resources/js/surveillance-realtime.js`, `routes/channels.php`, `config/broadcasting.php`, and `config/reverb.php`. The Reverb server and detection/broadcast workers are stopped. Reverb, Echo, pusher-js, pusher-php-server, and their real-time-only transitive packages are no longer installed or declared. No broadcasting auth route is registered. The local `.env` uses `BROADCAST_CONNECTION=log`; Reverb/Vite-Reverb credentials and settings were removed. Database queue retry defaults are back to the original 90 seconds.

**Database protection:** no migration rollback, table truncation, fixture cleanup, patient deletion, or historical-alert deletion was performed. The already-applied additive migration `2026_12_02_031440_add_trigger_key_to_surveillance_runs_table.php` and its nullable unique `trigger_key` column remain to preserve historical run metadata. Runtime detection no longer uses the column. The saved detection frequency, thresholds, syndrome definitions, mappings, baseline settings, SMS recipient configuration, users, and permissions were not reset. SMS's provider switch remains `TEXTBEE_ENABLED=false`, preserving the notification protection established for the synthetic test batch; restoring this workflow does not authorize sending synthetic alerts to official recipients.

The Composer optimized-autoload scan stalled locally after package removal. A standard nonoptimized autoloader was generated successfully with optional hooks disabled, package discovery and Laravel caches were refreshed, and the original `optimize-autoloader` configuration was retained. No package versions were upgraded. Production frontend assets were rebuilt.

#### Running the restored workflow

Herd serves the website. The only surveillance processes required now are the scheduler and the existing SMS worker:

```powershell
php -d memory_limit=512M artisan schedule:work
php artisan queue:work database --queue=surveillance-sms --sleep=3 --tries=3 --timeout=60
```

Run them in separate terminals if they are not already running. In production, keep the existing scheduler/cron and worker supervisor. The scheduler still invokes follow-up dispatch and SMS reconciliation; other pre-existing queues, such as AI explanations and follow-ups, retain their own workers. Reverb, a `surveillance` detection worker, and a `broadcasts` worker are no longer needed.

For a manual administrative detection check, the existing command remains:

```powershell
php -d memory_limit=512M artisan surveillance:detect --no-interaction
```

#### Preserved synthetic test data

At the restoration checkpoint, batch `sewrt-01m8tjzr9fzv28x99hmvkr0dp7` was retained. It has since been explicitly replaced by fresh scheduled-workflow batch `sewrt-01m8tvzmz1gz31w9c96w4agft3`; see the fresh-data verification report below. Earlier real-time evidence is historical and does not describe the current execution mechanism.

The batch manifest, private credentials, screenshots, before/after evidence, earlier legacy-test row backup, seeders, and safe cleanup mechanism were retained. `SurveillanceTestDataset` now calls the original engine without trigger keys and reports `detection_workflow: scheduled`. Its `live` command saves and classifies a synthetic consultation, then waits for scheduled detection. Its `stage` command still stages a patient for the normal Doctor UI. Neither starts event-driven processing.

```powershell
php -d memory_limit=512M artisan surveillance:fixture verify --batch=sewrt-01m8tvzmz1gz31w9c96w4agft3 --no-interaction
php -d memory_limit=512M artisan surveillance:fixture stage --batch=sewrt-01m8tvzmz1gz31w9c96w4agft3 --category=53 --no-interaction
```

The second command intentionally adds a marked synthetic patient and queue; run it only when another test consultation is wanted. Use the returned queue in the Doctor consultation workspace, select Fever and Rash, add fictional diagnosis wording and the exact batch marker in Chief Complaint, then complete it. Wait for the next configured scheduled detection and the next dashboard poll; a consultation save no longer updates the statistical result immediately. Existing temporary Admin/Doctor credentials remain in ignored private storage; no users were disabled or passwords changed during restoration.

Cleanup remains an explicit separate choice and was **not executed**:

```powershell
# Preview only; deletes nothing.
php -d memory_limit=512M artisan surveillance:fixture cleanup --batch=sewrt-01m8tvzmz1gz31w9c96w4agft3 --no-interaction
# Only when you decide to remove the generated batch:
php -d memory_limit=512M artisan surveillance:fixture cleanup --batch=sewrt-01m8tvzmz1gz31w9c96w4agft3 --execute --no-interaction
```

Keep SMS blocked during any synthetic-data cleanup and reconcile saved counts afterward. Cleanup checks exact patient markers, backs up scoped rows, preserves mixed historical snapshots/configuration, and deactivates only that batch's temporary accounts. None of these cleanup actions form part of the workflow restoration.

#### Restoration verification

`tests/Feature/ScheduledSurveillanceTest.php` covers classification without event-driven detection, transaction rollback, the configured scheduler interval, the 48-hour window, Livewire polling without navigation, retained chart markup/review state, symptom-removal corrections, absence of the broadcasting route, and active Admin/Doctor access with staff/inactive denial. The retained fixture tests cover the synthetic-data helper under scheduled processing. Original syndrome/SMS/medical-record/addendum/statistical tests validate the restored behavior. Real-time-only tests are retained as explicitly skipped historical coverage rather than deleted.

The opt-in `tests/Unit/ScheduledSurveillanceBrowser.test.js` opens two authorized independent Chrome contexts, waits for actual one-minute Livewire POSTs, verifies two rendered Chart.js canvases in each, checks zero page navigations during polling, zero Reverb connections/channel-auth requests, no browser JavaScript errors, and HTTP 200 for existing incident 15. Its report and screenshots are in `storage/app/private/scheduled-surveillance-browser.json` and `scheduled-surveillance-{admin,doctor}.png`. Existing private test credentials were reused; this test creates no consultations, alerts, categories, or accounts.

Before/after database inventories, table counts, and configuration comparisons are saved with the restoration backup. Automated PHP tests use isolated in-memory SQLite and fake HTTP; no SMS is sent by verification. The complete PHP suite remains a separate check:

Restoration checks passed: **151 PHP tests with 926 assertions**, with 21 retired real-time PHP cases explicitly skipped; the real two-session polling browser test passed. Six historical real-time Node cases were retained and skipped. Pint, Composer validation, the production frontend build, and `git diff --check` passed. Before restarting the scheduler, patient/consultation/run/result/alert/classification counts matched exactly: **797 / 807 / 138 / 397 / 2 / 4,469**. All six user/configuration fingerprints matched, including the original users and the retained temporary test accounts. Scheduling resumes normal append-only detection history after this preservation checkpoint.

The restarted scheduler completed its actual 15:45 Manila-time cycle successfully: follow-up dispatch, `surveillance:detect --scheduled` (five seconds), and SMS reconciliation all finished without errors. Only the original scheduler and SMS worker remain running; provider delivery is still disabled.

```powershell
php artisan test --compact
```

### Fresh test-data reset and scheduled-workflow verification — 2 December 2026

Current batch: **`sewrt-01m8tvzmz1gz31w9c96w4agft3`**. The existing scheduled/manual detection and one-minute Livewire polling remain in use. No real-time functionality, dependencies, syndrome categories, mappings, thresholds, statistical changes, or schema changes were introduced.

**Removed old test data:** 766 marked synthetic patients, 766 consultations, four wholly test incidents/notification records, and 108 wholly test result rows from the previous exact batch. Dependent test classifications, result-case links, clinical rows, and scoped queued notification/explanation jobs were cleaned transactionally. A private row backup was written first: `storage/app/private/surveillance-fixture-backup-sewrt-01m8tjzr9fzv28x99hmvkr0dp7-01M8TVZHH6530EDY9679CCCV38.json`. Cleanup retained 189 mixed result snapshots because they also contain unrelated encounters; historical chart points therefore remain where deleting them would discard other evidence. Current counts come from the new completed run.

**Created fresh data:** 766 distinct synthetic patients and 766 completed consultations: 720 historical baseline consultations, 45 initial recent consultations, and one separate new consultation completed through the Doctor UI. All qualifying patients have verified Barangay Alabang residence, valid linked queues/vitals, approved structured symptoms, fictional diagnosis wording, no telephone number, and no SMS consent. Twelve comparable historical periods supply the unchanged baseline; none of those 720 visits contributes to current observed cases.

| Existing syndrome category | Generated qualifying episodes after the extra consultation | Actual saved count | Result |
|---|---:|---:|---|
| SEW TEST Dengue-like | 9 | 9 | Pass |
| SEW TEST Chickenpox-like | 9 | 9 | Pass |
| SEW TEST Malaria-like | 10 | 10 | Pass |
| SEW TEST No-outbreak respiratory control | 9 | 9 | Pass |
| SEW TEST Background headache | 18 | 18 | Pass |

Each category initially received nine separate patient encounters. Background headache also matches the nine Dengue-like encounters under its existing approved rule, so its correct total is 18. Syndrome totals overlap and should not be added as a unique-patient total. All selected current cases belong to the new batch. The existing broad Respiratory Syndrome also legitimately classifies the nine sore-throat respiratory-control encounters; it has insufficient approved historical coverage, which was not changed to force a result.

**Normal consultation proof:** initial run 189 showed Malaria-like at nine. The Doctor UI completed staged queue 4540 for patient 4477 using Fever, Chills, and Sweating. Saving classified the encounter while the dashboard still showed the preceding saved count. An Admin used the normal **Check for case increases** action in a separate tab. Both open Admin and Doctor dashboards subsequently showed **9 → 10 through actual Livewire polling**, with zero additional page navigations. A second normal detection check retained 10, without duplicating the incident. The other four selected category counts stayed unchanged. The existing regression tests additionally cover repeated visits within an illness episode, corrected consultations, and exact rolling-window boundaries.

Final verification snapshot: **run 191**, source `manual`, completed at **15:57:39 Manila time**. Its monitoring period was **30 November 15:57 through 2 December 15:57**, a 48-hour interval with the end excluded. The saved-case checks found **zero historical baseline cases in current counts, zero cases outside that window, and zero duplicate patient/syndrome episodes**. Malaria-like's latest statistical outcome was `Alert`; the other low-baseline nine-case categories were `Signal`, and Background headache was `Normal`. Original Signal incident/notification handling remains intact; each incident's initial evidence is retained even when subsequent monitoring changes its statistical outcome.

**Preservation and notification checks:** all 31 patients and 41 consultations outside the batch were retained. Their patient/consultation/queue/vital row fingerprints matched before and after. All existing users, syndrome categories, approved rules, symptom mappings/catalog, and surveillance settings also matched. Other records were not assumed synthetic merely because a category or chart had a test-like name. The cleanup used `--keep-accounts`, preserving the existing approved temporary accounts and avoiding new privileged accounts. Four fresh incidents each recorded zero SMS attempts and “No send attempted”; provider delivery remains disabled with `TEXTBEE_ENABLED=false`. Repeated calculations retained one incident per applicable cluster. No actual SMS or external notification was sent. The scheduler and original SMS worker were restarted after verification.

**Files changed for this reset:** `app/Console/Commands/SurveillanceFixture.php` adds `--keep-accounts`; `app/Services/SurveillanceTestDataset.php` adds account-preserving cleanup and read-only preservation/window/deduplication evidence; `tests/Feature/SurveillanceTestDatasetTest.php` covers those safeguards; `tests/Unit/ScheduledConsultationBrowser.test.js` provides the opt-in normal-form/manual-detection/polling test; and this README records the outcome. The statistical engine, classifier, scheduler configuration, dashboard/chart implementation, dependencies, and `.env` were not changed by this task.

Validation passed: **110 PHP tests, 668 assertions**, covering fixtures, safe cleanup, scheduling, eligibility, repeat visits/corrections, statistics, alerts, and fake SMS. The real browser consultation/polling test passed. Pint and `git diff --check` passed. The whole suite remains a separate check: `php artisan test --compact`.

Private evidence in `storage/app/private/`: `fresh-scheduled-reset-before.json`, `fresh-scheduled-reset-cleanup.json`, `fresh-scheduled-reset-prepared.json`, `fresh-scheduled-reset-verified.json`, `fresh-scheduled-reset-after.json`, and `fresh-scheduled-reset-preservation.json`. Browser evidence is `sewrt-01m8tvzmz1gz31w9c96w4agft3-scheduled-consultation-browser.json`, with matching `-admin-consultation-after.png` and `-doctor-consultation-after.png` screenshots. No classification, eligibility, count, browser, or preservation check failed in the completed verification. The retained mixed historical snapshots are intentional, rather than evidence of a failed reset.

#### Repeat using the current fresh batch

Open the surveillance dashboard and keep it open. For a normal UI test, stage one new Chickenpox-like encounter (currently nine cases):

```powershell
php -d memory_limit=512M artisan surveillance:fixture stage --batch=sewrt-01m8tvzmz1gz31w9c96w4agft3 --category=53 --no-interaction
```

In a Doctor tab, open `/doctors-consultation`, start the returned queue, select **Fever and Rash**, enter fictional diagnosis wording, and put `SYNTHETIC SURVEILLANCE BATCH sewrt-01m8tvzmz1gz31w9c96w4agft3` in Chief Complaint. Save and complete the consultation. Wait for the configured five-minute scheduled check, or use the Admin's **Check for case increases** action. The open dashboard picks up the saved result on its next one-minute poll; Chickenpox-like should move from nine to ten while these cases remain within 48 hours. This adds another patient rather than modifying an existing result count.

For a CLI save through the existing `QueueWorkflow` instead of the Doctor form, use `live` in place of `stage`, then invoke the existing manual detection command or wait for the scheduler:

```powershell
php -d memory_limit=512M artisan surveillance:fixture live --batch=sewrt-01m8tvzmz1gz31w9c96w4agft3 --category=53 --no-interaction
php -d memory_limit=512M artisan surveillance:detect --no-interaction
php -d memory_limit=512M artisan surveillance:fixture verify --batch=sewrt-01m8tvzmz1gz31w9c96w4agft3 --no-interaction
```

Choose either the staged UI procedure or the CLI procedure for a single additional case. To create another entirely fresh batch later, preview and explicitly execute cleanup for this exact batch with `--keep-accounts`, then run `surveillance:fixture prepare`. Keep SMS delivery disabled while synthetic data remains. **The new batch has not been cleaned up automatically.**
