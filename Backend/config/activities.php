<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Rappel automatique avant échéance
    |--------------------------------------------------------------------------
    | Cahier des charges: "3 jours avant, notification automatique envoyée."
    | Previously hard-coded to 2 days directly in
    | App\Console\Commands\SendActivityReminders — now configurable without
    | a code change, defaulting to the cahier des charges' own figure.
    */

    'reminder_days_before_deadline' => (int) env('ACTIVITY_REMINDER_DAYS_BEFORE_DEADLINE', 3),
];
