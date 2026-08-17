<?php

namespace App\Providers;

use App\Models\Activity;
use App\Models\Assumption;
use App\Models\BudgetLine;
use App\Models\BudgetReallocationRequest;
use App\Models\Expense;
use App\Models\FieldForm;
use App\Models\FieldSubmission;
use App\Models\FunderAccountCode;
use App\Models\FunderEligibilityRule;
use App\Models\FunderTranche;
use App\Models\KPI;
use App\Models\LogframeEntry;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectFunder;
use App\Models\Report;
use App\Models\Risk;
use App\Models\TreasuryJournal;
use App\Models\User;
use App\Policies\ActivityPolicy;
use App\Policies\AssumptionPolicy;
use App\Policies\BudgetLinePolicy;
use App\Policies\BudgetReallocationRequestPolicy;
use App\Policies\ExpensePolicy;
use App\Policies\FieldFormPolicy;
use App\Policies\FieldSubmissionPolicy;
use App\Policies\FunderAccountCodePolicy;
use App\Policies\FunderEligibilityRulePolicy;
use App\Policies\FunderTranchePolicy;
use App\Policies\KPIPolicy;
use App\Policies\LogframeEntryPolicy;
use App\Policies\OrganisationPolicy;
use App\Policies\ProjectFunderPolicy;
use App\Policies\ProjectPolicy;
use App\Policies\ReportPolicy;
use App\Policies\RiskPolicy;
use App\Policies\TreasuryJournalPolicy;
use App\Policies\UserPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // App\Listeners\LogAuthenticationActivity is auto-discovered by Laravel's
        // event discovery (handle{Event} method naming convention) — no manual
        // Event::listen() needed here.
        Gate::policy(Organisation::class, OrganisationPolicy::class);
        Gate::policy(User::class, UserPolicy::class);
        Gate::policy(BudgetLine::class, BudgetLinePolicy::class);
        Gate::policy(BudgetReallocationRequest::class, BudgetReallocationRequestPolicy::class);
        Gate::policy(Expense::class, ExpensePolicy::class);
        Gate::policy(KPI::class, KPIPolicy::class);
        Gate::policy(FieldForm::class, FieldFormPolicy::class);
        Gate::policy(FieldSubmission::class, FieldSubmissionPolicy::class);
        Gate::policy(Risk::class, RiskPolicy::class);
        Gate::policy(Assumption::class, AssumptionPolicy::class);
        Gate::policy(LogframeEntry::class, LogframeEntryPolicy::class);
        Gate::policy(Activity::class, ActivityPolicy::class);
        Gate::policy(Report::class, ReportPolicy::class);
        Gate::policy(Project::class, ProjectPolicy::class);
        Gate::policy(ProjectFunder::class, ProjectFunderPolicy::class);
        Gate::policy(FunderTranche::class, FunderTranchePolicy::class);
        Gate::policy(FunderAccountCode::class, FunderAccountCodePolicy::class);
        Gate::policy(FunderEligibilityRule::class, FunderEligibilityRulePolicy::class);
        Gate::policy(TreasuryJournal::class, TreasuryJournalPolicy::class);

        // Channel authorization callbacks (Broadcast::channel(...)) only —
        // the /broadcasting/auth route itself is registered manually in
        // routes/api.php under Sanctum, not here, since withRouting()'s
        // built-in `channels:` option forces the 'web' (session) middleware,
        // which a Bearer-token API/mobile client can never satisfy.
        require base_path('routes/channels.php');
    }
}
