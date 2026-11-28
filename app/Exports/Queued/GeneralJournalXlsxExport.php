<?php

namespace App\Exports\Queued;

use App\Models\ReportExport;
use App\Services\ReportExportService;
use Carbon\Carbon;
use Generator;
use Maatwebsite\Excel\Concerns\FromGenerator;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class GeneralJournalXlsxExport implements FromGenerator, WithTitle, WithStyles, WithColumnFormatting, WithEvents
{
    public const HEADER_ROW = 5;
    public const FIRST_DATA_ROW = 7;

    public int $writtenRows = 0;

    public function __construct(
        protected Carbon $date1,
        protected Carbon $date2,
        protected int $businessId,
        protected string $businessName,
        protected string $baseCurrency,
        protected ?ReportExport $export = null
    ) {
    }

    public function generator(): Generator
    {
        $service = app(ReportExportService::class);

        foreach ($service->journalMetaRows($this->businessName, $this->date1, $this->date2) as $row) {
            yield $row;
        }

        yield $service->journalHeaderRow();

        $totals = $service->journalTotals($this->date1, $this->date2, $this->businessId);
        yield $service->journalTotalRow($totals);

        $count = 0;
        $totalRows = $this->export?->total_rows;

        foreach ($service->journalQuery($this->date1, $this->date2, $this->businessId)->lazy(500) as $transaction) {
            yield $service->mapJournalTransaction($transaction, $this->baseCurrency);
            $count++;

            if ($this->export && ($count % 250 === 0)) {
                $this->export->updateProgress($count, $totalRows);
            }
        }

        $this->writtenRows = $count;

        if ($this->export) {
            $this->export->updateProgress($count, $totalRows ?: $count);
        }
    }

    public function title(): string
    {
        return 'General Journal';
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            self::HEADER_ROW => [
                'font' => [
                    'bold' => true,
                    'color' => ['rgb' => 'FFFFFF'],
                ],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['rgb' => '1F4E79'],
                ],
                'alignment' => [
                    'horizontal' => Alignment::HORIZONTAL_CENTER,
                ],
            ],
            1 => ['font' => ['bold' => true, 'size' => 14]],
            2 => ['font' => ['bold' => true, 'size' => 12]],
            6 => ['font' => ['bold' => true]],
        ];
    }

    public function columnFormats(): array
    {
        // Dates stay as ISO strings for reliability; amounts use number formats.
        return [
            'G' => NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1,
            'H' => NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1,
            'I' => NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1,
            'K' => NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1,
            'L' => NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1,
            'M' => NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1,
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $highestColumn = $sheet->getHighestColumn();
                $highestRow = max($sheet->getHighestRow(), self::HEADER_ROW);

                $sheet->freezePane('A' . self::FIRST_DATA_ROW);
                $sheet->setAutoFilter(
                    'A' . self::HEADER_ROW . ':' . $highestColumn . $highestRow
                );

                foreach (range('A', $highestColumn) as $column) {
                    $sheet->getColumnDimension($column)->setAutoSize(true);
                }
            },
        ];
    }
}
