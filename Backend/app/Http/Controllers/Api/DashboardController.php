<?php

namespace App\Http\Controllers\Api;

use App\Models\Activity;
use App\Models\AuditLog;
use App\Models\BudgetLine;
use App\Models\Comment;
use App\Models\Expense;
use App\Models\FieldSubmission;
use App\Models\FraudCheckResult;
use App\Models\KPI;
use App\Models\KPIMeasure;
use App\Models\Notification;
use App\Models\Project;
use App\Models\Report;
use App\Models\Risk;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * @group 📊 Tableaux de bord
 *
 * Un dashboard par rôle, chacun ne renvoyant que les données que ce rôle a le droit de voir
 * (principe du moindre privilège appliqué côté API, pas côté frontend).
 */
class DashboardController extends \App\Http\Controllers\Controller
{
    /**
     * These dashboards are read-heavy, write-light aggregates (counts/sums
     * over projects, budgets, activities) — a short TTL cuts repeated
     * recomputation on every visit/tab-switch without noticeably staling
     * the numbers. Kept short specifically so a just-completed action
     * (validating an expense, closing an activity) reflects within a minute
     * rather than needing a manual cache bust.
     */
    private const DASHBOARD_CACHE_TTL = 60;

    /**
     * Entry point used by the frontend: dispatches to the dashboard matching the
     * caller's own role. There is no user-supplied role/org parameter anywhere in
     * this controller — everything is derived from auth()->user(), so there is no
     * way to request another role's or another organisation's data through it.
     */
    public function index(): JsonResponse
    {
        return match (auth()->user()->role) {
            'super_admin' => $this->superAdmin(),
            'coordinator' => $this->coordinator(),
            'se_manager' => $this->seManager(),
            'field_agent' => $this->fieldAgent(),
            'accountant' => $this->accountant(),
            'partner' => $this->donor(),
            default => response()->json(['message' => 'Aucun tableau de bord pour ce rôle'], 404),
        };
    }

    /**
     * GET /v1/admin/dashboard — super_admin only, all organisations.
     */
    public function superAdmin(): JsonResponse
    {
        $this->guard('super_admin');

        // Not per-user (no notifications or other personal data in this
        // payload) — a single org-wide/global cache entry is safe to share
        // across every super_admin.
        $data = Cache::remember('dashboard:super_admin', self::DASHBOARD_CACHE_TTL, function () {
            $usersByRole = User::query()
                ->select('role', DB::raw('count(*) as count'))
                ->groupBy('role')
                ->pluck('count', 'role');

            $projectsByStatus = $this->applyArchivedFilter(Project::query())
                ->select('status', DB::raw('count(*) as count'))
                ->groupBy('status')
                ->pluck('count', 'status');

            return [
                'users' => [
                    'total' => User::count(),
                    'active_total' => User::where('is_active', true)->count(),
                    'by_role' => $usersByRole,
                ],
                'projects' => [
                    'total' => $this->applyArchivedFilter(Project::query())->count(),
                    'active_total' => $this->applyArchivedFilter(Project::query())->where('status', 'active')->count(),
                    'by_status' => $projectsByStatus,
                ],
                'system_alerts' => [
                    'failed_jobs' => DB::table('failed_jobs')->count(),
                    'pending_jobs' => DB::table('jobs')->count(),
                    'ai_enabled' => (bool) config('services.ai.enabled', env('FEATURE_AI_ENABLED', false)),
                ],
                'recent_audit_logs' => AuditLog::with('user:id,name,email,role')
                    ->latest()
                    ->limit(10)
                    ->get(['id', 'user_id', 'action', 'ip_address', 'created_at']),
                'usage_stats' => [
                    'field_submissions_total' => FieldSubmission::count(),
                    // Taux d'utilisation de la plateforme : utilisateurs actifs
                    // (dernière connexion réussie sous 7/30 jours) + connexions du
                    // jour par rôle, via le journal audit_logs déjà en place.
                    'active_users_7d' => User::where('last_login_at', '>=', now()->subDays(7))->count(),
                    'active_users_30d' => User::where('last_login_at', '>=', now()->subDays(30))->count(),
                    'logins_today_by_role' => AuditLog::where('action', 'login')
                        ->where('audit_logs.created_at', '>=', now()->startOfDay())
                        ->join('users', 'users.id', '=', 'audit_logs.user_id')
                        ->select('users.role', DB::raw('count(*) as count'))
                        ->groupBy('users.role')
                        ->pluck('count', 'role'),
                ],
                'data_quality' => $this->dataQualityStats(),
                'report_generation' => $this->reportGenerationStats(),
            ];
        });

        return response()->json(['data' => $data]);
    }

