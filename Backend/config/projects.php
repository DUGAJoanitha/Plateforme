<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Rappel automatique avant échéance de projet
    |--------------------------------------------------------------------------
    | Même principe que config('activities.reminder_days_before_deadline'),
    | mais avec une fenêtre plus large par défaut : un projet dure des mois,
    | 3 jours avant sa fin ne laisse aucune marge d'action utile (contrairement
    | à une activité, qui se referme sur quelques jours/semaines).
    */

    'reminder_days_before_deadline' => (int) env('PROJECT_REMINDER_DAYS_BEFORE_DEADLINE', 14),
];
