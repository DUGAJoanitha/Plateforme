<?php

namespace Tests\Feature\Api;

use App\Exports\Sheets\ProjectFinanceSheet;
use App\Exports\Sheets\ProjectKpisSheet;
use App\Exports\Sheets\ProjectRisksSheet;
use App\Exports\Sheets\ProjectSummarySheet;
use App\Models\BudgetLine;
use App\Models\Expense;
use App\Models\KPI;
use App\Models\KPIMeasure;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\Report;
use App\Models\Risk;
use App\Models\User;
use App\Services\ReportGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * Task 2: ProjectDetailExport (4-sheet single-project workbook), used for
 * format=excel reports instead of ProjectStatusExport. Sheet classes are
 * unit-tested directly for calculation correctness, and the full pipeline is
 * tested once end-to-end (Excel is NOT faked here, unlike ReportControllerTest's
 * generic excel test, specifically so the real generated file can be reloaded
 * and its sheets/cells inspected).
 */
class ProjectDetailExportTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $org->id]);
    }

    // ── Sheet unit tests ────────────────────────────────────────────────────

    public function test_summary_sheet_reports_the_same_stats_as_the_pdf_header(): void
    {
        $stats = ['progress_pct' => 42, 'budget_pct' => 61, 'kpi_on_track' => 3, 'kpi_total' => 5, 'delayed_activities' => 2];

        $rows = (new ProjectSummarySheet($this->project, $stats))->array();
        $indexed = collect($rows)->pluck(1, 0);

        $this->assertSame($this->project->name, $indexed['Projet']);
        $this->assertSame(42, $indexed['Avancement global (%)']);
        $this->assertSame(61, $indexed['Budget consommé (%)']);
        $this->assertSame('3/5', $indexed['KPIs dans la cible']);
        $this->assertSame(2, $indexed['Activités en retard']);
    }

    public function test_finance_sheet_computes_balance_consumption_and_expense_counts_per_line(): void
    {
        $budget = BudgetLine::factory()->create([
            'project_id' => $this->project->id,
            'category' => 'Logistique',
            'allocated' => 1000,
            'spent' => 400,
        ]);
        Expense::factory()->create(['budget_line_id' => $budget->id, 'status' => 'validated']);
        Expense::factory()->create(['budget_line_id' => $budget->id, 'status' => 'validated']);
        Expense::factory()->create(['budget_line_id' => $budget->id, 'status' => 'pending']);
        Expense::factory()->create(['budget_line_id' => $budget->id, 'status' => 'rejected']);

        $sheet = new ProjectFinanceSheet($this->project);
        $row = $sheet->map($sheet->collection()->first());

        $this->assertSame(['Logistique', '1000.00', '400.00', '600.00', '40%', 2, 1, 1], $row);
    }

    public function test_kpis_sheet_lists_one_row_per_measure_and_falls_back_for_kpis_without_measures(): void
    {
        $withMeasures = KPI::factory()->create(['project_id' => $this->project->id, 'name' => 'Bénéficiaires formés', 'unit' => 'personnes', 'target_value' => 100]);
        KPIMeasure::factory()->create(['kpi_id' => $withMeasures->id, 'value' => 20, 'collected_at' => now()->subDays(10)]);
        KPIMeasure::factory()->create(['kpi_id' => $withMeasures->id, 'value' => 55, 'collected_at' => now()]);

        $withoutMeasures = KPI::factory()->create(['project_id' => $this->project->id, 'name' => 'Sans mesure', 'current_value' => 0, 'target_value' => 50]);

        $rows = (new ProjectKpisSheet($this->project))->array();

        $measureRows = collect($rows)->where(0, 'Bénéficiaires formés')->values();
        $this->assertCount(2, $measureRows);
        $this->assertSame(20.0, $measureRows[0][3]);
        $this->assertSame(55.0, $measureRows[1][3]);

        $fallbackRow = collect($rows)->firstWhere(0, 'Sans mesure');
        $this->assertSame(['Sans mesure', $withoutMeasures->unit, $withoutMeasures->target_value, $withoutMeasures->current_value, 'N/A', 'N/A'], $fallbackRow);
    }

    public function test_risks_sheet_lists_every_risk_regardless_of_status_with_computed_level(): void
    {
        Risk::factory()->create([
            'project_id' => $this->project->id,
            'title' => 'Inondation',
            'category' => 'Logistique',
            'probability' => 5,
            'impact' => 5,
            'status' => 'identified',
            'mitigation' => 'Plan de contingence',
        ]);
        Risk::factory()->create([
            'project_id' => $this->project->id,
            'title' => 'Risque clôturé',
            'probability' => 1,
            'impact' => 1,
            'status' => 'closed',
        ]);

        $rows = collect((new ProjectRisksSheet($this->project))->collection())
            ->map(fn ($risk) => (new ProjectRisksSheet($this->project))->map($risk));

        $this->assertCount(2, $rows, 'the Excel register is exhaustive, unlike the PDF which excludes closed risks');
        $flood = $rows->firstWhere(0, 'Inondation');
        $this->assertSame(['Inondation', 'Logistique', 5, 5, 'CRITICAL', 'identified', 'Plan de contingence'], $flood);
    }

    // ── End-to-end: real workbook, 4 sheets ─────────────────────────────────

    public function test_generating_an_excel_report_produces_a_workbook_with_the_four_expected_sheets(): void
    {
        Storage::fake('public');

        $budget = BudgetLine::factory()->create(['project_id' => $this->project->id, 'category' => 'Formation', 'allocated' => 2000, 'spent' => 500]);
        Expense::factory()->create(['budget_line_id' => $budget->id, 'status' => 'validated']);
        $kpi = KPI::factory()->create(['project_id' => $this->project->id, 'name' => 'Taux de formation', 'target_value' => 100]);
        KPIMeasure::factory()->create(['kpi_id' => $kpi->id, 'value' => 30]);
        Risk::factory()->create(['project_id' => $this->project->id, 'title' => 'Retard fournisseur', 'probability' => 4, 'impact' => 4, 'status' => 'identified']);

        $user = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'coordinator']);
        Sanctum::actingAs($user, ['*']);

        $response = $this->postJson("/api/v1/projects/{$this->project->id}/reports/generate", [
            'type' => 'full',
            'format' => 'excel',
        ]);

        $response->assertStatus(201)->assertJsonPath('data.status', 'generated');

        $report = Report::find($response->json('data.id'));
        $path = Storage::disk('public')->path($report->file_path);

        $spreadsheet = IOFactory::load($path);

        $this->assertSame(['Résumé', 'Finance', 'KPIs', 'Risques'], $spreadsheet->getSheetNames());

        $summarySheet = $spreadsheet->getSheetByName('Résumé');
        $this->assertSame($this->project->name, $summarySheet->getCell('B2')->getValue());

        $financeSheet = $spreadsheet->getSheetByName('Finance');
        $this->assertSame('Formation', $financeSheet->getCell('A2')->getValue());

        $kpisSheet = $spreadsheet->getSheetByName('KPIs');
        $this->assertSame('Taux de formation', $kpisSheet->getCell('A2')->getValue());

        $risksSheet = $spreadsheet->getSheetByName('Risques');
        $this->assertSame('Retard fournisseur', $risksSheet->getCell('A2')->getValue());
        $this->assertSame('HIGH', $risksSheet->getCell('E2')->getValue());
    }
}