    /**
     * Taux d'anomalies détectées par l'IA : % des soumissions terrain déjà
     * passées par les contrôles fraude/GPS (Priorité 1 — EvidenceValidationService)
     * qui ont été signalées. Ignore les soumissions pas encore vérifiées, pour
     * ne pas diluer artificiellement le taux avec un dénominateur non pertinent.
     */
    private function dataQualityStats(): array
    {
        $checkedSubmissionIds = FraudCheckResult::query()->select('field_submission_id')->distinct()->pluck('field_submission_id');
        $flaggedCount = FraudCheckResult::where('result', 'flagged')
            ->distinct('field_submission_id')
            ->count('field_submission_id');

        return [
            'submissions_checked' => $checkedSubmissionIds->count(),
            'submissions_flagged' => $flaggedCount,
            'anomaly_rate' => $checkedSubmissionIds->count() > 0
                ? round(($flaggedCount / $checkedSubmissionIds->count()) * 100, 1)
                : 0,
        ];
    }

    /**
     * Délai de génération de rapports : temps moyen entre la création de la
     * ligne Report ('pending') et son passage à 'generated', + taux d'échec.
     * Le job tourne en synchrone (pas de vraie file d'attente entre les deux
     * statuts), donc ce délai reflète surtout le temps de rendu PDF/Excel.
     */
    private function reportGenerationStats(): array
    {
        $generated = Report::where('status', 'generated')->get(['created_at', 'updated_at']);
        $failedCount = Report::where('status', 'failed')->count();
        $totalAttempted = Report::whereIn('status', ['generated', 'failed'])->count();

        return [
            'avg_generation_seconds' => $generated->count() > 0
                ? round($generated->avg(fn ($r) => abs($r->updated_at->diffInSeconds($r->created_at))), 2)
                : null,
            'failure_rate' => $totalAttempted > 0 ? round(($failedCount / $totalAttempted) * 100, 1) : 0,
            'total_generated' => $generated->count(),
        ];
    }

    /**
     * GET /v1/coordinator/dashboard — coordinator's own organisation's projects.
     * (No ProjectTeamMember table exists yet, so "his projects" = his org's projects,
     * consistent with the org-wide scoping already used by ProjectController etc.)
     */
    public function coordinator(): JsonResponse
    {
        $this->guard('coordinator');
        $user = auth()->user();

        // Keyed per-user (not per-org) because this payload embeds the
        // caller's own notifications — an org-wide cache key would leak one
        // coordinator's notifications to every other coordinator in the org.
        $data = Cache::remember("dashboard:coordinator:user:{$user->id}", self::DASHBOARD_CACHE_TTL, function () use ($user) {
            $projects = $this->applyArchivedFilter(Project::where('org_id', $user->org_id))->get();
            $projectIds = $projects->pluck('id');

            // Single grouped aggregate instead of 2 count() queries per project.
            $activityCountsByProject = Activity::whereIn('project_id', $projectIds)
                ->select('project_id', DB::raw('count(*) as total'), DB::raw("sum(case when status = 'completed' then 1 else 0 end) as completed"))
                ->groupBy('project_id')
                ->get()
                ->keyBy('project_id');

            $projectsSummary = $projects->map(function (Project $project) use ($activityCountsByProject) {
                $counts = $activityCountsByProject->get($project->id);
                $total = (int) ($counts->total ?? 0);
                $completed = (int) ($counts->completed ?? 0);

                return [
                    'id' => $project->id,
                    'name' => $project->name,
                    'status' => $project->status,
                    'progress' => $total > 0 ? round(($completed / $total) * 100) : 0,
                ];
            })->values();

            $activities = Activity::whereIn('project_id', $projectIds)
                ->whereNotIn('status', ['completed', 'cancelled'])
                ->get();

            $dueSoon = $activities->filter(fn ($a) => $a->end_date && $a->end_date->between(now(), now()->addDays(7)));
            $overdue = $activities->filter(fn ($a) => $a->isDelayed());
            $blocked = $activities->filter(fn ($a) => $a->isBlocked());

            $budgetAllocated = BudgetLine::whereIn('project_id', $projectIds)->sum('allocated');
            $budgetSpent = BudgetLine::whereIn('project_id', $projectIds)->sum('spent');

            // Excludes the two automatic aggregate KPIs ('financial'/'activity')
            // — already surfaced via the dedicated 'budget' block above, not a
            // project-level indicator someone defined and should review here.
            $topCriticalKpis = KPI::whereIn('project_id', $projectIds)
                ->where('type', 'project')
                ->get()
                ->sortBy(fn ($kpi) => $kpi->calculatePerformance())
                ->take(3)
                ->values()
                ->map(fn ($kpi) => [
                    'id' => $kpi->id,
                    'name' => $kpi->name,
                    'project_id' => $kpi->project_id,
                    'performance' => round($kpi->calculatePerformance(), 1),
                ]);

            return [
                'projects' => $projectsSummary,
                'activities' => [
                    'due_soon' => $dueSoon->count(),
                    'overdue' => $overdue->count(),
                    'blocked' => $blocked->map(fn ($a) => ['id' => $a->id, 'name' => $a->name, 'project_id' => $a->project_id])->values(),
                ],
                'budget' => [
                    'allocated' => $budgetAllocated,
                    'spent' => $budgetSpent,
                    'over_budget' => $budgetSpent > $budgetAllocated,
                ],
                'critical_kpis' => $topCriticalKpis,
                'notifications' => Notification::where('user_id', $user->id)->latest()->limit(5)->get(),
                'ai_insights' => $this->aiInsightsFor($projectIds),
            ];
        });

        return response()->json(['data' => $data]);
    }

