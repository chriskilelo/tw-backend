<?php

namespace App\Services;

use App\Jobs\SendAlertRoutingNotification;
use App\Jobs\SendDirectiveDueReminder;
use App\Jobs\SendDirectiveIssuedNotification;
use App\Jobs\SendDirectiveStaleReminder;
use App\Jobs\SendNotificationEmail;
use App\Jobs\SendReportDeadlineReminder;
use App\Models\Notification;
use App\Models\User;

/**
 * CLAUDE.md Section 11 / FR-NOTIF-001 to 003, 006: writes the in-app
 * notification record every trigger produces, then dispatches the mapped
 * queued mail job (CLAUDE.md Section 12) unless the recipient has opted
 * out of email for this trigger type via
 * User::$email_notification_preferences.
 */
class NotificationService
{
    /**
     * Maps a trigger_type to the queued mail job that should be dispatched
     * for it. Trigger types with no entry here still write the in-app
     * notification but never dispatch mail.
     *
     * @var array<string, class-string>
     */
    private const array TRIGGER_MAIL_JOBS = [
        'alert_routed' => SendAlertRoutingNotification::class,
        'directive_issued' => SendDirectiveIssuedNotification::class,
        'directive_stale' => SendDirectiveStaleReminder::class,
        'directive_due_reminder' => SendDirectiveDueReminder::class,
        'report_deadline_reminder' => SendReportDeadlineReminder::class,
        'report_overdue' => SendReportDeadlineReminder::class,
    ];

    /**
     * Trigger types emailed through SendNotificationEmail, with their subject
     * lines: events someone should hear about even when not signed in
     * (an action waiting on them, or a change to their account or role).
     * Routine updates (alert_acknowledged, alert_edited, directive_note_added)
     * stay in the app only.
     *
     * @var array<string, string>
     */
    private const array TRIGGER_EMAIL_SUBJECTS = [
        'report_submitted' => 'Your report was submitted — TradeWatch',
        'report_received' => 'A quarterly report was submitted — TradeWatch',
        'directive_status_changed' => 'A directive was updated — TradeWatch',
        'directive_revised' => 'A directive was revised — TradeWatch',
        'directive_follow_up' => 'HQ followed up on a directive — TradeWatch',
        'alert_feedback_posted' => 'New feedback on an alert — TradeWatch',
        'inquiry_hq_notified' => 'An inquiry was flagged for HQ — TradeWatch',
        'approval_requested' => 'A PS change is waiting for your approval — TradeWatch',
        'approval_decided' => 'Your PS change request was decided — TradeWatch',
        'account_locked' => 'Your TradeWatch account is locked',
        'account_unlocked' => 'Your TradeWatch account is unlocked',
        'acting_ps_activated' => 'You are now Acting PS — TradeWatch',
        'acting_ps_deactivated' => 'Your Acting PS assignment has ended — TradeWatch',
        'designated_deputy_activated' => 'You are now the Designated Deputy — TradeWatch',
        'designated_deputy_deactivated' => 'Your Designated Deputy role has ended — TradeWatch',
    ];

    /**
     * Emails no one can opt out of: a lock on the account (it may not be the
     * owner signing in) and a change to the authority someone holds.
     *
     * @var list<string>
     */
    private const array ALWAYS_EMAILED = [
        'account_locked',
        'account_unlocked',
        'acting_ps_activated',
        'acting_ps_deactivated',
        'designated_deputy_activated',
        'designated_deputy_deactivated',
    ];

    public function notify(User $recipient, string $triggerType, string $message, ?string $link = null): void
    {
        Notification::create([
            'recipient_user_id' => $recipient->id,
            'trigger_type' => $triggerType,
            'message' => $message,
            'link' => $link,
        ]);

        if (! $this->hasOptedOut($recipient, $triggerType)) {
            $this->dispatchMailJob($recipient, $triggerType, $message, $link);
        }
    }

    private function hasOptedOut(User $recipient, string $triggerType): bool
    {
        if (in_array($triggerType, self::ALWAYS_EMAILED, true)) {
            return false;
        }

        return ($recipient->email_notification_preferences[$triggerType] ?? true) === false;
    }

    private function dispatchMailJob(User $recipient, string $triggerType, string $message, ?string $link): void
    {
        $jobClass = self::TRIGGER_MAIL_JOBS[$triggerType] ?? null;

        if ($jobClass !== null) {
            $jobClass::dispatch($recipient->email, $message, $link);

            return;
        }

        $subject = self::TRIGGER_EMAIL_SUBJECTS[$triggerType] ?? null;

        if ($subject !== null) {
            SendNotificationEmail::dispatch($recipient->email, $subject, $message, $link);
        }
    }
}
