<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class ReportExport extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_READY = 'ready';
    public const STATUS_FAILED = 'failed';

    public const TYPE_GENERAL_JOURNAL = 'general_journal';
    public const TYPE_LEDGER = 'ledger';

    public const FORMAT_CSV = 'csv';
    public const FORMAT_XLSX = 'xlsx';

    protected $fillable = [
        'type',
        'format',
        'status',
        'filters',
        'file_path',
        'file_name',
        'row_count',
        'processed_rows',
        'total_rows',
        'error',
        'ready_at',
        'expires_at',
        'user_id',
        'business_id',
    ];

    protected $casts = [
        'filters' => 'array',
        'ready_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function markProcessing(?int $totalRows = null): void
    {
        $payload = [
            'status' => self::STATUS_PROCESSING,
            'error' => null,
            'processed_rows' => 0,
        ];

        if ($totalRows !== null) {
            $payload['total_rows'] = $totalRows;
        }

        $this->forceFill($payload)->save();
    }

    public function updateProgress(int $processedRows, ?int $totalRows = null): void
    {
        $payload = [
            'processed_rows' => max(0, $processedRows),
        ];

        if ($totalRows !== null) {
            $payload['total_rows'] = $totalRows;
        }

        // Avoid model events / updated_at churn noise on every tick.
        static::query()->whereKey($this->id)->update($payload);
        $this->processed_rows = $payload['processed_rows'];
        if ($totalRows !== null) {
            $this->total_rows = $totalRows;
        }
    }

    public function markReady(string $path, string $fileName, int $rowCount): void
    {
        $this->forceFill([
            'status' => self::STATUS_READY,
            'file_path' => $path,
            'file_name' => $fileName,
            'row_count' => $rowCount,
            'processed_rows' => $rowCount,
            'total_rows' => $this->total_rows ?: $rowCount,
            'error' => null,
            'ready_at' => now(),
            'expires_at' => now()->addDays(7),
        ])->save();
    }

    public function markFailed(string $message): void
    {
        $this->forceFill([
            'status' => self::STATUS_FAILED,
            'error' => $message,
        ])->save();
    }

    public function progressPercent(): int
    {
        if ($this->status === self::STATUS_READY) {
            return 100;
        }

        if ($this->status === self::STATUS_PENDING) {
            return 0;
        }

        $total = (int) ($this->total_rows ?? 0);
        if ($total <= 0) {
            return $this->status === self::STATUS_PROCESSING ? 5 : 0;
        }

        return (int) min(99, floor(((int) $this->processed_rows / $total) * 100));
    }

    public function isDownloadable(): bool
    {
        return $this->status === self::STATUS_READY
            && $this->file_path
            && Storage::disk('local')->exists($this->file_path)
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    public function typeLabel(): string
    {
        return match ($this->type) {
            self::TYPE_GENERAL_JOURNAL => 'General Journal',
            self::TYPE_LEDGER => 'Ledger',
            default => str_replace('_', ' ', ucfirst($this->type)),
        };
    }
}
