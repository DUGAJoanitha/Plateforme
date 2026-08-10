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
 * Sheet 2/4 of ProjectDetailExport — one row per budget line, the same
 * granularity as finance.vue's primary table and FinanceController::summary's
 * by_category breakdown. Expense counts by status are folded in as extra
 * columns rather than a second, differently-shaped table: a Maatwebsite
 * Excel sheet is one flat collection, so this is how "dépenses détaillées"
 * surfaces here without a mismatched row shape sharing the sheet.
 */
class ProjectFinanceSheet implements FromCollection, WithHeadings, WithMapping, WithTitle, ShouldAutoSize, WithStyles
{
    public function __construct(private readonly Project $project)
    {
    }

    public function collection()
    {
        return $this->project->budgetLines()->with('expenses')->get();
    }

    public function map($budgetLine): array
    {
        $allocated = (float) $budgetLine->allocated;
        $spent = (float) $budgetLine->spent;
        $balance = $allocated - $spent;
        $consumption = $allocated > 0 ? round(($spent / $allocated) * 100, 2) : 0;
        $expenses = $budgetLine->expenses;

        return [
            $budgetLine->category,
            number_format($allocated, 2, '.', ''),
            number_format($spent, 2, '.', ''),
            number_format($balance, 2, '.', ''),
            $consumption.'%',
            $expenses->where('status', 'validated')->count(),
            $expenses->where('status', 'pending')->count(),
            $expenses->where('status', 'rejected')->count(),
        ];
    }

    public function headings(): array
    {
        return [
            'Catégorie',
            'Alloué',
            'Dépensé',
            'Solde',
            'Consommation',
            'Dépenses validées',
            'Dépenses en attente',
            'Dépenses rejetées',
        ];
    }

    public function title(): string
    {
        return 'Finance';
    }

    public function styles(Worksheet $sheet)
    {
        return [
            1 => ['font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']], 'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '4A90E2']]],
        ];
    }
}