    /**
     * GET /v1/me-officer/dashboard — Responsable Suivi-Évaluation.
     * KPI performance & data-quality view across the whole organisation, no financial data.
     */
    public function seManager(): JsonResponse
    {
        $this->guard('se_manager');
        $user = auth()->user();

        // No per-user data in this payload (no notifications) — safe to
        // share one cache entry across every se_manager in the org.
        $data = Cache::remember("dashboard:se_manager:org:{$user->org_id}", self::DASHBOARD_CACHE_TTL, function () use ($user) {
            // Excludes the two automatic aggregate KPIs ('financial'/'activity')
            // from this KPI-focused view — this dashboard is specifically about
            // the indicators someone defined, not budget/activity data that
            // already has its own dedicated dashboards.
            $projects = $this->applyArchivedFilter(Project::where('org_id', $user->org_id))
                ->with(['kpis' => fn ($q) => $q->where('type', 'project')])
                ->get();

            $kpiComparison = $projects->map(fn ($project) => [
                'project_id' => $project->id,
                'project_name' => $project->name,
                'kpis' => $project->kpis->map(fn ($kpi) => [
                    'id' => $kpi->id,
                    'name' => $kpi->name,
                    'performance' => round($kpi->calculatePerformance(), 1),
                ]),
                'avg_performance' => $project->kpis->count()
                    ? round($project->kpis->avg(fn ($kpi) => $kpi->calculatePerformance()), 1)
                    : null,
            ]);

            $allKpis = $projects->flatMap->kpis;
            $globalRealisationRate = $allKpis->count()
                ? round($allKpis->avg(fn ($kpi) => $kpi->calculatePerformance()), 1)
                : 0;

            $projectIds = $projects->pluck('id');

            $geoCoverage = FieldSubmission::whereIn('activity_id', Activity::whereIn('project_id', $projectIds)->pluck('id'))
                ->whereNotNull('gps_lat')
                ->whereNotNull('gps_lng')
                ->get(['gps_lat', 'gps_lng', 'activity_id'])
                ->map(fn ($s) => ['lat' => $s->gps_lat, 'lng' => $s->gps_lng]);

            $dataQualityAlerts = FieldSubmission::whereIn('activity_id', Activity::whereIn('project_id', $projectIds)->pluck('id'))
                ->where('status', 'flagged_fraud')
                ->with(['fraudCheckResults' => fn ($q) => $q->where('result', 'flagged')])
                ->latest()
                ->limit(10)
                ->get(['id', 'activity_id', 'created_at']);

            $ranking = $kpiComparison->sortByDesc('avg_performance')->values();
            $riskLevels = $this->projectsByRiskLevel($projectIds);

            return [
                'kpi_comparison' => $kpiComparison->values(),
                'global_realisation_rate' => $globalRealisationRate,
                'geo_coverage' => $geoCoverage,
                'data_quality_alerts' => $dataQualityAlerts,
                'project_ranking' => $ranking,
                'ai_insights' => $this->aiInsightsFor($projectIds),
                'realisation_rate_trend' => $this->realisationRateTrend($allKpis),
                'projects_by_risk_level' => $riskLevels,
                'activities_trend' => $this->activitiesTrend($projectIds),
                // "Taux de projets à risque" (KPI Activités & Délais) — dérivé
                // de projects_by_risk_level ci-dessus plutôt que recalculé sur
                // une autre échelle, pour éviter une 4e notion parallèle de
                // "risque" (déjà 3 dans ce code : Risk::getRiskLevel() ici,
                // AIService::getRiskLevel() sur risk_score, et l'ancien calcul
                // moyen de ProjectController::riskScore()).
                'at_risk_projects_rate' => $projectIds->count()
                    ? round((($riskLevels['HIGH'] + $riskLevels['CRITICAL']) / $projectIds->count()) * 100, 1)
                    : 0,
            ];
        });

        return response()->json(['data' => $data]);
    }

