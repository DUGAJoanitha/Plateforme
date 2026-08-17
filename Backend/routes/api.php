<?php

use App\Http\Controllers\Api\ActivityController;
use App\Http\Controllers\Api\AIController;
use App\Http\Controllers\Api\CheckInController;
use App\Http\Controllers\Api\CommentController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\FieldController;
use App\Http\Controllers\Api\FinanceController;
use App\Http\Controllers\Api\FunderController;
use App\Http\Controllers\Api\GoalController;
use App\Http\Controllers\Api\GoalGroupController;
use App\Http\Controllers\Api\KPIController;
use App\Http\Controllers\Api\MyWorkController;
use App\Http\Controllers\Api\NoteController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\OnboardingController;
use App\Http\Controllers\Api\OrganisationController;
use App\Http\Controllers\Api\PersonalTaskController;
use App\Http\Controllers\Api\ProgrammeController;
use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\ReportInsightsController;
use App\Http\Controllers\Api\RiskController;
use App\Http\Controllers\Api\AssumptionController;
use App\Http\Controllers\Api\LogframeEntryController;
use App\Http\Controllers\Api\TreasuryJournalController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\TrustedDeviceController;
use App\Http\Controllers\Auth\TwoFactorController;
use App\Models\Project;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;

/**
 * ============================================
 * PUBLIC ROUTES (No Authentication Required)
 * ============================================
 */
Route::prefix('v1/auth')->group(function () {
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1');
    Route::post('/forgot-password', [PasswordResetController::class, 'forgotPassword']);
    Route::post('/reset-password', [PasswordResetController::class, 'resetPassword']);
});

/**
 * Registered manually (not via bootstrap/app.php's `channels:` option, which
 * forces the 'web'/session middleware) so a Bearer-token client — the SPA or
 * the mobile app, both Sanctum-only, never session-authenticated — can pass
 * its token when Echo asks this endpoint to authorize a private channel
 * subscription. Channel authorization callbacks themselves live in
 * routes/channels.php, required from AppServiceProvider::boot().
 */
Broadcast::routes(['middleware' => ['auth:sanctum', 'abilities:*']]);

/**
 * ============================================
 * PROTECTED ROUTES (Authentication Required)
 * ============================================
 */
Route::middleware(['auth:sanctum'])->prefix('v1')->group(function () {

    // Reachable with a 2FA-pending temp_token (empty/'2fa-pending' ability only) — see
    // the `abilities:*` group below, which everything else requires a full token for.
    Route::prefix('auth')->group(function () {
        Route::post('/2fa/verify', [TwoFactorController::class, 'verify2FACode']);
        Route::post('/2fa/resend', [TwoFactorController::class, 'resendCode']);

        // Reachable by the `password_change_only`-scoped token issued when
        // must_change_password is set (see AuthController::login), as well as
        // by a normal full-access token (a voluntary password change from
        // settings). Named so EnsurePasswordIsChanged can exempt it.
        Route::post('/change-password', [PasswordResetController::class, 'changePassword'])->name('auth.change-password');
    });

    // Reachable by the `onboarding_only`-scoped token issued to a super_admin
    // whose organisation hasn't finished first-login setup (see
    // AuthController::login). Named so EnsureOnboardingIsComplete can exempt them.
    Route::prefix('onboarding')->group(function () {
        Route::get('/status', [OnboardingController::class, 'status'])->name('onboarding.status');
        Route::post('/complete', [OnboardingController::class, 'complete'])->name('onboarding.complete');
    });
});

/**
 * Every route below requires a FULL access token (ability '*') — a 2FA temp_token,
 * a password_change_only token, or an onboarding_only token (all created with a
 * restricted ability set) is rejected here, so none of them can be used to bypass
 * 2FA, a forced password change, or first-login onboarding to reach the rest of
 * the API. `password.changed` / `onboarding.completed` are a second,
 * account-flag-based check (see the matching middleware classes) — belt and braces.
 */
