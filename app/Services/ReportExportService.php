<?php

namespace App\Services;

use App\Exports\Queued\GeneralJournalXlsxExport;
use App\Exports\Queued\LedgerXlsxExport;
use App\Jobs\ExportGeneralJournalJob;
use App\Jobs\ExportLedgerJob;
use App\Models\ReportExport;
use App\Models\Transaction;
use App\Notifications\ReportExportReady;
use Carbon\Carbon;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ReportExportService
{
    public const FORMAT_CSV = 'csv';
    public const FORMAT_XLSX = 'xlsx';

    public const SYNC_CSV_ROW_THRESHOLD = 5000;
    public const SYNC_XLSX_ROW_THRESHOLD = 1500;

    /** @deprecated Use SYNC_CSV_ROW_THRESHOLD */
    public const SYNC_ROW_THRESHOLD = self::SYNC_CSV_ROW_THRESHOLD;

    public function resolveDateRange(?string $start, ?string $end): array
    {
        $date1 = Carbon::parse($start ?: session('start_date') ?: now()->startOfMonth())->startOfDay();
        $date2 = Carbon::parse($end ?: session('end_date') ?: now())->endOfDay();

        if ($date1->gt($date2)) {
            [$date1, $date2] = [$date2->copy()->startOfDay(), $date1->copy()->endOfDay()];
        }

        return [$date1, $date2];
    }

    public function exceedsMaxRange(Carbon $date1, Carbon $date2, int $maxDays = 1095): bool
    {
        return $date1->diffInDays($date2) > $maxDays;
    }

    public function normalizeFormat(?string $format): string
    {
        $format = strtolower(trim((string) $format));

        return in_array($format, [self::FORMAT_CSV, self::FORMAT_XLSX], true)
            ? $format
            : self::FORMAT_XLSX;
    }

    public function syncThresholdFor(string $format): int
    {
        return $this->normalizeFormat($format) === self::FORMAT_CSV
            ? self::SYNC_CSV_ROW_THRESHOLD
            : self::SYNC_XLSX_ROW_THRESHOLD;
    }

    public function mimeTypeFor(string $format): string
    {
        return $this->normalizeFormat($format) === self::FORMAT_XLSX
            ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
            : 'text/csv; charset=UTF-8';
    }

    public function journalBaseQuery(Carbon $date1, Carbon $date2, int $businessId): Builder
    {
        return Transaction::query()
            ->where('business_id', $businessId)
            ->whereBetween('trans_date', [$date1->toDateTimeString(), $date2->toDateTimeString()]);
    }

    public function journalQuery(Carbon $date1, Carbon $date2, int $businessId): Builder
    {
        // Same default sort as GeneralJournal UI: newest first.
        return $this->journalBaseQuery($date1, $date2, $businessId)
            ->with([
                'account:id,account_name,account_code,dr_cr',
                'customer:id,name',
                'vendor:id,name',
                'employee:id,name',
            ])
            ->orderByDesc('trans_date')
            ->orderByDesc('id');
    }

    public function countJournalRows(Carbon $date1, Carbon $date2, int $businessId): int
    {
        return $this->journalBaseQuery($date1, $date2, $businessId)->count();
    }

    public function journalTotals(Carbon $date1, Carbon $date2, int $businessId): array
    {
        $base = $this->journalBaseQuery($date1, $date2, $businessId);

        return [
            'debit' => (float) (clone $base)->where('dr_cr', 'dr')->sum('base_currency_amount'),
            'credit' => (float) (clone $base)->where('dr_cr', 'cr')->sum('base_currency_amount'),
        ];
    }

    public function countLedgerRows(Carbon $date1, Carbon $date2, int $businessId): int
    {
        return $this->countJournalRows($date1, $date2, $businessId);
    }

    public function journalMetaRows(string $businessName, Carbon $date1, Carbon $date2): array
    {
        return [
            [$businessName],
            ['General Journal Report'],
            [$date1->toDateString() . ' - ' . $date2->toDateString()],
            [],
        ];
    }

    public function journalHeaderRow(): array
    {
        return [
            'Date',
            'Account',
            'Description',
            'Type',
            'Name',
            'Transaction Currency',
            'Transaction Amount[Debit]',
            'Transaction Amount[Credit]',
            'Rate',
            'Base Currency',
            'Base Amount[Debit]',
            'Base Amount[Credit]',
            'Difference',
        ];
    }

    public function journalTotalRow(array $totals): array
    {
        $totalDebit = (float) ($totals['debit'] ?? 0);
        $totalCredit = (float) ($totals['credit'] ?? 0);

        // Keep full ledger precision — do not round-then-sum (that invented the ~$0.59 deferred drift).
        return [
            'Total',
            '',
            '',
            '',
            '',
            '',
            '',
            '',
            '',
            '',
            $totalDebit,
            $totalCredit,
            $totalDebit - $totalCredit,
        ];
    }

    public function mapJournalTransaction($transaction, string $baseCurrency): array
    {
        $amount = (float) $transaction->getRawOriginal('transaction_amount');
        $baseAmount = (float) $transaction->getRawOriginal('base_currency_amount');
        $rate = (float) $transaction->getRawOriginal('currency_rate');
        $isDebit = $transaction->dr_cr === 'dr';

        // Export exact posted amounts so CSV/XLSX reconcile with the ledger / SQL SUM.
        return [
            $transaction->trans_date,
            optional($transaction->account)->account_name,
            $transaction->description,
            $this->formatJournalRefType($transaction->ref_type),
            $transaction->payee_name,
            $transaction->transaction_currency,
            $isDebit ? $amount : 0,
            $isDebit ? 0 : $amount,
            $rate,
            $baseCurrency,
            $isDebit ? $baseAmount : 0,
            $isDebit ? 0 : $baseAmount,
            '',
        ];
    }

    public function ledgerMetaRows(string $businessName, Carbon $date1, Carbon $date2): array
    {
        return [
            [$businessName],
            ['Ledger Report'],
            [$date1->toDateString() . ' - ' . $date2->toDateString()],
            [],
        ];
    }

    public function ledgerHeaderRow(): array
    {
        return [
            'Account Code',
            'Account Name',
            'Date',
            'Description',
            'Ref Type',
            'Ref ID',
            'Name',
            'Debit',
            'Credit',
            'Running Balance',
            'Currency',
        ];
    }

    public function mapLedgerTransaction(
        $transaction,
        string $baseCurrency,
        ?string &$accountName,
        ?string &$accountCode,
        string &$accountDrCr,
        float &$balance
    ): array {
        if ($accountName === null && $transaction->account) {
            $accountName = $transaction->account->account_name;
            $accountCode = $transaction->account->account_code;
            $accountDrCr = $transaction->account->dr_cr ?: 'dr';
        }

        $baseAmount = (float) $transaction->getRawOriginal('base_currency_amount');
        $debit = $transaction->dr_cr === 'dr' ? $baseAmount : 0;
        $credit = $transaction->dr_cr === 'cr' ? $baseAmount : 0;

        if ($accountDrCr === 'dr') {
            $balance += $debit - $credit;
        } else {
            $balance += $credit - $debit;
        }

        return [
            $accountCode,
            $accountName,
            $transaction->getRawOriginal('trans_date'),
            $transaction->description,
            $this->normalizeRefType($transaction->ref_type),
            $transaction->ref_id,
            $transaction->payee_name,
            $debit,
            $credit,
            $balance,
            $baseCurrency,
        ];
    }

    public function iterateLedgerRows(
        Carbon $date1,
        Carbon $date2,
        int $businessId,
        string $baseCurrency
    ): Generator {
        $accountIds = Transaction::query()
            ->where('business_id', $businessId)
            ->whereBetween('trans_date', [$date1->toDateTimeString(), $date2->toDateTimeString()])
            ->distinct()
            ->orderBy('account_id')
            ->pluck('account_id');

        foreach ($accountIds as $accountId) {
            $balance = 0.0;
            $accountName = null;
            $accountCode = null;
            $accountDrCr = 'dr';

            $query = Transaction::query()
                ->with([
                    'account:id,account_name,account_code,dr_cr',
                    'customer:id,name',
                    'vendor:id,name',
                    'employee:id,name',
                ])
                ->where('business_id', $businessId)
                ->where('account_id', $accountId)
                ->whereBetween('trans_date', [$date1->toDateTimeString(), $date2->toDateTimeString()])
                ->orderBy('trans_date')
                ->orderBy('id');

            foreach ($query->lazy(500) as $transaction) {
                yield $this->mapLedgerTransaction(
                    $transaction,
                    $baseCurrency,
                    $accountName,
                    $accountCode,
                    $accountDrCr,
                    $balance
                );
            }
        }
    }

    public function createAndDispatch(
        Request $request,
        string $type,
        Carbon $date1,
        Carbon $date2,
        string $format = self::FORMAT_XLSX,
        array $extraFilters = []
    ): ReportExport {
        $format = $this->normalizeFormat($format);
        $businessId = (int) $request->activeBusiness->id;
        $totalRows = match ($type) {
            ReportExport::TYPE_GENERAL_JOURNAL, ReportExport::TYPE_LEDGER => $this->countJournalRows($date1, $date2, $businessId),
            default => 0,
        };

        $export = ReportExport::create([
            'type' => $type,
            'format' => $format,
            'status' => ReportExport::STATUS_PENDING,
            'filters' => array_merge([
                'start_date' => $date1->toDateString(),
                'end_date' => $date2->toDateString(),
                'business_name' => $request->activeBusiness->name,
                'base_currency' => $request->activeBusiness->currency,
            ], $extraFilters),
            'processed_rows' => 0,
            'total_rows' => $totalRows,
            'user_id' => $request->user()->id,
            'business_id' => $businessId,
            'expires_at' => now()->addDays(7),
        ]);

        $job = match ($type) {
            ReportExport::TYPE_GENERAL_JOURNAL => new ExportGeneralJournalJob($export->id),
            ReportExport::TYPE_LEDGER => new ExportLedgerJob($export->id),
            default => throw new \InvalidArgumentException("Unsupported export type [{$type}]"),
        };

        dispatch($job);

        return $export;
    }

    public function streamJournalCsv(
        Carbon $date1,
        Carbon $date2,
        int $businessId,
        string $businessName,
        string $baseCurrency
    ): StreamedResponse {
        $fileName = $this->buildFileName('general-journal', $date1, $date2, null, self::FORMAT_CSV);

        return response()->streamDownload(function () use ($date1, $date2, $businessId, $businessName, $baseCurrency) {
            $handle = fopen('php://output', 'w');
            $this->writeJournalCsv($handle, $date1, $date2, $businessId, $businessName, $baseCurrency);
            fclose($handle);
        }, $fileName, [
            'Content-Type' => $this->mimeTypeFor(self::FORMAT_CSV),
        ]);
    }

    public function streamLedgerCsv(
        Carbon $date1,
        Carbon $date2,
        int $businessId,
        string $businessName,
        string $baseCurrency
    ): StreamedResponse {
        $fileName = $this->buildFileName('ledger', $date1, $date2, null, self::FORMAT_CSV);

        return response()->streamDownload(function () use ($date1, $date2, $businessId, $businessName, $baseCurrency) {
            $handle = fopen('php://output', 'w');
            $this->writeLedgerCsv($handle, $date1, $date2, $businessId, $businessName, $baseCurrency);
            fclose($handle);
        }, $fileName, [
            'Content-Type' => $this->mimeTypeFor(self::FORMAT_CSV),
        ]);
    }

    public function downloadJournalXlsx(
        Carbon $date1,
        Carbon $date2,
        int $businessId,
        string $businessName,
        string $baseCurrency
    ): BinaryFileResponse {
        $fileName = $this->buildFileName('general-journal', $date1, $date2, null, self::FORMAT_XLSX);
        $export = new GeneralJournalXlsxExport($date1, $date2, $businessId, $businessName, $baseCurrency);

        return Excel::download($export, $fileName);
    }

    public function downloadLedgerXlsx(
        Carbon $date1,
        Carbon $date2,
        int $businessId,
        string $businessName,
        string $baseCurrency
    ): BinaryFileResponse {
        $fileName = $this->buildFileName('ledger', $date1, $date2, null, self::FORMAT_XLSX);
        $export = new LedgerXlsxExport($date1, $date2, $businessId, $businessName, $baseCurrency);

        return Excel::download($export, $fileName);
    }

    public function writeJournalCsv(
        $handle,
        Carbon $date1,
        Carbon $date2,
        int $businessId,
        string $businessName,
        string $baseCurrency,
        ?ReportExport $export = null
    ): int {
        fwrite($handle, "\xEF\xBB\xBF");

        foreach ($this->journalMetaRows($businessName, $date1, $date2) as $row) {
            fputcsv($handle, $row);
        }

        fputcsv($handle, $this->journalHeaderRow());
        fputcsv($handle, $this->journalTotalRow($this->journalTotals($date1, $date2, $businessId)));

        $rowCount = 0;
        $totalRows = $export?->total_rows;

        foreach ($this->journalQuery($date1, $date2, $businessId)->lazy(500) as $transaction) {
            fputcsv($handle, $this->mapJournalTransaction($transaction, $baseCurrency));
            $rowCount++;

            if ($export && ($rowCount % 250 === 0)) {
                $export->updateProgress($rowCount, $totalRows);
            }
        }

        if ($export) {
            $export->updateProgress($rowCount, $totalRows ?: $rowCount);
        }

        return $rowCount;
    }

    public function writeLedgerCsv(
        $handle,
        Carbon $date1,
        Carbon $date2,
        int $businessId,
        string $businessName,
        string $baseCurrency,
        ?ReportExport $export = null
    ): int {
        fwrite($handle, "\xEF\xBB\xBF");

        foreach ($this->ledgerMetaRows($businessName, $date1, $date2) as $row) {
            fputcsv($handle, $row);
        }

        fputcsv($handle, $this->ledgerHeaderRow());

        $rowCount = 0;
        $totalRows = $export?->total_rows;

        foreach ($this->iterateLedgerRows($date1, $date2, $businessId, $baseCurrency) as $row) {
            fputcsv($handle, $row);
            $rowCount++;

            if ($export && ($rowCount % 250 === 0)) {
                $export->updateProgress($rowCount, $totalRows);
            }
        }

        if ($export) {
            $export->updateProgress($rowCount, $totalRows ?: $rowCount);
        }

        return $rowCount;
    }

    public function storeJournal(ReportExport $export): int
    {
        return $this->normalizeFormat($export->format) === self::FORMAT_XLSX
            ? $this->storeJournalXlsx($export)
            : $this->storeJournalCsv($export);
    }

    public function storeLedger(ReportExport $export): int
    {
        return $this->normalizeFormat($export->format) === self::FORMAT_XLSX
            ? $this->storeLedgerXlsx($export)
            : $this->storeLedgerCsv($export);
    }

    public function storeJournalCsv(ReportExport $export): int
    {
        [$date1, $date2, $businessName, $baseCurrency, $businessId] = $this->exportContext($export);

        if (!$export->total_rows) {
            $export->total_rows = $this->countJournalRows($date1, $date2, $businessId);
        }
        $export->markProcessing((int) $export->total_rows);

        $relativeDir = 'exports/' . $export->business_id;
        Storage::disk('local')->makeDirectory($relativeDir);

        $fileName = $this->buildFileName('general-journal', $date1, $date2, $export->id, self::FORMAT_CSV);
        $relativePath = $relativeDir . '/' . $fileName;
        $absolutePath = Storage::disk('local')->path($relativePath);

        $handle = fopen($absolutePath, 'w');
        $rowCount = $this->writeJournalCsv(
            $handle,
            $date1,
            $date2,
            $businessId,
            $businessName,
            $baseCurrency,
            $export
        );
        fclose($handle);

        $export->markReady($relativePath, $fileName, $rowCount);

        return $rowCount;
    }

    public function storeLedgerCsv(ReportExport $export): int
    {
        [$date1, $date2, $businessName, $baseCurrency, $businessId] = $this->exportContext($export);

        if (!$export->total_rows) {
            $export->total_rows = $this->countLedgerRows($date1, $date2, $businessId);
        }
        $export->markProcessing((int) $export->total_rows);

        $relativeDir = 'exports/' . $export->business_id;
        Storage::disk('local')->makeDirectory($relativeDir);

        $fileName = $this->buildFileName('ledger', $date1, $date2, $export->id, self::FORMAT_CSV);
        $relativePath = $relativeDir . '/' . $fileName;
        $absolutePath = Storage::disk('local')->path($relativePath);

        $handle = fopen($absolutePath, 'w');
        $rowCount = $this->writeLedgerCsv(
            $handle,
            $date1,
            $date2,
            $businessId,
            $businessName,
            $baseCurrency,
            $export
        );
        fclose($handle);

        $export->markReady($relativePath, $fileName, $rowCount);

        return $rowCount;
    }

    public function storeJournalXlsx(ReportExport $export): int
    {
        [$date1, $date2, $businessName, $baseCurrency, $businessId] = $this->exportContext($export);

        if (!$export->total_rows) {
            $export->total_rows = $this->countJournalRows($date1, $date2, $businessId);
        }
        $export->markProcessing((int) $export->total_rows);

        $relativeDir = 'exports/' . $export->business_id;
        Storage::disk('local')->makeDirectory($relativeDir);

        $fileName = $this->buildFileName('general-journal', $date1, $date2, $export->id, self::FORMAT_XLSX);
        $relativePath = $relativeDir . '/' . $fileName;

        try {
            $xlsx = new GeneralJournalXlsxExport(
                $date1,
                $date2,
                $businessId,
                $businessName,
                $baseCurrency,
                $export
            );
            Excel::store($xlsx, $relativePath, 'local');
            $rowCount = $xlsx->writtenRows
                ?: (int) ($export->processed_rows ?: $export->total_rows ?: 0);
        } catch (Throwable $e) {
            throw $this->wrapXlsxFailure($e);
        }

        $export->markReady($relativePath, $fileName, $rowCount);

        return $rowCount;
    }

    public function storeLedgerXlsx(ReportExport $export): int
    {
        [$date1, $date2, $businessName, $baseCurrency, $businessId] = $this->exportContext($export);

        if (!$export->total_rows) {
            $export->total_rows = $this->countLedgerRows($date1, $date2, $businessId);
        }
        $export->markProcessing((int) $export->total_rows);

        $relativeDir = 'exports/' . $export->business_id;
        Storage::disk('local')->makeDirectory($relativeDir);

        $fileName = $this->buildFileName('ledger', $date1, $date2, $export->id, self::FORMAT_XLSX);
        $relativePath = $relativeDir . '/' . $fileName;

        try {
            $xlsx = new LedgerXlsxExport(
                $date1,
                $date2,
                $businessId,
                $businessName,
                $baseCurrency,
                $export
            );
            Excel::store($xlsx, $relativePath, 'local');
            $rowCount = $xlsx->writtenRows
                ?: (int) ($export->processed_rows ?: $export->total_rows ?: 0);
        } catch (Throwable $e) {
            throw $this->wrapXlsxFailure($e);
        }

        $export->markReady($relativePath, $fileName, $rowCount);

        return $rowCount;
    }

    public function notifyReady(ReportExport $export): void
    {
        $export->loadMissing('user');
        if ($export->user) {
            $export->user->notify(new ReportExportReady($export));
        }
    }

    public function buildFileName(
        string $prefix,
        Carbon $date1,
        Carbon $date2,
        ?int $id = null,
        string $format = self::FORMAT_CSV
    ): string {
        $suffix = $id ? "-{$id}" : '-' . Str::lower(Str::random(6));
        $extension = $this->normalizeFormat($format) === self::FORMAT_XLSX ? 'xlsx' : 'csv';

        return sprintf(
            '%s_%s_to_%s%s.%s',
            $prefix,
            $date1->format('Y-m-d'),
            $date2->format('Y-m-d'),
            $suffix,
            $extension
        );
    }

    /**
     * Legacy ledger/export labels (kept for ledger CSV).
     */
    public function normalizeRefType(?string $refType): string
    {
        return match ($refType) {
            'receipt' => 'cash invoice',
            'bill invoice' => 'credit purchase',
            'bill payment' => 'credit purchase payment',
            default => (string) $refType,
        };
    }

    /**
     * Must match GeneralJournal.jsx getRefType() so filtered UI and CSV agree.
     */
    public function formatJournalRefType(?string $refType): string
    {
        return match ($refType) {
            'receipt' => 'cash invoice',
            's return' => 'sales return',
            's refund' => 'sales return refund',
            default => (string) $refType,
        };
    }

    public function purgeExpired(): int
    {
        $exports = ReportExport::query()
            ->where(function ($q) {
                $q->where('expires_at', '<', now())
                    ->orWhere(function ($q2) {
                        $q2->where('status', ReportExport::STATUS_READY)
                            ->where('ready_at', '<', now()->subDays(7));
                    });
            })
            ->get();

        $count = 0;
        foreach ($exports as $export) {
            if ($export->file_path && Storage::disk('local')->exists($export->file_path)) {
                Storage::disk('local')->delete($export->file_path);
            }
            $export->delete();
            $count++;
        }

        return $count;
    }

    protected function exportContext(ReportExport $export): array
    {
        $filters = $export->filters ?? [];

        return [
            Carbon::parse($filters['start_date'])->startOfDay(),
            Carbon::parse($filters['end_date'])->endOfDay(),
            $filters['business_name'] ?? 'Business',
            $filters['base_currency'] ?? 'USD',
            (int) $export->business_id,
        ];
    }

    protected function wrapXlsxFailure(Throwable $e): Throwable
    {
        $message = $e->getMessage();
        $looksLikeMemory = stripos($message, 'memory') !== false
            || stripos($message, 'Allowed memory size') !== false;

        if ($looksLikeMemory) {
            return new \RuntimeException(
                'Excel export ran out of memory. Please retry as CSV for this large date range.',
                0,
                $e
            );
        }

        return $e;
    }
}
