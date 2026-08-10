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
 * Sheet 3/4 of ProjectDetailExport — one row per KPIMeasure (the full
 * measurement history), not one row per KPI: "valeurs actuelles + historique"
 * needs the measurement trail, and the most recent row per KPI already reads
 * as its current value. A KPI with no measures yet still gets a single row
 * built from its own current_value/target_value so it isn't silently absent.
 */
class ProjectKpisSheet implements FromArray, WithHeadings, WithTitle, ShouldAutoSize, WithStyles
{
    public function __construct(private readonly Project $project)
    {
    }

    public function array(): array
    {
        $rows = [];

        // The two automatic aggregate KPIs ('financial'/'activity' — see
        // KPI::syncFromBudget()/syncFromActivities()) already have their own
        // dedicated representation (the Finance sheet, the activity
        // execution rate) — this sheet stays scoped to KPIs someone actually
        // defined as a project-level indicator.
        foreach ($this->project->kpis()->where('type', 'project')->with('measures')->get() as $kpi) {
            if ($kpi->measures->isEmpty()) {
                $rows[] = [$kpi->name, $kpi->unit, $kpi->target_value, $kpi->current_value, 'N/A', 'N/A'];
                continue;
            }

            foreach ($kpi->measures->sortBy('collected_at') as $measure) {
                $rows[] = [
                    $kpi->name,
                    $kpi->unit,
                    $kpi->target_value,
                    $measure->value,
                    $measure->collected_at?->format('Y-m-d') ?? 'N/A',
                    $measure->source === 'field_collection' ? 'Collecte terrain' : 'Manuel',
                ];
            }
        }

        return $rows;
    }

    public function headings(): array
    {
        return ['KPI', 'Unité', 'Cible', 'Valeur mesurée', 'Date de mesure', 'Source'];
    }

    public function title(): string
    {
        return 'KPIs';
    }

    public function styles(Worksheet $sheet)
    {
        return [
            1 => ['font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']], 'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '4A90E2']]],
        ];
    }
}
