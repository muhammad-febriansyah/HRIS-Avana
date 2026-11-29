<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * The "Jadwal Absensi" fill-in workbook: one row per employee, one column per
 * date, pre-filled with the roster already on file so HR only edits the days
 * that change.
 */
final class RosterTemplateExport implements WithMultipleSheets
{
    /**
     * @param  array<int, string>  $headings
     * @param  array<int, array<int, string>>  $rows
     * @param  array<int, array{0: string, 1: string, 2: string}>  $shifts  [cell text, name, hours]
     */
    public function __construct(private array $headings, private array $rows, private array $shifts) {}

    /**
     * @return array<int, object>
     */
    public function sheets(): array
    {
        return [
            new RosterTemplateSheet($this->headings, $this->rows, count($this->shifts)),
            new RosterShiftListSheet($this->shifts),
            new RosterGuideSheet,
        ];
    }
}

/** The data-entry sheet. Everything is text, so no cell is read as a formula. */
final class RosterTemplateSheet extends StringValueBinder implements FromArray, ShouldAutoSize, WithCustomValueBinder, WithEvents, WithStyles, WithTitle
{
    /**
     * @param  array<int, string>  $headings
     * @param  array<int, array<int, string>>  $rows
     */
    public function __construct(private array $headings, private array $rows, private int $shiftCount) {}

    /**
     * @return array<int, array<int, string>>
     */
    public function array(): array
    {
        return [$this->headings, ...$this->rows];
    }

    public function title(): string
    {
        return 'Jadwal';
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function styles(Worksheet $sheet): array
    {
        return [1 => ['font' => ['bold' => true]]];
    }

    /**
     * Keep the names in view while scrolling through the month, and offer the
     * shift list as a dropdown on every day.
     *
     * @return array<class-string, callable>
     */
    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event): void {
                $sheet = $event->sheet->getDelegate();
                $sheet->freezePane('C2');

                if ($this->rows === [] || count($this->headings) < 3) {
                    return;
                }

                $validation = new DataValidation;
                $validation->setType(DataValidation::TYPE_LIST);
                $validation->setAllowBlank(true);
                $validation->setShowDropDown(true);
                // Warn rather than block: the importer also accepts a shift's
                // full name, and has the last word either way.
                $validation->setErrorStyle(DataValidation::STYLE_WARNING);
                $validation->setShowErrorMessage(true);
                $validation->setErrorTitle('Kode shift');
                $validation->setError('Pilih kode dari sheet "Daftar Shift".');
                $validation->setFormula1("'Daftar Shift'!\$A\$2:\$A\$".($this->shiftCount + 1));

                $lastColumn = Coordinate::stringFromColumnIndex(count($this->headings));
                $lastRow = count($this->rows) + 1;
                $sheet->setDataValidation("C2:{$lastColumn}{$lastRow}", $validation);

                $this->paint($sheet, $lastColumn, $lastRow);
            },
        ];
    }

    /**
     * A grid that reads as a calendar: a coloured heading, ruled cells, and
     * weekends shaded so a week is easy to find in a month of columns.
     */
    private function paint(Worksheet $sheet, string $lastColumn, int $lastRow): void
    {
        $sheet->getStyle("A1:{$lastColumn}{$lastRow}")->getBorders()->getAllBorders()
            ->setBorderStyle(Border::BORDER_THIN)
            ->getColor()->setRGB('D6DBE3');

        $sheet->getStyle("C1:{$lastColumn}{$lastRow}")->getAlignment()
            ->setHorizontal(Alignment::HORIZONTAL_CENTER);

        foreach ($this->headings as $index => $heading) {
            if (preg_match('/ (Sab|Min)\z/', $heading) === 1) {
                $column = Coordinate::stringFromColumnIndex($index + 1);
                $sheet->getStyle("{$column}2:{$column}{$lastRow}")->getFill()
                    ->setFillType(Fill::FILL_SOLID)
                    ->getStartColor()->setRGB('FDECEC');
            }
        }

        $heading = $sheet->getStyle("A1:{$lastColumn}1");
        $heading->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('2F54C9');
        $heading->getFont()->getColor()->setRGB('FFFFFF');
        $heading->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getRowDimension(1)->setRowHeight(24);
    }
}

/** What may be typed in a day, the source of the dropdown. */
final class RosterShiftListSheet extends StringValueBinder implements FromArray, ShouldAutoSize, WithCustomValueBinder, WithStyles, WithTitle
{
    /**
     * @param  array<int, array{0: string, 1: string, 2: string}>  $shifts
     */
    public function __construct(private array $shifts) {}

    /**
     * @return array<int, array<int, string>>
     */
    public function array(): array
    {
        return [['Isi sel', 'Shift', 'Jam'], ...$this->shifts];
    }

    public function title(): string
    {
        return 'Daftar Shift';
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function styles(Worksheet $sheet): array
    {
        return [1 => ['font' => ['bold' => true]]];
    }
}

/** How to fill the sheet in. */
final class RosterGuideSheet implements FromArray, ShouldAutoSize, WithStyles, WithTitle
{
    /**
     * @return array<int, array<int, string>>
     */
    public function array(): array
    {
        return [
            ['Bagian', 'Keterangan'],
            ['nomor_karyawan', 'Wajib. Harus sama dengan Nomor Karyawan di menu Karyawan.'],
            ['nama', 'Hanya penanda saat mengisi, tidak dibaca sistem.'],
            ['Kolom tanggal', 'Satu kolom per tanggal. Isi dengan kode dari sheet "Daftar Shift".'],
            ['OFF', 'Menandai hari itu libur.'],
            ['Sel kosong', 'Tidak mengubah jadwal yang sudah ada. Mengosongkan sel tidak menghapus jadwal.'],
            ['Sel terisi', 'Menimpa jadwal pada tanggal itu.'],
            ['Catatan', 'Satu isian yang salah membatalkan seluruh berkas, jadi tidak ada unggahan setengah jadi.'],
            ['Catatan', 'Baris karyawan atau kolom tanggal yang tidak diperlukan boleh dihapus.'],
        ];
    }

    public function title(): string
    {
        return 'Petunjuk';
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function styles(Worksheet $sheet): array
    {
        return [1 => ['font' => ['bold' => true]]];
    }
}
