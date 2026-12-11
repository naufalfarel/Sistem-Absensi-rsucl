<?php

namespace App\Exports\Sheets;

use App\Exports\Concerns\ResolvesExportLogo;
use App\Exports\Support\EmployeePhotoThumbnailer;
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
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class EmployeePhotoDepartmentSheet extends DefaultValueBinder implements FromCollection, WithHeadings, WithColumnWidths, WithStyles, WithDrawings, WithCustomStartCell, WithEvents, WithTitle, WithCustomValueBinder
{
    use ResolvesExportLogo;

    /** @var array<int, ?array{path: string, width: int, height: int}> */
    private array $preparedThumbnails = [];

    /**
     * @param array<int, array{
     *   name: string,
     *   nip: string,
     *   department: string,
     *   position: string,
     *   role_label: string,
     *   profile_picture: ?string
     * }> $rows
     */
    public function __construct(
        private readonly string $sheetTitle,
        private readonly string $departmentName,
        private readonly string $pjNames,
        private readonly array $rows,
        private readonly EmployeePhotoThumbnailer $thumbnailer,
    ) {
        foreach ($this->rows as $idx => $row) {
            $this->preparedThumbnails[$idx] = $this->thumbnailer->buildThumbnail($row['profile_picture'] ?? null, 120);
        }
    }

    public function title(): string
    {
        return $this->sheetTitle;
    }

    public function startCell(): string
    {
        return 'A7';
    }

    public function headings(): array
    {
        return [
            'No',
            'Nama Pegawai',
            'NIP',
            'Unit Kerja',
            'Jabatan',
            'Peran',
            'Foto',
        ];
    }

    public function collection()
    {
        $output = [];
        foreach ($this->rows as $index => $row) {
            $hasThumb = !empty($this->preparedThumbnails[$index]);
            $output[] = [
                $index + 1,
                $row['name'],
                $row['nip'],
                $row['department'],
                $row['position'],
                $row['role_label'],
                $hasThumb ? '' : 'Belum ada foto',
            ];
        }

        return collect($output);
    }

    public function bindValue(Cell $cell, $value)
    {
        if ($cell->getRow() >= 8 && $cell->getColumn() === 'C' && $value !== '') {
            $cell->setValueExplicit((string) $value, DataType::TYPE_STRING);
            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function columnWidths(): array
    {
        return [
            'A' => 6,
            'B' => 30,
            'C' => 20,
            'D' => 26,
            'E' => 24,
            'F' => 14,
            'G' => 18,
        ];
    }

    public function drawings()
    {
        $drawings = [];
        $logo = $this->buildLogoDrawing();
        if ($logo instanceof Drawing) {
            $drawings[] = $logo;
        } elseif (is_array($logo)) {
            array_push($drawings, ...$logo);
        }

        foreach ($this->rows as $index => $row) {
            $thumb = $this->preparedThumbnails[$index] ?? null;
            if (!$thumb) {
                continue;
            }

            $rowNum = 8 + $index;
            $scale = min(78 / max(1, $thumb['height']), 100 / max(1, $thumb['width']));
            $drawW = max(1, (int) round($thumb['width'] * $scale));
            $drawH = max(1, (int) round($thumb['height'] * $scale));

            $drawing = new Drawing();
            $drawing->setName('Foto ' . $row['name']);
            $drawing->setDescription('Foto Profil ' . $row['name']);
            $drawing->setPath($thumb['path']);
            $drawing->setResizeProportional(true);
            $drawing->setHeight($drawH);
            $drawing->setCoordinates("G{$rowNum}");
            // Lebar kolom G (18) ±130 px, tinggi baris 72 pt ±96 px -> tengahkan presisi
            $drawing->setOffsetX(max(8, (int) round((130 - $drawW) / 2)));
            $drawing->setOffsetY(max(6, (int) round((96 - $drawH) / 2)));

            $drawings[] = $drawing;
        }

        return $drawings;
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

                $sheet->mergeCells('D1:G1');
                $sheet->mergeCells('D2:G2');
                $sheet->mergeCells('D3:G3');
                $sheet->setCellValue('D1', 'PT. CEMPAKA LIMA UTAMA');
                $sheet->setCellValue('D2', 'RUMAH SAKIT UMUM CEMPAKA LIMA');
                $sheet->setCellValue('D3', 'REKAP FOTO PEGAWAI AKTIF — UNIT KERJA: ' . mb_strtoupper($this->departmentName, 'UTF-8'));

                $sheet->getStyle('D1:G1')->applyFromArray([
                    'font' => ['bold' => true, 'size' => 11],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_RIGHT],
                ]);
                $sheet->getStyle('D2:G2')->applyFromArray([
                    'font' => ['bold' => true, 'size' => 14, 'color' => ['rgb' => 'DC2626']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_RIGHT],
                ]);
                $sheet->getStyle('D3:G3')->applyFromArray([
                    'font' => ['bold' => true, 'size' => 9.5, 'color' => ['rgb' => '4B5563']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_RIGHT],
                ]);

                $sheet->mergeCells('A4:G4');
                $sheet->getStyle('A4:G4')->getBorders()->getBottom()
                    ->setBorderStyle(Border::BORDER_DOUBLE)
                    ->getColor()->setRGB('000000');

                $pjText = $this->pjNames !== '' ? $this->pjNames : 'Belum ditentukan';
                $totalRows = count($this->rows);
                $sheet->mergeCells('A5:G5');
                $sheet->setCellValue(
                    'A5',
                    "Unit Kerja: {$this->departmentName}   |   PJ Bagian: {$pjText}   |   Total Personil Aktif: {$totalRows} orang",
                );
                $sheet->getStyle('A5:G5')->applyFromArray([
                    'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => '065F46']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'ECFDF5']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER],
                ]);
                $sheet->getRowDimension(5)->setRowHeight(24);
                $sheet->getRowDimension(6)->setRowHeight(8);
                $sheet->getRowDimension(7)->setRowHeight(26);

                if ($totalRows === 0) {
                    $sheet->mergeCells('A8:G8');
                    $sheet->setCellValue('A8', 'Belum ada pegawai aktif pada unit kerja ini.');
                    $sheet->getStyle('A8:G8')->applyFromArray([
                        'font' => ['italic' => true, 'color' => ['rgb' => '6B7280']],
                        'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
                    ]);
                    $sheet->getRowDimension(8)->setRowHeight(30);
                    $highestRow = 8;
                } else {
                    $highestRow = 7 + $totalRows;

                    $sheet->getStyle("A8:G{$highestRow}")->getAlignment()
                        ->setVertical(Alignment::VERTICAL_CENTER)
                        ->setWrapText(true);
                    $sheet->getStyle("A8:A{$highestRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    $sheet->getStyle("C8:C{$highestRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    $sheet->getStyle("F8:G{$highestRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    $sheet->getStyle("B8:B{$highestRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
                    $sheet->getStyle("D8:E{$highestRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);

                    foreach ($this->rows as $index => $row) {
                        $rowNum = 8 + $index;
                        $sheet->getRowDimension($rowNum)->setRowHeight(72);

                        if ($row['role_label'] === 'PJ Bagian') {
                            $sheet->getStyle("A{$rowNum}:G{$rowNum}")->applyFromArray([
                                'font' => ['bold' => true, 'color' => ['rgb' => '065F46']],
                                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F0FDF4']],
                            ]);
                        }

                        if (empty($this->preparedThumbnails[$index])) {
                            $sheet->getStyle("G{$rowNum}")->applyFromArray([
                                'font' => ['italic' => true, 'size' => 9.5, 'color' => ['rgb' => '9CA3AF']],
                            ]);
                        }
                    }

                    $sheet->freezePane('A8');
                }

                $sheet->getStyle("A7:G{$highestRow}")->getBorders()->getAllBorders()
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
