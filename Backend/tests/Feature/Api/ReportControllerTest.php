<?php

namespace Tests\Feature\Api;

use App\Models\Project;
use App\Models\Report;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use Barryvdh\DomPDF\Facade\Pdf;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReportControllerTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        
        $org = \App\Models\Organisation::factory()->create();
        $this->user = User::factory()->create(['role' => 'coordinator', 'org_id' => $org->id]);
        $this->project = Project::factory()->create(['org_id' => $org->id]);
    }

    public function test_it_can_generate_pdf_report()
    {
        Storage::fake('public');
        
        Sanctum::actingAs($this->user, ['*']);
        $response = $this->postJson("/api/v1/projects/{$this->project->id}/reports/generate", [
            'type' => 'full',
            'format' => 'pdf',
        ]);

        $response->assertStatus(201);
        $response->assertJsonStructure(['data' => ['id', 'file_path']]);

        $report = Report::find($response->json('data.id'));
        $this->assertNotNull($report);
        $this->assertEquals('generated', $report->status);
        $this->assertEquals('pdf', $report->parameters['format']);
        
        Storage::disk('public')->assertExists($report->file_path);
    }

    public function test_it_can_generate_excel_report()
    {
        Excel::fake();
        Storage::fake('public');
        
        Sanctum::actingAs($this->user, ['*']);
        $response = $this->postJson("/api/v1/projects/{$this->project->id}/reports/generate", [
            'type' => 'full',
            'format' => 'excel',
        ]);

        $response->assertStatus(201);
        $report = Report::find($response->json('data.id'));
        
        $this->assertEquals('generated', $report->status);
        $this->assertEquals('excel', $report->parameters['format']);

        Excel::assertStored($report->file_path, 'public');
    }

    public function test_it_can_generate_a_funder_report_with_expense_detail(): void
    {
        Storage::fake('public');

        $this->project->update(['funder_name' => 'Coopération Suisse']);
        $budgetLine = \App\Models\BudgetLine::factory()->create(['project_id' => $this->project->id, 'category' => 'Logistique']);
        \App\Models\Expense::factory()->create([
            'budget_line_id' => $budgetLine->id,
            'status' => 'validated',
            'amount' => 150000,
            'description' => 'Achat carburant',
        ]);

        Sanctum::actingAs($this->user, ['*']);
        $response = $this->postJson("/api/v1/projects/{$this->project->id}/reports/generate", [
            'type' => 'funder',
            'format' => 'pdf',
        ]);

        $response->assertStatus(201);
        $report = Report::find($response->json('data.id'));
        $this->assertEquals('generated', $report->status);
        $this->assertEquals('funder', $report->type);
        Storage::disk('public')->assertExists($report->file_path);
    }

    public function test_it_can_download_report()
    {
        Storage::fake('public');
        $filePath = 'reports/test-report.pdf';
        Storage::disk('public')->put($filePath, 'fake pdf content');

        $report = Report::create([
            'project_id' => $this->project->id,
            'user_id' => $this->user->id,
            'title' => 'Test Report',
            'type' => 'full',
            'status' => 'generated',
            'file_path' => $filePath,
        ]);

        Sanctum::actingAs($this->user, ['*']);
        $response = $this->get("/api/v1/reports/{$report->id}/download");

        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_generate_accepts_an_optional_due_date(): void
    {
        Storage::fake('public');

        Sanctum::actingAs($this->user, ['*']);
        $response = $this->postJson("/api/v1/projects/{$this->project->id}/reports/generate", [
            'type' => 'full',
            'format' => 'pdf',
            'due_date' => now()->addDays(3)->toDateString(),
        ]);

        $response->assertStatus(201);
        $this->assertEquals(
            now()->addDays(3)->toDateString(),
            Report::find($response->json('data.id'))->due_date->toDateString(),
        );
    }

    public function test_send_report_reminders_notifies_the_requesting_user(): void
    {
        Report::create([
            'project_id' => $this->project->id,
            'user_id' => $this->user->id,
            'title' => 'Rapport échéance proche',
            'type' => 'summary',
            'status' => 'pending',
            'due_date' => now()->addDay()->toDateString(),
        ]);

        \Illuminate\Support\Facades\Artisan::call('reports:send-reminders');

        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->user->id,
            'type' => 'reminder',
        ]);
    }

    public function test_send_report_reminders_ignores_reports_beyond_the_window(): void
    {
        Report::create([
            'project_id' => $this->project->id,
            'user_id' => $this->user->id,
            'title' => 'Rapport échéance lointaine',
            'type' => 'summary',
            'status' => 'pending',
            'due_date' => now()->addDays(10)->toDateString(),
        ]);

        \Illuminate\Support\Facades\Artisan::call('reports:send-reminders');

        $this->assertDatabaseMissing('notifications', [
            'user_id' => $this->user->id,
            'type' => 'reminder',
        ]);
    }
}