    /**
     * Chart widget 2 of the SE-manager dashboard: monthly average KPI
     * realisation rate over the last 12 months, one point per calendar
     * month with at least one KPIMeasure. `performance at collection time`
     * is approximated as measure.value / kpi.target_value — the schema has
     * no historical target snapshot, so this assumes target_value hasn't
     * changed since (true for the vast majority of KPIs, which are set once
     * at Goal creation and rarely edited afterward).
     */
    private function realisationRateTrend($allKpis): array
    {
        $months = $this->last12Months();
        $kpiIds = $allKpis->pluck('id');
        $kpisById = $allKpis->keyBy('id');

        $measuresByMonth = KPIMeasure::whereIn('kpi_id', $kpiIds)
            ->where('collected_at', '>=', now()->startOfMonth()->subMonths(12))
            ->get()
            ->groupBy(fn ($m) => $m->collected_at->format('Y-m'));

        return $months->map(function ($month) use ($measuresByMonth, $kpisById) {
            $rates = $measuresByMonth->get($month, collect())
                ->map(function ($measure) use ($kpisById) {
                    $kpi = $kpisById->get($measure->kpi_id);
                    if (!$kpi || !$kpi->target_value) {
                        return null;
                    }

                    return ($measure->value / $kpi->target_value) * 100;
                })
                ->filter(fn ($rate) => $rate !== null);

            return [
                'month' => $month,
                'avg_realisation_rate' => $rates->count() ? round($rates->avg(), 1) : null,
            ];
        })->values()->all();
    }

    /**
     * Chart widget 3: each project bucketed by its most severe still-active
     * Risk (probability × impact, Risk::*_THRESHOLD — the 0-25 scale used
     * by RiskMatrix.vue), not by Project::risk_score (the unrelated 0-100
     * AI composite used elsewhere on this same dashboard/page). A project
     * with no active risk falls into LOW, the scale's own floor bucket.
     */
    private function projectsByRiskLevel($projectIds): array
    {
        $maxScoreByProject = Risk::whereIn('project_id', $projectIds)
            ->where('status', '!=', 'closed')
            ->selectRaw('project_id, MAX(score) as max_score')
            ->groupBy('project_id')
            ->pluck('max_score', 'project_id');

        $counts = ['LOW' => 0, 'MEDIUM' => 0, 'HIGH' => 0, 'CRITICAL' => 0];
        foreach ($projectIds as $projectId) {
            $counts[$this->riskLevelForScore((float) ($maxScoreByProject[$projectId] ?? 0))]++;
        }

        return $counts;
    }

    /**
     * Same LOW/MEDIUM/HIGH/CRITICAL thresholds as Risk::getRiskLevel(),
     * applied to a plain scalar (a MAX(score) aggregate isn't a Risk
     * instance) — mirrors the identical private helper already in
     * ProjectController::getRiskLevel() for the same reason.
     */
    private function riskLevelForScore(float $score): string
    {
        if ($score >= Risk::CRITICAL_THRESHOLD) {
            return 'CRITICAL';
        }
        if ($score >= Risk::HIGH_THRESHOLD) {
            return 'HIGH';
        }
        if ($score >= Risk::MEDIUM_THRESHOLD) {
            return 'MEDIUM';
        }

        return 'LOW';
    }

    /**
     * Chart widget 4: activities completed per month (proxied by
     * `updated_at` on a status='completed' row — there is no dedicated
     * completed_at column) vs. the cumulative overdue rate among all
     * activities due by that month (isDelayed() is evaluated now, not
     * historically, since no status-snapshot history exists for activities).
     */
    private function activitiesTrend($projectIds): array
    {
        $months = $this->last12Months();
        $activities = Activity::whereIn('project_id', $projectIds)->get();

        $completedByMonth = $activities->where('status', 'completed')
            ->groupBy(fn ($a) => $a->updated_at->format('Y-m'));

        return $months->map(function ($month) use ($completedByMonth, $activities) {
            $dueByThen = $activities->filter(fn ($a) => $a->end_date && $a->end_date->format('Y-m') <= $month);
            $overdueByThen = $dueByThen->filter(fn ($a) => $a->isDelayed());

            return [
                'month' => $month,
                'completed_count' => $completedByMonth->get($month, collect())->count(),
                'cumulative_overdue_rate' => $dueByThen->count()
                    ? round(($overdueByThen->count() / $dueByThen->count()) * 100, 1)
                    : 0,
            ];
        })->values()->all();
    }

