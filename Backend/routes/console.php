<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

// Phase 6: rapports automatiques mensuels (voir app/Console/Commands/GenerateMonthlyReports.php)
Schedule::command('reports:generate-monthly')->monthlyOn(1, '02:00');

// Boîte de réception : notifications quotidiennes de retard et de rappel d'échéance
Schedule::command('notifications:scan-overdue')->dailyAt('07:00');
Schedule::command('notifications:send-reminders')->dailyAt('07:05');
Schedule::command('notifications:scan-stale')->dailyAt('07:10');

// Même besoin, au niveau du projet lui-même (pas seulement ses activités) —
// voir app/Console/Commands/SendProjectDeadlineReminders.php et
// ScanOverdueProjects.php : aucune commande ne scrutait Project.end_date
// avant celles-ci, un projet entier pouvait dépasser son échéance sans
// jamais être signalé.
Schedule::command('notifications:send-project-reminders')->dailyAt('07:06');
Schedule::command('notifications:scan-overdue-projects')->dailyAt('07:01');

// Échéances de rapports : rappel quotidien des rapports demandés à échéance
// proche (voir app/Console/Commands/SendReportReminders.php) — commande
// séparée de notifications:send-reminders pour ne pas toucher à la logique
// d'activités existante qui fonctionne.
Schedule::command('reports:send-reminders')->dailyAt('07:12');

// Gestion des risques : identification automatique à partir des données
// réelles (retards d'activités, dépassements budgétaires, KPI hors
// trajectoire) — voir app/Console/Commands/ScanDetectedRisks.php.
Schedule::command('risks:scan-detected')->dailyAt('07:15');

// IA de prédiction et d'analyse : scoring automatique des projets +
// recommandations stratégiques chiffrées (prévision des retards, réduction
// budgétaire, KPI hors trajectoire) — voir
// app/Console/Commands/ScanProjectPredictions.php.
Schedule::command('predictions:scan')->dailyAt('07:20');
