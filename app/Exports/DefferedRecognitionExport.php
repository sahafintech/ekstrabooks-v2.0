<?php

namespace App\Exports;

use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithTitle;

class DefferedRecognitionExport implements FromView, WithTitle, ShouldAutoSize
{
    public function __construct(
        protected Collection $rows,
        protected string $exportedAt,
        protected string $today
    ) {
    }

    public function view(): View
    {
        return view('backend.user.reports.exports.deffered-recognition', [
            'rows' => $this->rows,
            'exportedAt' => $this->exportedAt,
            'today' => $this->today,
        ]);
    }

    public function title(): string
    {
        return 'Deferred Recognition';
    }
}
