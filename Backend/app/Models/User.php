<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasFactory, Notifiable, HasApiTokens;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'org_id',
        'role',
        'phone',
        'bio',
        'avatar_url',
        'notification_preferences',
        'calendar_preferences',
        'is_active',
        'must_change_password',
        'fcm_token',
        'last_login_at',
        'two_factor_secret',
        'two_factor_enabled',
        'two_factor_confirmed_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'two_factor_enabled' => 'boolean',
        'is_active' => 'boolean',
        'must_change_password' => 'boolean',
        'last_login_at' => 'datetime',
        'two_factor_confirmed_at' => 'datetime',
        'notification_preferences' => 'array',
        'calendar_preferences' => 'array',
    ];

    /**
     * Get the organisation this user belongs to
     */
    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class, 'org_id');
    }

    /**
     * Get all activities assigned to this user
     */
    public function assignedActivities(): HasMany
    {
        return $this->hasMany(Activity::class, 'responsible_id');
    }

    /**
     * Get all KPI measurements collected by this user
     */
    public function collectedMeasures(): HasMany
    {
        return $this->hasMany(KPIMeasure::class, 'collected_by');
    }

    /**
     * Get all expenses submitted by this user
     */
    public function submittedExpenses(): HasMany
    {
        return $this->hasMany(Expense::class, 'submitted_by');
    }

    /**
     * Get all expenses validated by this user
     */
    public function validatedExpenses(): HasMany
    {
        return $this->hasMany(Expense::class, 'validated_by');
    }

    /**
     * Get all field submissions made by this agent
     */
    public function fieldSubmissions(): HasMany
    {
        return $this->hasMany(FieldSubmission::class, 'agent_id');
    }

    /**
     * Get all notifications for this user
     */
    public function notifications(): HasMany
    {
        return $this->hasMany(Notification::class, 'user_id');
    }

    /**
     * Get all personal quick notes for this user (never shared, never
     * project-linked — see NoteController).
     */
    public function notes(): HasMany
    {
        return $this->hasMany(Note::class, 'user_id');
    }

    /**
     * Get all personal tasks for this user (outside any project — see
     * PersonalTaskController).
     */
    public function personalTasks(): HasMany
    {
        return $this->hasMany(PersonalTask::class, 'user_id');
    }

    /**
     * Programmes (portfolios) this user is a member of at the group level —
     * distinct from being assigned to individual activities within a project.
     */
    public function programmes(): BelongsToMany
    {
        return $this->belongsToMany(Programme::class, 'programme_user');
    }

    /**
     * Get all audit logs for this user
     */
    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class, 'user_id');
    }

    /**
     * Check if user has a specific role
     */
    public function hasRole($role): bool
    {
        return $this->role === $role;
    }

    /**
     * Check if user has any of the given roles
     */
    public function hasAnyRole(...$roles): bool
    {
        return in_array($this->role, $roles);
    }

    /**
     * Check if user can perform an action (permission check)
     */
    public function can($ability, $arguments = []): bool
    {
        // Historically a broad ad hoc permission map; every ability string that
        // used to live here for Budget/Expense/KPI has since been migrated to a
        // real, enforced Policy (BudgetLinePolicy, ExpensePolicy, KPIPolicy — see
        // AppServiceProvider). Removed rather than left dead, to avoid the same
        // "declared but never checked" confusion those caused. 'validate_data'
        // is the only ability still actually read anywhere (see
        // FieldController::validateSubmission) — it has no dedicated Policy yet.
        $rolePermissions = [
            'super_admin' => ['*'],
            'coordinator' => ['validate_data'],
            'se_manager' => ['validate_data'],
            'field_agent' => [],
            'accountant' => [],
            // 'funder' merged into 'partner' — see 2026_07_27_014516_merge_funder_role_into_partner.php.
            'partner' => [],
        ];

        $userPermissions = $rolePermissions[$this->role] ?? [];

        return in_array('*', $userPermissions) || in_array($ability, $userPermissions);
    }

    /**
     * Route notifications for the Vonage channel.
     *
     * @param  \Illuminate\Notifications\Notification  $notification
     * @return string|null
     */
    public function routeNotificationForVonage($notification)
    {
        return $this->phone;
    }

    /**
     * Route notifications for the FCM channel.
     *
     * @param  \Illuminate\Notifications\Notification  $notification
     * @return string|null
     */
    public function routeNotificationForFcm($notification)
    {
        return $this->fcm_token;
    }
}
