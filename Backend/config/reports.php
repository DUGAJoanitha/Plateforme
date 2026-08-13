<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Rappel automatique d'échéance des rapports
    |--------------------------------------------------------------------------
    | Mirrors config/activities.php: SendReportReminders warns the requesting
    | user N days before a Report's due_date. 3 days by default, same figure
    | as the activities reminder.
    */

    'reminder_days_before_deadline' => (int) env('REPORT_REMINDER_DAYS_BEFORE_DEADLINE', 3),
];