    /**
     * "Y-m" labels for the last 12 calendar months, oldest first — the
     * shared x-axis for every monthly trend widget on these dashboards.
     */
    private function last12Months()
    {
        // startOfMonth() BEFORE subMonths() is required here: subtracting
        // months directly from a day-29/30/31 date (e.g. the 31st) overflows
        // into the following month on any shorter target month (e.g. June),
        // silently duplicating one "Y-m" label and dropping another.
        $start = now()->startOfMonth();

        return collect(range(0, 11))->map(fn ($i) => $start->copy()->subMonths(11 - $i)->format('Y-m'));
    }

    /**
     * GET /v1/dashboard/se-manager/gantt — cross-project activity feed
     * backing the multi-project Gantt widget on the SE-manager dashboard,
     * complementary to the single-project Gantt already on the project
     * page (GanttChart.vue there groups by Goal; here the frontend groups
     * by project instead using the same component).
     *
     * Bounded to "still active, regardless of date" OR "due within the
     * window" — an overdue-but-still-open activity must stay visible (its
     * red bar is the whole point of the chart) even though its due date is
     * in the past, which a date-window-only filter would otherwise hide.
     *
     * Scoping: se_manager/super_admin see every project in the
     * organisation (their role justifies the full cross-project view).
     * coordinator is narrower — only projects they're actually a member of
     * (Project::members(), the project_user pivot from the team-management
     * feature). There is no dedicated "coordinator's own projects" concept
     * anywhere else in this codebase (verified: no coordinator_id/
     * created_by column on Project, and DashboardController::coordinator()
     * itself is org-wide, not project-owner-scoped) — project_user
     * membership is the only existing project-ownership signal, so it's
     * reused here rather than introducing a new one for this endpoint alone.
     */
    public function seManagerGantt(): JsonResponse
    {
        $this->guard('se_manager', 'coordinator');
        $user = auth()->user();

        $windowDays = max(1, (int) (request('days') ?: 60));

        $projectsQuery = Project::where('org_id', $user->org_id);
        if ($user->role === 'coordinator') {
            $projectsQuery->whereHas('members', fn ($q) => $q->where('users.id', $user->id));
        }
        $projectIds = $projectsQuery->pluck('id');

        $activities = Activity::whereIn('project_id', $projectIds)
            ->where(function ($query) use ($windowDays) {
                $query->whereNotIn('status', ['completed', 'cancelled'])
                    ->orWhereBetween('end_date', [now(), now()->addDays($windowDays)]);
            })
            ->with('project:id,name')
            ->orderBy('start_date')
            ->get()
            ->map(fn (Activity $activity) => [
                'id' => $activity->id,
                'project_id' => $activity->project_id,
                'project_name' => $activity->project?->name,
                'name' => $activity->name,
                'start_date' => $activity->start_date,
                'end_date' => $activity->end_date,
                'status' => $activity->status,
                'progress' => $activity->progress,
            ]);

        return response()->json(['data' => $activities]);
    }

    /**
     * GET /v1/field-agent/dashboard — the agent's own assignments only.
     */
    public function fieldAgent(): JsonResponse
    {
        $this->guard('field_agent');
        $user = auth()->user();

        // Mirrors MyWorkController::tasks() — an activity is "mine" whether
        // I'm the sole responsible_id or an activity_user pivot assignee.
        $myActivityScope = fn ($query) => $query->where(function ($q) use ($user) {
            $q->where('responsible_id', $user->id)
                ->orWhereHas('assignees', fn ($q2) => $q2->where('users.id', $user->id));
        });

        // A field_agent can be assigned across several projects at once —
        // the dashboard's "Mes activités assignées" list needs the project
        // name alongside each one so it's clear which project it belongs to.
        $myActivities = $myActivityScope(Activity::query())
            ->whereNotIn('status', ['completed', 'cancelled'])
            ->orderBy('end_date')
            ->with('project:id,name')
            ->get(['id', 'name', 'project_id', 'end_date', 'status'])
            ->map(fn (Activity $a) => [
                'id' => $a->id,
                'name' => $a->name,
                'project_id' => $a->project_id,
                'project_name' => $a->project?->name,
                'end_date' => $a->end_date,
                'status' => $a->status,
            ]);

        $mySubmissions = FieldSubmission::where('agent_id', $user->id);

        $pendingSync = (clone $mySubmissions)->whereNull('synced_at')->count();

        // project_id isn't a column on field_submissions itself — pulled from
        // the form relation so the mobile dashboard's "Dernières soumissions"
        // list can open FieldService.getSubmission(project_id, id) directly,
        // without an extra round trip just to resolve which project a tapped
        // submission belongs to.
        $recentSubmissions = FieldSubmission::where('agent_id', $user->id)
            ->with('form:id,project_id')
            ->latest()
            ->limit(10)
            ->get(['id', 'form_id', 'activity_id', 'status', 'created_at'])
            ->map(fn (FieldSubmission $s) => [
                'id' => $s->id,
                'form_id' => $s->form_id,
                'project_id' => $s->form?->project_id,
                'activity_id' => $s->activity_id,
                'status' => $s->status,
                'created_at' => $s->created_at,
            ]);

        $myActivityIds = $myActivityScope(Activity::query())->pluck('id');
        $coordinatorMessages = Comment::whereIn('activity_id', $myActivityIds)
            ->where('author_id', '!=', $user->id)
            ->with('author:id,name,role')
            ->latest()
            ->limit(5)
            ->get(['id', 'activity_id', 'author_id', 'content', 'created_at']);

        return response()->json(['data' => [
            'my_activities' => $myActivities,
            'sync_status' => [
                'pending_upload' => $pendingSync,
            ],
            'recent_submissions' => $recentSubmissions,
            'notifications' => Notification::where('user_id', $user->id)->latest()->limit(5)->get(),
            'coordinator_messages' => $coordinatorMessages,
        ]]);
    }

