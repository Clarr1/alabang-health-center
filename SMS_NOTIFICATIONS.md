# Retired SEW SMS integration

SEW SMS sending and delivery polling are disabled. Use [SEW email notifications](SEW_EMAIL_NOTIFICATIONS.md).

The old command and queued-job classes remain inert so old queue payloads cannot send SMS after upgrading. Stop any obsolete surveillance-sms worker after deploying the new code, and restart all long-running workers so they load the replacement implementation. Never retry an old SMS job using an old release.

Historical encrypted sms_notification, sms_status, sms_due_at, and surveillance_settings.sms values remain available for audit through authorized database administration. Preserve APP_KEY and existing audit records. No historical records are removed or rewritten.

TextBee configuration, SendFollowUpSms, and follow-up notification scheduling remain because follow-up SMS is unrelated to SEW.