Route::middleware(['auth:sanctum', 'abilities:*', 'password.changed', 'onboarding.completed'])->prefix('v1')->group(function () {

    // Auth routes
    Route::prefix('auth')->group(function () {
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::post('/refresh', [AuthController::class, 'refresh']);
        Route::get('/sessions', [AuthController::class, 'sessions']);
        Route::delete('/sessions/{id}', [AuthController::class, 'revokeSession']);
        Route::get('/audit-logs', [AuthController::class, 'auditLogs']);

        // 2FA setup/management routes (require an already fully-authenticated user)
        Route::post('/2fa/enable', [TwoFactorController::class, 'enableTwoFactor']);
        Route::post('/2fa/verify-setup', [TwoFactorController::class, 'verifyTwoFactorSetup']);
        Route::post('/2fa/disable', [TwoFactorController::class, 'disableTwoFactor']);
        Route::get('/2fa/status', [TwoFactorController::class, 'check2FAStatus']);

        Route::get('/trusted-devices', [TrustedDeviceController::class, 'index']);
        Route::delete('/trusted-devices/{device}', [TrustedDeviceController::class, 'destroy']);
    });

    // ========== DASHBOARDS (role-differentiated, see DashboardController) ==========
    Route::get('/dashboard', [DashboardController::class, 'index']);
    Route::get('/admin/dashboard', [DashboardController::class, 'superAdmin']);
    Route::get('/coordinator/dashboard', [DashboardController::class, 'coordinator']);
    Route::get('/me-officer/dashboard', [DashboardController::class, 'seManager']);
    Route::get('/dashboard/se-manager/gantt', [DashboardController::class, 'seManagerGantt']);
    Route::get('/field-agent/dashboard', [DashboardController::class, 'fieldAgent']);
    Route::get('/accountant/dashboard', [DashboardController::class, 'accountant']);
    Route::get('/donor/dashboard', [DashboardController::class, 'donor']);

    // ========== ORGANISATIONS (multi-tenant, super_admin) ==========
    Route::prefix('organisations')->group(function () {
        Route::get('/', [OrganisationController::class, 'index']);
        Route::post('/', [OrganisationController::class, 'store']);
        Route::get('/{organisation}', [OrganisationController::class, 'show']);
        Route::put('/{organisation}', [OrganisationController::class, 'update']);
        Route::delete('/{organisation}', [OrganisationController::class, 'destroy']);
        Route::post('/{organisation}/logo', [OrganisationController::class, 'updateLogo']);
        Route::get('/{organisation}/audit-logs', [OrganisationController::class, 'auditLogs']);
        Route::get('/{organisation}/validation-rules', [OrganisationController::class, 'validationRule']);
        Route::put('/{organisation}/validation-rules', [OrganisationController::class, 'updateValidationRule']);
    });

    // ========== USERS ==========
    Route::prefix('users')->group(function () {
        Route::get('/', [UserController::class, 'index']);
        Route::post('/', [UserController::class, 'store']);
        Route::put('/{user}', [UserController::class, 'update']);
        Route::delete('/{user}', [UserController::class, 'destroy']);
    });

    // ========== PROGRAMMES (portfolios grouping multiple projects) ==========
    Route::prefix('programmes')->group(function () {
        Route::get('/', [ProgrammeController::class, 'index']);
        Route::post('/', [ProgrammeController::class, 'store']);
        Route::get('/{programme}', [ProgrammeController::class, 'show']);
        Route::put('/{programme}', [ProgrammeController::class, 'update']);
        Route::delete('/{programme}', [ProgrammeController::class, 'destroy']);
        Route::put('/{programme}/members', [ProgrammeController::class, 'syncMembers']);
        Route::get('/{programme}/kpis/aggregated', [ProgrammeController::class, 'aggregatedKpis']);
        Route::get('/{programme}/execution-overview', [ProgrammeController::class, 'executionOverview']);
    });

    // ========== NOTIFICATIONS ==========
    Route::prefix('notifications')->group(function () {
        Route::get('/', [NotificationController::class, 'index']);
        Route::get('/unread-count', [NotificationController::class, 'unreadCount']);
        Route::post('/{notification}/read', [NotificationController::class, 'markRead']);
        Route::post('/read-all', [NotificationController::class, 'markAllRead']);
    });

    // ========== NOTES (personal, see the centralized "+ Créer" button) ==========
    Route::prefix('notes')->group(function () {
        Route::get('/', [NoteController::class, 'index']);
        Route::post('/', [NoteController::class, 'store']);
        Route::delete('/{note}', [NoteController::class, 'destroy']);
    });

    // ========== PERSONAL TASKS (outside any project) ==========
    Route::prefix('personal-tasks')->group(function () {
        Route::get('/', [PersonalTaskController::class, 'index']);
        Route::post('/', [PersonalTaskController::class, 'store']);
        Route::put('/{personalTask}', [PersonalTaskController::class, 'update']);
        Route::delete('/{personalTask}', [PersonalTaskController::class, 'destroy']);
    });

    // ========== MON TRAVAIL (hub personnel) ==========
    Route::prefix('my-work')->group(function () {
        Route::get('/tasks', [MyWorkController::class, 'tasks']);
        Route::get('/created', [MyWorkController::class, 'created']);
        Route::get('/calendar-preferences', [MyWorkController::class, 'calendarPreferences']);
        Route::put('/calendar-preferences', [MyWorkController::class, 'updateCalendarPreferences']);
    });

    // Partie E: project-type catalogue for the creation screen and the "+" picker.
    Route::get('/project-types', [ProjectController::class, 'types']);

    // ========== PROJECTS ==========
    // Plan §2.1 — bind dédié pour la restauration : le route model binding
    // standard exclut les modèles soft-deletés (404), or restore() a besoin
    // de retrouver un projet archivé. Scopé à ce paramètre uniquement —
    // show/update/destroy gardent le binding strict par défaut.
    Route::bind('trashedProject', fn (string $value) => Project::withTrashed()->findOrFail($value));

    Route::prefix('projects')->group(function () {
        Route::get('/', [ProjectController::class, 'index']);
        Route::post('/', [ProjectController::class, 'store']);
        Route::get('/{project}', [ProjectController::class, 'show']);
        Route::put('/{project}', [ProjectController::class, 'update']);
        Route::delete('/{project}', [ProjectController::class, 'destroy']);
        Route::get('/{project}/dashboard', [ProjectController::class, 'dashboard']);
        Route::get('/{project}/performance-kpis', [ProjectController::class, 'performanceKpis']);
        Route::post('/{project}/duplicate', [ProjectController::class, 'duplicate']);
        Route::post('/{project}/team', [ProjectController::class, 'addTeamMember']);
        Route::delete('/{project}/team/{user}', [ProjectController::class, 'removeTeamMember']);
        Route::post('/{trashedProject}/restore', [ProjectController::class, 'restore']);

        // ========== ACTIVITIES (nested) ==========
        Route::prefix('{project}/activities')->group(function () {
            Route::get('/', [ActivityController::class, 'index']);
            Route::get('/kpis', [ActivityController::class, 'activityKpis']);
            Route::post('/', [ActivityController::class, 'store']);
            Route::put('/{activity}', [ActivityController::class, 'update']);
            Route::put('/{activity}/progress', [ActivityController::class, 'updateProgress']);
            Route::put('/{activity}/toggle-completion', [ActivityController::class, 'toggleCompletion']);
            Route::put('/{activity}/status', [ActivityController::class, 'setStatus']);
            Route::put('/{activity}/assignees', [ActivityController::class, 'syncAssignees']);
            Route::post('/{activity}/complete', [ActivityController::class, 'complete']);
            Route::post('/{activity}/block', [ActivityController::class, 'block']);
            Route::post('/{activity}/unblock', [ActivityController::class, 'unblock']);
            Route::get('/{activity}/dependencies', [ActivityController::class, 'dependencies']);
            Route::get('/{activity}/evidences', [ActivityController::class, 'evidences']);
            Route::get('/{activity}/attachments', [ActivityController::class, 'attachments']);
            Route::post('/{activity}/attachments', [ActivityController::class, 'storeAttachment']);
            Route::delete('/{activity}/attachments/{attachment}', [ActivityController::class, 'destroyAttachment']);
            Route::delete('/{activity}', [ActivityController::class, 'destroy']);
            Route::get('/{activity}/comments', [CommentController::class, 'forActivity']);
            Route::post('/{activity}/comments', [CommentController::class, 'storeForActivity']);
        });

        // ========== COMMENTS (project-level) ==========
        Route::get('/{project}/comments', [CommentController::class, 'forProject']);
        Route::post('/{project}/comments', [CommentController::class, 'storeForProject']);
        // A1 — climat bénéficiaires (analyse de sentiment).
        Route::get('/{project}/comments/sentiment-summary', [CommentController::class, 'sentimentSummary']);

        // ========== KPIs (nested) ==========
        Route::prefix('{project}/kpis')->group(function () {
            Route::get('/', [KPIController::class, 'index']);
            Route::post('/', [KPIController::class, 'store']);
            Route::get('/suggestions', [KPIController::class, 'suggestions']);
            Route::post('/generate-suggestions', [KPIController::class, 'generateSuggestions']);
            // A2 — extraction automatique d'indicateurs depuis du texte libre.
            Route::get('/extraction-suggestions', [KPIController::class, 'extractionSuggestions']);
            Route::put('/{kpi}', [KPIController::class, 'update']);
            Route::post('/{kpi}/measures', [KPIController::class, 'addMeasure']);
            Route::post('/{kpi}/measures/{measure}/breakdowns', [KPIController::class, 'addMeasureBreakdowns']);
            Route::get('/{kpi}/history', [KPIController::class, 'history']);
            Route::get('/{kpi}/performance', [KPIController::class, 'performance']);
            Route::delete('/{kpi}', [KPIController::class, 'destroy']);
        });

        // ========== FINANCE (nested) ==========
        Route::prefix('{project}/finance')->group(function () {
            Route::get('/budgets', [FinanceController::class, 'budgets']);
            Route::post('/budgets', [FinanceController::class, 'storeBudget']);
            // Plan §6.3 — bascule du blocage budgétaire sur une ligne.
            Route::put('/budgets/{budget}', [FinanceController::class, 'updateBudget']);
            Route::get('/summary', [FinanceController::class, 'summary']);
            Route::get('/monthly-series', [FinanceController::class, 'monthlySeries']);
            // Plan §F — burn-rate mensuel PAR ligne (pas juste global).
            Route::get('/budgets/{budget}/monthly-burn-rate', [FinanceController::class, 'monthlyBurnRate']);
            // Plan §B.5 — TEF/TEB/burn rate/IPC : indicateurs S&E hybrides
            // finance × avancement physique.
            Route::get('/indicators', [FinanceController::class, 'indicators']);
            Route::get('/expenses', [FinanceController::class, 'expenses']);
            Route::post('/budgets/{budget}/expenses', [FinanceController::class, 'submitExpense']);
            // Step 1 of 2 — coordinator's opportunity approval (ExpensePolicy::approve).
            Route::put('/expenses/{expense}/approve', [FinanceController::class, 'approveExpense']);
            Route::put('/expenses/{expense}/validate', [FinanceController::class, 'validateExpense']);
            Route::put('/expenses/{expense}/reject', [FinanceController::class, 'rejectExpense']);
            // Plan §6.2 — pièces jointes multiples sur une dépense.
            Route::post('/expenses/{expense}/attachments', [FinanceController::class, 'storeAttachments']);
            // Plan §6.3 — réallocations budgétaires (demande → décision).
            Route::get('/reallocations', [FinanceController::class, 'reallocationRequests']);
            Route::post('/reallocations', [FinanceController::class, 'requestReallocation']);
            Route::put('/reallocations/{reallocation}', [FinanceController::class, 'decideReallocation']);
            Route::get('/suggestions', [FinanceController::class, 'budgetSuggestions']);
            Route::post('/generate-suggestions', [FinanceController::class, 'generateBudgetSuggestions']);
            // B/C — OCR de facture : lit la photo, ne rien enregistrer — la
            // soumission de dépense reste un acte explicite et distinct.
            Route::post('/invoices/extract', [FinanceController::class, 'extractInvoice']);
        });

        // ========== JOURNAUX DE TRÉSORERIE (nested) — Plan §B.8 ==========
        Route::prefix('{project}/treasury-journals')->group(function () {
            Route::get('/', [TreasuryJournalController::class, 'index']);
            Route::post('/', [TreasuryJournalController::class, 'store']);
            Route::put('/{journal}', [TreasuryJournalController::class, 'update']);
            Route::delete('/{journal}', [TreasuryJournalController::class, 'destroy']);
        });

        // ========== FIELD FORMS & SUBMISSIONS (nested) ==========
        Route::prefix('{project}/field')->group(function () {
            Route::get('/forms', [FieldController::class, 'listForms']);
            Route::post('/forms', [FieldController::class, 'storeForm']);
            Route::get('/forms/{form}', [FieldController::class, 'showForm']);
            Route::put('/forms/{form}', [FieldController::class, 'updateForm']);
            Route::post('/forms/{form}/submit', [FieldController::class, 'submitData']);
            Route::get('/forms/{form}/submissions', [FieldController::class, 'getSubmissions']);
            // Project-wide (all forms), manager-only — backs the flagged-submissions review screen.
            Route::get('/submissions', [FieldController::class, 'listSubmissions']);
            Route::get('/submissions/{submission}', [FieldController::class, 'showSubmission']);
            Route::post('/submissions/{submission}/validate', [FieldController::class, 'validateSubmission']);
            Route::post('/submissions/{submission}/reject', [FieldController::class, 'rejectSubmission']);
            Route::post('/submissions/{submission}/clear-flag', [FieldController::class, 'clearFlag']);
            Route::get('/map-data', [FieldController::class, 'getLocationData']);
        });

        // ========== AI MODULE (nested under project) ==========
        Route::prefix('{project}/ai')->group(function () {
            // Only routes that actually call Gemini/OpenAI are throttled —
            // predict-risks/budget-forecast/recommendations below are pure
            // rule-based math or DB reads, no LLM cost to protect.
            Route::post('/analyze', [AIController::class, 'analyze'])->middleware('throttle:15,1');
            Route::post('/predict-risks', [AIController::class, 'predictRisks']);
            Route::post('/budget-forecast', [AIController::class, 'budgetForecast']);
            Route::get('/budget-forecast/accuracy', [AIController::class, 'budgetForecastAccuracy']);
            Route::get('/recommendations', [AIController::class, 'recommendations']);
        });

        // ========== REPORTS (nested under project) ==========
        Route::prefix('{project}/reports')->group(function () {
            Route::get('/', [ReportController::class, 'index']);
            Route::post('/generate', [ReportController::class, 'generate']);
        });

        // ========== CHECK-INS (nested under project) ==========
        Route::prefix('{project}/check-ins')->group(function () {
            Route::get('/', [CheckInController::class, 'index']);
            Route::post('/', [CheckInController::class, 'store']);
        });

        // ========== GOALS / OKR (nested under project) ==========
        Route::prefix('{project}/goal-groups')->group(function () {
            Route::get('/', [GoalGroupController::class, 'index']);
            Route::post('/', [GoalGroupController::class, 'store']);
            Route::delete('/{goalGroup}', [GoalGroupController::class, 'destroy']);
        });
        Route::prefix('{project}/goals')->group(function () {
            Route::get('/', [GoalController::class, 'index']);
            Route::post('/', [GoalController::class, 'store']);
            Route::put('/{goal}', [GoalController::class, 'update']);
            Route::delete('/{goal}', [GoalController::class, 'destroy']);
            Route::put('/{goal}/activities', [GoalController::class, 'syncActivities']);
            Route::put('/{goal}/kpis', [GoalController::class, 'syncKpis']);
            // Plan §I — suggestions IA d'activités depuis cet objectif.
            Route::get('/{goal}/activity-suggestions', [GoalController::class, 'activitySuggestions']);
            Route::post('/{goal}/generate-activity-suggestions', [GoalController::class, 'generateActivitySuggestions']);
        });

        // ========== RISKS (nested under project) ==========
        Route::prefix('{project}/risks')->group(function () {
            Route::get('/', [RiskController::class, 'index']);
            Route::post('/', [RiskController::class, 'store']);
            Route::get('/summary', [RiskController::class, 'summary']);
            Route::get('/score-history', [RiskController::class, 'scoreHistory']);
            Route::get('/suggestions', [RiskController::class, 'suggestions']);
            Route::post('/generate-suggestions', [RiskController::class, 'generateSuggestions']);
            // Module 3 — cartes de recommandation (mesures déjà éprouvées sur
            // un risque similaire) en attente de décision du coordinateur.
            Route::get('/mitigation-recommendations', [RiskController::class, 'mitigationRecommendations']);
        });

        // ========== ASSUMPTIONS (nested under project) — §5.4 ==========
        Route::prefix('{project}/assumptions')->group(function () {
            Route::get('/', [AssumptionController::class, 'index']);
            Route::post('/', [AssumptionController::class, 'store']);
        });

        // ========== LOGFRAME (nested under project) — §5.2 ==========
        Route::prefix('{project}/logframe')->group(function () {
            Route::get('/', [LogframeEntryController::class, 'index']);
            Route::post('/', [LogframeEntryController::class, 'store']);
            Route::put('/{entry}', [LogframeEntryController::class, 'update']);
            Route::delete('/{entry}', [LogframeEntryController::class, 'destroy']);
        });

        // ========== BAILLEURS & TRANCHES (nested under project) — Plan §B.6 ==========
        Route::prefix('{project}/funders')->group(function () {
            Route::get('/', [FunderController::class, 'index']);
            Route::post('/', [FunderController::class, 'store']);
            Route::put('/{projectFunder}', [FunderController::class, 'update']);
            Route::delete('/{projectFunder}', [FunderController::class, 'destroy']);
            Route::post('/{projectFunder}/tranches', [FunderController::class, 'storeTranche']);
            Route::put('/{projectFunder}/tranches/{tranche}', [FunderController::class, 'updateTranche']);
            Route::delete('/{projectFunder}/tranches/{tranche}', [FunderController::class, 'destroyTranche']);
            // Plan comptable imposé par le bailleur — catalogue de codes suggérés.
            Route::get('/{projectFunder}/account-codes', [FunderController::class, 'accountCodes']);
            Route::post('/{projectFunder}/account-codes', [FunderController::class, 'storeAccountCode']);
            Route::delete('/{projectFunder}/account-codes/{accountCode}', [FunderController::class, 'destroyAccountCode']);
            // Plan §D — règles d'éligibilité bailleur (jamais bloquantes).
            Route::get('/{projectFunder}/eligibility-rules', [FunderController::class, 'eligibilityRules']);
            Route::post('/{projectFunder}/eligibility-rules', [FunderController::class, 'storeEligibilityRule']);
            Route::delete('/{projectFunder}/eligibility-rules/{eligibilityRule}', [FunderController::class, 'destroyEligibilityRule']);
        });
    });

    // Assumption update/delete operate on the assumption itself (project scoping enforced in controller)
    Route::prefix('assumptions')->group(function () {
        Route::get('/{assumption}', [AssumptionController::class, 'show']);
        Route::put('/{assumption}', [AssumptionController::class, 'update']);
        Route::delete('/{assumption}', [AssumptionController::class, 'destroy']);
    });

    // Risk update/delete operate on the risk itself (project scoping enforced in controller)
    Route::prefix('risks')->group(function () {
        Route::get('/{risk}', [RiskController::class, 'show']);
        Route::put('/{risk}', [RiskController::class, 'update']);
        Route::delete('/{risk}', [RiskController::class, 'destroy']);
        // Module 3 — « Souhaitez-vous appliquer cette mesure ? » : oui / non.
        Route::post('/{risk}/apply-recommendation', [RiskController::class, 'applyRecommendation']);
        Route::post('/{risk}/dismiss-recommendation', [RiskController::class, 'dismissRecommendation']);
    });

    // Comment delete operates on the comment itself (project scoping enforced in controller)
    Route::delete('/comments/{comment}', [CommentController::class, 'destroy']);

    // Activity report generation operates on the activity itself (project scoping enforced in controller)
    Route::post('/activities/{activity}/generate-report', [ActivityController::class, 'generateReport']);
    Route::put('/activity-reports/{activityReport}/notes', [ActivityController::class, 'updateReportNotes']);
    Route::post('/activities/{activity}/remind/{user}', [ActivityController::class, 'remind']);

    // Budget suggestion accept/reject operate on the suggestion itself (project scoping enforced in controller)
    Route::prefix('budget-suggestions')->group(function () {
        Route::post('/{suggestion}/accept', [FinanceController::class, 'acceptBudgetSuggestion']);
        Route::post('/{suggestion}/reject', [FinanceController::class, 'rejectBudgetSuggestion']);
    });

    // Risk suggestion accept/reject operate on the suggestion itself (project scoping enforced in controller)
    Route::prefix('risk-suggestions')->group(function () {
        Route::post('/{suggestion}/accept', [RiskController::class, 'acceptSuggestion']);
        Route::post('/{suggestion}/reject', [RiskController::class, 'rejectSuggestion']);
    });

    // KPI suggestion accept/reject operate on the suggestion itself (project scoping enforced in controller)
    Route::prefix('kpi-suggestions')->group(function () {
        Route::post('/{suggestion}/accept', [KPIController::class, 'acceptSuggestion']);
        Route::post('/{suggestion}/reject', [KPIController::class, 'rejectSuggestion']);
    });

    // Activity suggestion accept/reject operate on the suggestion itself (project scoping enforced in controller)
    Route::prefix('activity-suggestions')->group(function () {
        Route::post('/{suggestion}/accept', [GoalController::class, 'acceptActivitySuggestion']);
        Route::post('/{suggestion}/reject', [GoalController::class, 'rejectActivitySuggestion']);
    });

    // A2 — extraction automatique d'indicateurs depuis du texte libre (distinct des kpi-suggestions ci-dessus).
    Route::prefix('kpi-extraction-suggestions')->group(function () {
        Route::post('/{suggestion}/accept', [KPIController::class, 'acceptExtractionSuggestion']);
        Route::post('/{suggestion}/reject', [KPIController::class, 'rejectExtractionSuggestion']);
    });

    // ========== BATCH SYNC (for offline support) ==========
    Route::post('/field/sync-batch', [FieldController::class, 'syncBatch']);

    // ========== AI GLOBAL ENDPOINTS ==========
    Route::prefix('ai')->group(function () {
        Route::get('/status', [AIController::class, 'status']);
        // throttle:15,1 — these two are the ones that actually call
        // Gemini/OpenAI; a free-tier quota has no room for an unbounded
        // client (or a bug in a retry loop) to burn it in minutes.
        Route::post('/chat', [AIController::class, 'chat'])->middleware('throttle:15,1');
        Route::post('/analyze', [AIController::class, 'contextualAnalyze'])->middleware('throttle:15,1');
        Route::delete('/recommendations/{recommendation}', [AIController::class, 'markRead']);
    });

    // ========== REPORTS GLOBAL ==========
    Route::prefix('reports')->group(function () {
        Route::get('/{report}/download', [ReportController::class, 'download']);
        Route::delete('/{report}', [ReportController::class, 'destroy']);
        Route::get('/tasks', [ReportInsightsController::class, 'tasks']);
        Route::get('/projects-overview', [ReportInsightsController::class, 'projectsOverview']);
        Route::get('/workload', [ReportInsightsController::class, 'workload']);
    });
});

// Health check endpoint
Route::get('/health', function () {
    return response()->json([
        'status' => 'healthy',
        'timestamp' => now(),
    ]);
});