    /**
     * GET /v1/accountant/dashboard — financial validation & budget tracking, org-scoped.
     */
    public function accountant(): JsonResponse
    {
        $this->guard('accountant');
        $user = auth()->user();

        $projectIds = Project::where('org_id', $user->org_id)->pluck('id');
        $budgetLineIds = BudgetLine::whereIn('project_id', $projectIds)->pluck('id');

        $pendingExpenses = Expense::whereIn('budget_line_id', $budgetLineIds)
            ->where('status', 'pending')
            ->with('budgetLine:id,category,project_id')
            ->latest()
            ->get(['id', 'budget_line_id', 'amount', 'description', 'requires_coordinator_notification', 'created_at']);

        $budgets = BudgetLine::whereIn('project_id', $projectIds)->get();
        // Fetched once and reused below by both budgetOverview (for names)
        // and forecasts (for dates) — avoids a Project::find() per project
        // and a second budgetLines()->sum() round trip per project.
        $projectsById = Project::whereIn('id', $projectIds)->get()->keyBy('id');

        $budgetTotalsByProject = $budgets->groupBy('project_id')->map(fn ($lines) => [
            'allocated' => $lines->sum('allocated'),
            'spent' => $lines->sum('spent'),
        ]);

        $budgetOverview = $budgetTotalsByProject->map(function ($totals, $projectId) use ($projectsById) {
            return [
                'project_id' => $projectId,
                'project_name' => $projectsById->get($projectId)?->name,
                'allocated' => $totals['allocated'],
                'spent' => $totals['spent'],
                'remaining' => $totals['allocated'] - $totals['spent'],
            ];
        })->values();

        $overBudgetProjects = $budgetOverview->filter(fn ($p) => $p['spent'] > $p['allocated'])->values();

        // Simple linear forecast: projected total spend at project end date based on current burn rate.
        $forecasts = $projectsById->map(function ($project) use ($budgetTotalsByProject) {
            $totals = $budgetTotalsByProject->get($project->id, ['allocated' => 0, 'spent' => 0]);
            $allocated = $totals['allocated'];
            $spent = $totals['spent'];
            $totalDays = max(1, (int) $project->start_date->diffInDays($project->end_date));
            $elapsedDays = min($totalDays, max(1, (int) $project->start_date->diffInDays(now()->greaterThan($project->start_date) ? now() : $project->start_date)));
            $projected = ($spent / $elapsedDays) * $totalDays;

            return [
                'project_id' => $project->id,
                'project_name' => $project->name,
                'allocated' => $allocated,
                'projected_total_spend' => round($projected, 2),
                'over_forecast' => $projected > $allocated,
            ];
        })->values();

        $recentValidations = Expense::whereIn('budget_line_id', $budgetLineIds)
            ->whereIn('status', ['validated', 'rejected'])
            ->latest('validated_at')
            ->limit(10)
            ->with('validator:id,name')
            ->get(['id', 'budget_line_id', 'amount', 'status', 'validated_by', 'validated_at']);

        $totalAllocated = (float) $budgets->sum('allocated');
        $totalSpent = (float) $budgets->sum('spent');

        return response()->json(['data' => [
            'pending_expenses' => $pendingExpenses,
            'budget_overview' => $budgetOverview,
            'over_budget_projects' => $overBudgetProjects,
            'forecasts' => $forecasts,
            'recent_validations' => $recentValidations,
            'budget_consumption_rate' => $totalAllocated > 0 ? round(($totalSpent / $totalAllocated) * 100, 1) : 0,
            'expenses_by_status' => $this->expensesByStatus($budgetLineIds),
            'expenses_vs_budget_trend' => $this->expensesVsBudgetTrend($budgetLineIds, $budgets),
        ]]);
    }

