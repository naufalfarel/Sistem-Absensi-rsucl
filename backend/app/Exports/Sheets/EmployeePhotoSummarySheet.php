<?php

namespace App\Exports\Sheets;

use App\Exports\Concerns\ResolvesExportLogo;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomStartCell;
use Maatwebsite\Excel\Concerns\WithDrawings;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class EmployeePhotoSummarySheet implements FromCollection, WithHeadings, WithColumnWidths, WithStyles, WithDrawings, WithCustomStartCell, WithEvents, WithTitle
{
    use ResolvesExportLogo;

    /**
     * @param array<int, array{department_name: string, pj_names: string, active_count: int, with_photo: int, without_photo: int}> $summaryRows
     */
    public function __construct(
        private readonly array $summaryRows,
        private readonly int $totalUniqueActiveEmployees,
    ) {
    }

    public function title(): string
    {
        return 'Ringkasan Unit Kerja';
    }

    public function startCell(): string
    {
        return 'A7';
    }

    public function headings(): array
    {
        return [
            'No',
            'Unit Kerja',
            'PJ Bagian',
            'Pegawai Aktif Unit',
            'Foto Tersedia',
            'Belum Ada Foto',
        ];
    }

    public function collection()
    {
        $rows = [];
        foreach ($this->summaryRows as $index => $row) {
            $rows[] = [
                $index + 1,
                $row['department_name'],
                $row['pj_names'] !== '' ? $row['pj_names'] : '-',
                $row['active_count'],
                $row['with_photo'],
                $row['without_photo'],
            ];
        }

        if (!empty($rows)) {
            $rows[] = [
                '',
                'TOTAL SELURUH UNIT KERJA',
                '',
                $this->totalUniqueActiveEmployees,
                array_sum(array_column($this->summaryRows, 'with_photo')),
                array_sum(array_column($this->summaryRows, 'without_photo')),
            ];
        }

        return collect($rows);
    }

    public function columnWidths(): array
    {
        return [
            'A' => 6,
            'B' => 32,
            'C' => 30,
            'D' => 20,
            'E' => 16,
            'F' => 16,
        ];
    }

    public function drawings()
    {
        return $this->buildLogoDrawing();
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            7 => [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 11],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '15803D']],
                'alignment' => [
                    'horizontal' => Alignment::HORIZONTAL_CENTER,
                    'vertical'   => Alignment::VERTICAL_CENTER,
                    'wrapText'   => true,
                ],
            ],
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event): void {
                $sheet = $event->sheet->getDelegate();

                $sheet->mergeCells('C1:F1');
                $sheet->mergeCells('C2:F2');
                $sheet->mergeCells('C3:F3');
                $sheet->setCellValue('C1', 'PT. CEMPAKA LIMA UTAMA');
                $sheet->setCellValue('C2', 'RUMAH SAKIT UMUM CEMPAKA LIMA');
                $sheet->setCellValue('C3', 'REKAP KELENGKAPAN FOTO PEGAWAI AKTIF PER UNIT KERJA');

                $sheet->getStyle('C1:F1')->applyFromArray([
                    'font' => ['bold' => true, 'size' => 11],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_RIGHT],
                ]);
                $sheet->getStyle('C2:F2')->applyFromArray([
                    'font' => ['bold' => true, 'size' => 14, 'color' => ['rgb' => 'DC2626']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_RIGHT],
                ]);
                $sheet->getStyle('C3:F3')->applyFromArray([
                    'font' => ['bold' => true, 'size' => 9.5, 'color' => ['rgb' => '4B5563']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_RIGHT],
                ]);

                $sheet->mergeCells('A4:F4');
                $sheet->getStyle('A4:F4')->getBorders()->getBottom()
                    ->setBorderStyle(Border::BORDER_DOUBLE)
                    ->getColor()->setRGB('000000');

                $printedAt = now('Asia/Jakarta')->translatedFormat('d F Y H:i') . ' WIB';
                $totalUnits = count($this->summaryRows);
                $sheet->mergeCells('A5:F5');
                $sheet->setCellValue(
                    'A5',
                    "Status: Pegawai Aktif  |  Total Unit Kerja: {$totalUnits}  |  Total Pegawai Aktif: {$this->totalUniqueActiveEmployees}  |  Dicetak: {$printedAt}",
                );
                $sheet->getStyle('A5:F5')->applyFromArray([
                    'font' => ['bold' => true, 'size' => 9.5, 'color' => ['rgb' => '1F2937']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F3F4F6']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER],
                ]);
                $sheet->getRowDimension(5)->setRowHeight(22);
                $sheet->getRowDimension(6)->setRowHeight(8);
                $sheet->getRowDimension(7)->setRowHeight(26);

                $rowCount = count($this->summaryRows);
                if ($rowCount === 0) {
                    $sheet->mergeCells('A8:F8');
                    $sheet->setCellValue('A8', 'Belum ada data unit kerja atau pegawai aktif.');
                    $sheet->getStyle('A8:F8')->applyFromArray([
                        'font' => ['italic' => true, 'color' => ['rgb' => '6B7280']],
                        'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
                    ]);
                    $sheet->getRowDimension(8)->setRowHeight(28);
                    $highestRow = 8;
                } else {
                    $highestRow = 7 + $rowCount + 1; // Termasuk baris total
                    for ($r = 8; $r < $highestRow; $r++) {
                        $sheet->getRowDimension($r)->setRowHeight(22);
                    }
                    $sheet->getStyle("A8:A{$highestRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    $sheet->getStyle("D8:F{$highestRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    $sheet->getStyle("A8:F{$highestRow}")->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);

                    // Baris total
                    $sheet->mergeCells("B{$highestRow}:C{$highestRow}");
                    $sheet->getStyle("A{$highestRow}:F{$highestRow}")->applyFromArray([
                        'font' => ['bold' => true, 'color' => ['rgb' => '065F46']],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'ECFDF5']],
                    ]);
                    $sheet->getRowDimension($highestRow)->setRowHeight(24);
                    $sheet->freezePane('A8');
                }

                $sheet->getStyle("A7:F{$highestRow}")->getBorders()->getAllBorders()
                    ->setBorderStyle(Border::BORDER_THIN)
                    ->getColor()->setRGB('D1D5DB');

                $sheet->getPageSetup()
                    ->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
                    ->setFitToWidth(1)
                    ->setFitToHeight(0);
            },
        ];
    }
}
