<?php

namespace App\Services;

use App\Jobs\ExportGeneralJournalJob;
use App\Jobs\ExportLedgerJob;
use App\Models\ReportExport;
use App\Models\Transaction;
use App\Notifications\ReportExportReady;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportExportService
{
    public const SYNC_ROW_THRESHOLD = 5000;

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

    public function createAndDispatch(
        Request $request,
        string $type,
        Carbon $date1,
        Carbon $date2,
        array $extraFilters = []
    ): ReportExport {
        $businessId = (int) $request->activeBusiness->id;
        $totalRows = match ($type) {
            ReportExport::TYPE_GENERAL_JOURNAL, ReportExport::TYPE_LEDGER => $this->countJournalRows($date1, $date2, $businessId),
            default => 0,
        };

        $export = ReportExport::create([
            'type' => $type,
            'format' => 'csv',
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
        $fileName = $this->buildFileName('general-journal', $date1, $date2);

        return response()->streamDownload(function () use ($date1, $date2, $businessId, $businessName, $baseCurrency) {
            $handle = fopen('php://output', 'w');
            $this->writeJournalCsv($handle, $date1, $date2, $businessId, $businessName, $baseCurrency);
            fclose($handle);
        }, $fileName, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function streamLedgerCsv(
        Carbon $date1,
        Carbon $date2,
        int $businessId,
        string $businessName,
        string $baseCurrency
    ): StreamedResponse {
        $fileName = $this->buildFileName('ledger', $date1, $date2);

        return response()->streamDownload(function () use ($date1, $date2, $businessId, $businessName, $baseCurrency) {
            $handle = fopen('php://output', 'w');
            $this->writeLedgerCsv($handle, $date1, $date2, $businessId, $businessName, $baseCurrency);
            fclose($handle);
        }, $fileName, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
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
        // UTF-8 BOM for Excel
        fwrite($handle, "\xEF\xBB\xBF");

        $totals = $this->journalTotals($date1, $date2, $businessId);
        $totalDebit = $totals['debit'];
        $totalCredit = $totals['credit'];

        fputcsv($handle, [$businessName]);
        fputcsv($handle, ['General Journal Report']);
        fputcsv($handle, [$date1->toDateString() . ' - ' . $date2->toDateString()]);
        fputcsv($handle, []);
        // Columns match General Journal filtered UI (plus Difference on the total row).
        fputcsv($handle, [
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
        ]);

        // Total row first — same placement as the on-screen journal report.
        fputcsv($handle, [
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
            round($totalDebit, 2),
            round($totalCredit, 2),
            round($totalDebit - $totalCredit, 2),
        ]);

        $rowCount = 0;
        $totalRows = $export?->total_rows;

        foreach ($this->journalQuery($date1, $date2, $businessId)->lazy(500) as $transaction) {
            $amount = (float) $transaction->getRawOriginal('transaction_amount');
            $baseAmount = (float) $transaction->getRawOriginal('base_currency_amount');
            $rate = (float) $transaction->getRawOriginal('currency_rate');
            $isDebit = $transaction->dr_cr === 'dr';

            fputcsv($handle, [
                $transaction->trans_date,
                optional($transaction->account)->account_name,
                $transaction->description,
                $this->formatJournalRefType($transaction->ref_type),
                $transaction->payee_name,
                $transaction->transaction_currency,
                $isDebit ? round($amount, 2) : 0,
                $isDebit ? 0 : round($amount, 2),
                round($rate, 2),
                $baseCurrency,
                $isDebit ? round($baseAmount, 2) : 0,
                $isDebit ? 0 : round($baseAmount, 2),
                '',
            ]);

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

        fputcsv($handle, [$businessName]);
        fputcsv($handle, ['Ledger Report']);
        fputcsv($handle, [$date1->toDateString() . ' - ' . $date2->toDateString()]);
        fputcsv($handle, []);
        fputcsv($handle, [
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
        ]);

        $rowCount = 0;
        $totalRows = $export?->total_rows;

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

            Transaction::query()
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
                ->orderBy('id')
                ->chunk(500, function ($transactions) use (
                    $handle,
                    $baseCurrency,
                    $export,
                    $totalRows,
                    &$rowCount,
                    &$balance,
                    &$accountName,
                    &$accountCode,
                    &$accountDrCr
                ) {
                    foreach ($transactions as $transaction) {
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

                        fputcsv($handle, [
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
                        ]);

                        $rowCount++;

                        if ($export && ($rowCount % 250 === 0)) {
                            $export->updateProgress($rowCount, $totalRows);
                        }
                    }
                });
        }

        if ($export) {
            $export->updateProgress($rowCount, $totalRows ?: $rowCount);
        }

        return $rowCount;
    }

    public function storeJournalCsv(ReportExport $export): int
    {
        $filters = $export->filters ?? [];
        $date1 = Carbon::parse($filters['start_date'])->startOfDay();
        $date2 = Carbon::parse($filters['end_date'])->endOfDay();
        $businessName = $filters['business_name'] ?? 'Business';
        $baseCurrency = $filters['base_currency'] ?? 'USD';
        $businessId = (int) $export->business_id;

        if (!$export->total_rows) {
            $export->total_rows = $this->countJournalRows($date1, $date2, $businessId);
        }
        $export->markProcessing((int) $export->total_rows);

        $relativeDir = 'exports/' . $export->business_id;
        Storage::disk('local')->makeDirectory($relativeDir);

        $fileName = $this->buildFileName('general-journal', $date1, $date2, $export->id);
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
        $filters = $export->filters ?? [];
        $date1 = Carbon::parse($filters['start_date'])->startOfDay();
        $date2 = Carbon::parse($filters['end_date'])->endOfDay();
        $businessName = $filters['business_name'] ?? 'Business';
        $baseCurrency = $filters['base_currency'] ?? 'USD';
        $businessId = (int) $export->business_id;

        if (!$export->total_rows) {
            $export->total_rows = $this->countLedgerRows($date1, $date2, $businessId);
        }
        $export->markProcessing((int) $export->total_rows);

        $relativeDir = 'exports/' . $export->business_id;
        Storage::disk('local')->makeDirectory($relativeDir);

        $fileName = $this->buildFileName('ledger', $date1, $date2, $export->id);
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

    public function notifyReady(ReportExport $export): void
    {
        $export->loadMissing('user');
        if ($export->user) {
            $export->user->notify(new ReportExportReady($export));
        }
    }

    public function buildFileName(string $prefix, Carbon $date1, Carbon $date2, ?int $id = null): string
    {
        $suffix = $id ? "-{$id}" : '-' . Str::lower(Str::random(6));

        return sprintf(
            '%s_%s_to_%s%s.csv',
            $prefix,
            $date1->format('Y-m-d'),
            $date2->format('Y-m-d'),
            $suffix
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
}