    /**
     * Chart widget 3 of the accountant dashboard: how many expenses sit in
     * each status, org-scoped.
     */
    private function expensesByStatus($budgetLineIds): array
    {
        $counts = Expense::whereIn('budget_line_id', $budgetLineIds)
            ->selectRaw('status, count(*) as count')
            ->groupBy('status')
            ->pluck('count', 'status');

        return [
            'pending' => (int) ($counts['pending'] ?? 0),
            'validated' => (int) ($counts['validated'] ?? 0),
            'rejected' => (int) ($counts['rejected'] ?? 0),
        ];
    }

    /**
     * Chart widget 4: monthly validated-expense totals (bars) against the
     * cumulative allocated budget (line) — the latter grows as new budget
     * lines get created across the organisation, so it reads as "committed
     * capacity" building up alongside actual monthly burn, not a spend figure.
     */
    private function expensesVsBudgetTrend($budgetLineIds, $budgets): array
    {
        $months = $this->last12Months();

        $validatedByMonth = Expense::whereIn('budget_line_id', $budgetLineIds)
            ->where('status', 'validated')
            ->whereNotNull('validated_at')
            ->where('validated_at', '>=', now()->startOfMonth()->subMonths(12))
            ->get()
            ->groupBy(fn ($e) => $e->validated_at->format('Y-m'));

        return $months->map(function ($month) use ($validatedByMonth, $budgets) {
            $cumulativeAllocated = $budgets->filter(fn ($b) => $b->created_at->format('Y-m') <= $month)->sum('allocated');

            return [
                'month' => $month,
                'monthly_validated_total' => round((float) $validatedByMonth->get($month, collect())->sum('amount'), 2),
                'cumulative_allocated' => round((float) $cumulativeAllocated, 2),
            ];
        })->values()->all();
    }

    /**
     * GET /v1/donor/dashboard — Bailleur/Partenaire (merged role, see
     * 2026_07_27_014516_merge_funder_role_into_partner.php). Strict
     * read-only, aggregated only: no individual expenses, no raw GPS/photos,
     * nothing beyond global rates.
     */
    public function donor(): JsonResponse
    {
        $this->guard('partner');
        $user = auth()->user();

        // Keyed per-user: which projects a partner funds (whereHas members
        // below) is itself per-user, so this can't be shared org-wide.
        $data = Cache::remember("dashboard:donor:user:{$user->id}", self::DASHBOARD_CACHE_TTL, fn () => $this->buildDonorDashboard($user));

        return response()->json(['data' => $data]);
    }

