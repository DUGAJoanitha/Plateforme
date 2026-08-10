<?php

namespace App\Exports;

use App\Exports\Sheets\ProjectFinanceSheet;
use App\Exports\Sheets\ProjectKpisSheet;
use App\Exports\Sheets\ProjectRisksSheet;
use App\Exports\Sheets\ProjectSummarySheet;
use App\Models\Project;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * Detailed single-project workbook (Résumé/Finance/KPIs/Risques) used by
 * ReportGenerationService for format=excel reports — every report is scoped
 * to exactly one project, unlike ProjectStatusExport (kept unmodified),
 * which stays the flat multi-project status list used nowhere else.
 */
class ProjectDetailExport implements WithMultipleSheets
{
    public function __construct(
        private readonly Project $project,
        private readonly array $stats,
    ) {
    }

    public function sheets(): array
    {
        return [
            'Résumé' => new ProjectSummarySheet($this->project, $this->stats),
            'Finance' => new ProjectFinanceSheet($this->project),
            'KPIs' => new ProjectKpisSheet($this->project),
            'Risques' => new ProjectRisksSheet($this->project),
        ];
    }
}
