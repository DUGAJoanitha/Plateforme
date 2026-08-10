<?php

namespace Tests\Feature\Api;

use App\Models\Activity;
use App\Models\FieldForm;
use App\Models\FieldSubmission;
use App\Models\Goal;
use App\Models\KPI;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * "Mon travail" (MyWorkController::tasks()) and the field-collection UI both
 * treat an activity as "mine" whether I'm the sole responsible_id or an
 * activity_user pivot assignee (multi-assignee). Several other places only
 * ever checked responsible_id, silently hiding forms/submissions/KPIs/
 * dashboard data from an agent the app itself already shows the activity
 * to — this file locks in the fix across all of them.
 */
class PivotAssigneeVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private Project $project;
    private User $pivotAgent;
    private Activity $activity;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $this->org->id]);
        $goal = Goal::factory()->create(['project_id' => $this->project->id]);
        $otherAgent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $this->pivotAgent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);

        // Assigned only via the activity_user pivot — never responsible_id.
        $this->activity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'goal_id' => $goal->id,
            'responsible_id' => $otherAgent->id,
            'status' => 'in_progress',
        ]);
        $this->activity->assignees()->attach($this->pivotAgent->id);

        Sanctum::actingAs($this->pivotAgent, ['*']);
    }

    public function test_pivot_assignee_can_list_field_forms(): void
    {
        FieldForm::factory()->create(['project_id' => $this->project->id]);

        $this->getJson("/api/v1/projects/{$this->project->id}/field/forms")->assertStatus(200);
    }

    public function test_pivot_assignee_can_view_the_map_data_endpoint(): void
    {
        $this->getJson("/api/v1/projects/{$this->project->id}/field/map-data")->assertStatus(200);
    }

    public function test_pivot_assignee_sees_kpis_linked_via_their_activity(): void
    {
        $form = FieldForm::factory()->create(['project_id' => $this->project->id]);
        $kpi = KPI::factory()->create(['project_id' => $this->project->id]);
        $form->update(['kpi_id' => $kpi->id, 'kpi_value_field' => 'value']);
        FieldSubmission::factory()->create([
            'form_id' => $form->id,
            'activity_id' => $this->activity->id,
            'agent_id' => $this->pivotAgent->id,
        ]);

        $response = $this->getJson("/api/v1/projects/{$this->project->id}/kpis");

        $response->assertStatus(200);
        $this->assertContains($kpi->id, collect($response->json('data'))->pluck('id')->all());
    }

    public function test_pivot_assignees_activity_appears_on_their_own_field_agent_dashboard(): void
    {
        $response = $this->getJson('/api/v1/field-agent/dashboard');

        $response->assertStatus(200);
        $myActivities = collect($response->json('data.my_activities'));
        $this->assertContains($this->activity->id, $myActivities->pluck('id')->all());
    }

    /**
     * A field_agent can be assigned across several projects — the dashboard
     * must say which project each activity belongs to, not just its name.
     */
    public function test_field_agent_dashboard_activities_include_the_project_name(): void
    {
        $response = $this->getJson('/api/v1/field-agent/dashboard');

        $response->assertStatus(200);
        $mine = collect($response->json('data.my_activities'))->firstWhere('id', $this->activity->id);
        $this->assertSame($this->project->name, $mine['project_name']);
    }
}
