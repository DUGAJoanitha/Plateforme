<?php

namespace App\Exports\Sheets;

use App\Models\Project;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Sheet 1/4 of ProjectDetailExport — the same figures as the PDF's executive
 * summary (ReportGenerationService's $stats), as a plain key/value table.
 */
class ProjectSummarySheet implements FromArray, WithHeadings, WithTitle, ShouldAutoSize, WithStyles
{
    public function __construct(
        private readonly Project $project,
        private readonly array $stats,
    ) {
    }

    public function array(): array
    {
        return [
            ['Projet', $this->project->name],
            ['Organisation', $this->project->organisation?->name ?? 'N/A'],
            ['Statut', $this->project->status],
            ['Date de début', $this->project->start_date?->format('Y-m-d') ?? 'N/A'],
            ['Date de fin', $this->project->end_date?->format('Y-m-d') ?? 'N/A'],
            ['Avancement global (%)', $this->stats['progress_pct']],
            ['Budget consommé (%)', $this->stats['budget_pct']],
            ['KPIs dans la cible', "{$this->stats['kpi_on_track']}/{$this->stats['kpi_total']}"],
            ['Activités en retard', $this->stats['delayed_activities']],
        ];
    }

    public function headings(): array
    {
        return ['Indicateur', 'Valeur'];
    }

    public function title(): string
    {
        return 'Résumé';
    }

    public function styles(Worksheet $sheet)
    {
        return [
            1 => ['font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']], 'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '4A90E2']]],
        ];
    }
}
