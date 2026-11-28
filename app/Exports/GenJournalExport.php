<?php

namespace App\Exports;

use App\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

/**
 * Legacy XLSX export kept for compatibility.
 * Prefer ReportExportService CSV (sync stream or queued) for large ranges.
 */
class GenJournalExport implements FromView, WithTitle, WithColumnFormatting
{
    protected $date1;
    protected $date2;

    public function __construct($date1, $date2)
    {
        $this->date1 = $date1;
        $this->date2 = $date2;
    }

    public function view(): View
    {
        $date1 = Carbon::parse($this->date1)->startOfDay();
        $date2 = Carbon::parse($this->date2)->endOfDay();

        $data['report_data'] = Transaction::query()
            ->with([
                'account:id,account_name,account_code,dr_cr',
                'customer:id,name',
                'vendor:id,name',
                'employee:id,name',
            ])
            ->whereBetween('trans_date', [$date1->toDateTimeString(), $date2->toDateTimeString()])
            ->orderBy('trans_date')
            ->orderBy('id')
            ->get();

        $data['date1'] = $date1;
        $data['date2'] = $date2;

        return view('backend.user.reports.exports.gen_journal', $data);
    }

    public function title(): string
    {
        return 'General Journal';
    }

    public function columnFormats(): array
    {
        return [
            'H' => NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1,
            'I' => NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1,
            'M' => NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1,
            'K' => NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1,
            'N' => NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1,
        ];
    }
}
