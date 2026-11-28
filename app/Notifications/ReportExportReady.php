<?php

namespace App\Notifications;

use App\Models\ReportExport;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

class ReportExportReady extends Notification
{
    use Queueable;

    public function __construct(public ReportExport $export)
    {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'title' => $this->export->typeLabel() . ' export ready',
            'message' => sprintf(
                'Your %s %s export (%s to %s) is ready to download.',
                $this->export->typeLabel(),
                strtoupper($this->export->format ?: 'csv'),
                $this->export->filters['start_date'] ?? '',
                $this->export->filters['end_date'] ?? ''
            ),
            'format' => $this->export->format,
            'export_id' => $this->export->id,
            'type' => $this->export->type,
            'file_name' => $this->export->file_name,
            'row_count' => $this->export->row_count,
            'url' => URL::temporarySignedRoute(
                'reports.exports.download',
                now()->addHours(12),
                ['id' => $this->export->id]
            ),
            'exports_url' => route('reports.exports.index'),
        ];
    }
}