    private function buildDonorDashboard(User $user): array
    {
        // Excludes the two automatic aggregate KPIs ('financial'/'activity')
        // — budget_consumption_rate/progress below already cover that
        // ground from real Finance/activity data directly.
        //
        // Same rule as AuthorizesOrganisation::authorizeProject() for
        // partner: scoped to the project(s) they actually fund
        // (project_user), not every project in the organisation. This
        // endpoint predates that trait and queries Project directly, so
        // the filter is repeated here rather than routed through it.
        $projects = Project::where('org_id', $user->org_id)
            ->whereHas('members', fn ($q) => $q->where('users.id', $user->id))
            ->with(['kpis' => fn ($q) => $q->where('type', 'project')])
            ->get();
        $projectIds = $projects->pluck('id');

        // The 4 blocks below replace ~8 queries-per-project (activities x2,
        // budgetLines x2, a nested field-submissions lookup, risks x2) with
        // 4 grouped aggregate queries total, regardless of project count.
        $activityCountsByProject = Activity::whereIn('project_id', $projectIds)
            ->select('project_id', DB::raw('count(*) as total'), DB::raw("sum(case when status = 'completed' then 1 else 0 end) as completed"))
            ->groupBy('project_id')
            ->get()
            ->keyBy('project_id');

        $budgetTotalsByProject = BudgetLine::whereIn('project_id', $projectIds)
            ->select('project_id', DB::raw('sum(allocated) as allocated'), DB::raw('sum(spent) as spent'))
            ->groupBy('project_id')
            ->get()
            ->keyBy('project_id');

        $submissionCountsByProject = FieldSubmission::join('activities', 'activities.id', '=', 'field_submissions.activity_id')
            ->whereIn('activities.project_id', $projectIds)
            ->select('activities.project_id', DB::raw('count(*) as count'))
            ->groupBy('activities.project_id')
            ->pluck('count', 'project_id');

        $riskCountsByProject = Risk::whereIn('project_id', $projectIds)
            ->where('status', '!=', 'closed')
            ->selectRaw('project_id, count(*) as active_count, sum(case when score >= ? then 1 else 0 end) as critical_count', [Risk::HIGH_THRESHOLD])
            ->groupBy('project_id')
            ->get()
            ->keyBy('project_id');

        $projectsOverview = $projects->map(function (Project $project) use (
            $activityCountsByProject,
            $budgetTotalsByProject,
            $submissionCountsByProject,
            $riskCountsByProject
        ) {
            $activityCounts = $activityCountsByProject->get($project->id);
            $total = (int) ($activityCounts->total ?? 0);
            $completed = (int) ($activityCounts->completed ?? 0);
            $progress = $total > 0 ? round(($completed / $total) * 100) : 0;

            $budgetTotals = $budgetTotalsByProject->get($project->id);
            $allocated = (float) ($budgetTotals->allocated ?? 0);
            $spent = (float) ($budgetTotals->spent ?? 0);

            $kpiAchievement = $project->kpis->count()
                ? round($project->kpis->avg(fn ($kpi) => min(100, $kpi->calculatePerformance())), 1)
                : null;

            $riskCounts = $riskCountsByProject->get($project->id);

            return [
                'id' => $project->id,
                'name' => $project->name,
                'status' => $project->status,
                'progress' => $progress,
                'budget_consumption_rate' => $allocated > 0 ? round(($spent / $allocated) * 100, 1) : 0,
                'kpi_achievement_rate' => $kpiAchievement,
                // Aggregate count only — never raw GPS coordinates or photos for this role.
                'field_data_points_collected' => (int) ($submissionCountsByProject->get($project->id) ?? 0),
                // Aggregate only (Priority 4 of the Risk module correction) —
                // distinct from risk_score (the AIService composite 0-100
                // score below): this is a plain count of declared risks,
                // never individual title/description/mitigation.
                'risks_summary' => [
                    'active_risks_count' => (int) ($riskCounts->active_count ?? 0),
                    'critical_or_high_count' => (int) ($riskCounts->critical_count ?? 0),
                ],
                'narrative' => $this->donorNarrative($project, $progress, $kpiAchievement),
            ];
        });

        return [
            'projects' => $projectsOverview,
            'reports' => Report::whereIn('project_id', $projects->pluck('id'))
                ->where('status', 'generated')
                ->latest()
                ->limit(10)
                ->get(['id', 'project_id', 'title', 'type', 'created_at']),
        ];
    }

    /**
     * Plan §2.2 — same `?include_archived=true|false|only` contract as
     * ProjectController::index(), applied to the project-overview dashboards
     * (superAdmin/coordinator/seManager). Default 'false' leaves the
     * SoftDeletes global scope untouched — existing callers see no change.
     * Not wired into fieldAgent/accountant/donor: those are per-user
     * operational views (my tasks, pending expenses, funded projects), not
     * a project browser, so an archived toggle doesn't fit their intent.
     */
    private function applyArchivedFilter($query)
    {
        $includeArchived = (string) request()->string('include_archived', 'false');
        if ($includeArchived === 'only') {
            $query->onlyTrashed();
        } elseif ($includeArchived === 'true') {
            $query->withTrashed();
        } else {
            $query->whereNull('projects.deleted_at');
        }

        return $query;
    }

    /**
     * Aborts with 403 unless the authenticated user has one of the given roles
     * (super_admin always allowed through, for support/debugging purposes).
     */
    private function guard(string ...$roles): void
    {
        $role = auth()->user()->role;
        if ($role === 'super_admin') {
            return;
        }
        if (!in_array($role, $roles, true)) {
            abort(403, "Ce tableau de bord n'est pas accessible à votre rôle.");
        }
    }

    /**
     * @param  \Illuminate\Support\Collection<int, int>  $projectIds
     */
    private function aiInsightsFor($projectIds): array
    {
        $projects = Project::whereIn('id', $projectIds)->get(['id', 'name', 'risk_score']);

        return [
            'risk_scores' => $projects->sortByDesc('risk_score')->take(5)->values()->map(fn ($p) => [
                'project_id' => $p->id,
                'project_name' => $p->name,
                'risk_score' => $p->risk_score,
            ]),
            'recommendations' => \App\Models\AIRecommendation::whereIn('project_id', $projectIds)
                ->whereNull('read_at')
                ->latest('generated_at')
                ->limit(5)
                ->get(['id', 'project_id', 'type', 'content', 'confidence']),
        ];
    }

    private function donorNarrative(Project $project, float $progress, ?float $kpiAchievement): string
    {
        $kpiText = $kpiAchievement !== null
            ? "a atteint {$kpiAchievement}% de ses objectifs d'indicateurs"
            : "n'a pas encore d'indicateurs mesurés";

        return "Le projet \"{$project->name}\" est réalisé à {$progress}% et {$kpiText}.";
    }
}
