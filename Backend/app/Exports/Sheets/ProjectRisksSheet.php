<?php

namespace App\Exports\Sheets;

use App\Models\Project;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Sheet 4/4 of ProjectDetailExport — the full risk register, every risk
 * regardless of status. Unlike the PDF's "active risks only, capped at 5
 * outside full mode" reader-facing summary (space-constrained), this Excel
 * sheet is meant to be the exhaustive backing data.
 */
class ProjectRisksSheet implements FromCollection, WithHeadings, WithMapping, WithTitle, ShouldAutoSize, WithStyles
{
    public function __construct(private readonly Project $project)
    {
    }

    public function collection()
    {
        return $this->project->risks()->latest()->get();
    }

    public function map($risk): array
    {
        return [
            $risk->title,
            $risk->category,
            $risk->probability,
            $risk->impact,
            $risk->getRiskLevel(),
            $risk->status,
            $risk->mitigation ?: '—',
        ];
    }

    public function headings(): array
    {
        return ['Risque', 'Catégorie', 'Probabilité', 'Impact', 'Niveau', 'Statut', 'Atténuation'];
    }

    public function title(): string
    {
        return 'Risques';
    }

    public function styles(Worksheet $sheet)
    {
        return [
            1 => ['font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']], 'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '4A90E2']]],
        ];
    }
}
