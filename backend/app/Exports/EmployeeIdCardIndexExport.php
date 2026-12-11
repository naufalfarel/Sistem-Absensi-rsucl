<?php

namespace App\Exports;

use App\Exports\Concerns\ResolvesExportLogo;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomStartCell;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithDrawings;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Menghasilkan file Excel indeks cetak ID Card (Data_Indeks_Cetak_ID_Card.xlsx)
 * yang ikut dibundel di dalam arsip ZIP agar desainer / percetakan dapat langsung
 * mencocokkan NIP/Nama dengan file foto di folder unit kerja masing-masing.
 */
class EmployeeIdCardIndexExport extends DefaultValueBinder implements FromCollection, WithHeadings, WithColumnWidths, WithStyles, WithDrawings, WithCustomStartCell, WithEvents, WithTitle, WithCustomValueBinder
{
    use ResolvesExportLogo;

    /**
     * @param array<int, array{
     *   folder_name: string,
     *   file_name: string,
     *   zip_path: string,
     *   name: string,
     *   nip: string,
     *   department: string,
     *   position: string,
     *   role_label: string,
     *   photo_status: string
     * }> $indexRows
     */
    public function __construct(private readonly array $indexRows)
    {
    }

    public function title(): string
    {
        return 'Indeks Cetak ID Card';
    }

    public function startCell(): string
    {
        return 'A6';
    }

    public function headings(): array
    {
        return [
            'No',
            'Folder Unit Kerja',
            'Nama File Foto',
            'Path Lengkap di ZIP',
            'Nama Pegawai',
            'NIP',
            'Unit Kerja',
            'Jabatan',
            'Peran',
            'Status Foto',
        ];
    }

    public function collection()
    {
        return collect($this->indexRows)->values()->map(fn (array $row, int $index) => [
            $index + 1,
            $row['folder_name'],
            $row['file_name'],
            $row['zip_path'],
            $row['name'],
            $row['nip'],
            $row['department'],
            $row['position'],
            $row['role_label'],
            $row['photo_status'],
        ]);
    }

    public function bindValue(Cell $cell, $value)
    {
        if ($cell->getRow() >= 7 && $cell->getColumn() === 'F' && $value !== '') {
            $cell->setValueExplicit((string) $value, DataType::TYPE_STRING);
            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function columnWidths(): array
    {
        return [
            'A' => 6,
            'B' => 24,
            'C' => 36,
            'D' => 48,
            'E' => 28,
            'F' => 18,
            'G' => 24,
            'H' => 22,
            'I' => 13,
            'J' => 16,
        ];
    }

    public function drawings()
    {
        return $this->buildLogoDrawing();
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            6 => [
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

                $sheet->mergeCells('D1:J1');
                $sheet->mergeCells('D2:J2');
                $sheet->mergeCells('D3:J3');
                $sheet->setCellValue('D1', 'PT. CEMPAKA LIMA UTAMA');
                $sheet->setCellValue('D2', 'RUMAH SAKIT UMUM CEMPAKA LIMA');
                $sheet->setCellValue('D3', 'DAFTAR INDEKS FOTO ASLI PEGAWAI AKTIF UNTUK CETAK ID CARD');

                $sheet->getStyle('D1:J1')->applyFromArray([
                    'font' => ['bold' => true, 'size' => 11],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_RIGHT],
                ]);
                $sheet->getStyle('D2:J2')->applyFromArray([
                    'font' => ['bold' => true, 'size' => 14, 'color' => ['rgb' => 'DC2626']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_RIGHT],
                ]);
                $sheet->getStyle('D3:J3')->applyFromArray([
                    'font' => ['bold' => true, 'size' => 9.5, 'color' => ['rgb' => '4B5563']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_RIGHT],
                ]);

                $sheet->mergeCells('A4:J4');
                $sheet->getStyle('A4:J4')->getBorders()->getBottom()
                    ->setBorderStyle(Border::BORDER_DOUBLE)
                    ->getColor()->setRGB('000000');

                $sheet->getRowDimension(5)->setRowHeight(8);
                $sheet->getRowDimension(6)->setRowHeight(26);

                $rowCount = count($this->indexRows);
                if ($rowCount === 0) {
                    $sheet->mergeCells('A7:J7');
                    $sheet->setCellValue('A7', 'Belum ada pegawai aktif yang terdaftar.');
                    $sheet->getStyle('A7:J7')->applyFromArray([
                        'font' => ['italic' => true, 'color' => ['rgb' => '6B7280']],
                        'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
                    ]);
                    $highestRow = 7;
                } else {
                    $highestRow = 6 + $rowCount;
                    $sheet->getStyle("A7:J{$highestRow}")->getAlignment()
                        ->setVertical(Alignment::VERTICAL_CENTER)
                        ->setWrapText(true);
                    $sheet->getStyle("A7:A{$highestRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    $sheet->getStyle("F7:F{$highestRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    $sheet->getStyle("I7:J{$highestRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

                    foreach ($this->indexRows as $idx => $row) {
                        $rowNum = 7 + $idx;
                        $sheet->getRowDimension($rowNum)->setRowHeight(22);

                        if ($row['role_label'] === 'PJ Bagian') {
                            $sheet->getStyle("A{$rowNum}:J{$rowNum}")->applyFromArray([
                                'font' => ['bold' => true, 'color' => ['rgb' => '065F46']],
                                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F0FDF4']],
                            ]);
                        }

                        if ($row['photo_status'] !== 'Siap Cetak') {
                            $sheet->getStyle("J{$rowNum}")->applyFromArray([
                                'font' => ['italic' => true, 'color' => ['rgb' => 'DC2626']],
                            ]);
                        }
                    }

                    $sheet->freezePane('A7');
                }

                $sheet->getStyle("A6:J{$highestRow}")->getBorders()->getAllBorders()
                    ->setBorderStyle(Border::BORDER_THIN)
                    ->getColor()->setRGB('D1D5DB');
                $sheet->setAutoFilter("A6:J{$highestRow}");

                $sheet->getPageSetup()
                    ->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
                    ->setFitToWidth(1)
                    ->setFitToHeight(0);
            },
        ];
    }
}
