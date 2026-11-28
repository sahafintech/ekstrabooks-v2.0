<?php

namespace App\Jobs;

use App\Models\Business;
use App\Models\ReportExport;
use App\Services\ReportExportService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Throwable;

class ExportGeneralJournalJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 1800;
    public int $tries = 2;
    public int $backoff = 30;

    public function __construct(public int $reportExportId)
    {
    }

    public function handle(ReportExportService $service): void
    {
        $export = ReportExport::query()->find($this->reportExportId);
        if (!$export) {
            return;
        }

        $this->authenticateExportContext($export);

        try {
            $service->storeJournal($export);
            $export->refresh();
            $service->notifyReady($export);
        } catch (Throwable $e) {
            Log::error('General journal export failed', [
                'export_id' => $export->id,
                'format' => $export->format,
                'message' => $e->getMessage(),
            ]);
            $export->markFailed($e->getMessage());
            throw $e;
        } finally {
            $this->clearExportContext();
        }
    }

    public function failed(?Throwable $exception): void
    {
        $export = ReportExport::query()->find($this->reportExportId);
        if ($export && $export->status !== ReportExport::STATUS_READY) {
            $export->markFailed($exception?->getMessage() ?: 'Export failed');
        }
    }

    private function authenticateExportContext(ReportExport $export): void
    {
        $user = $export->user;
        $business = Business::withoutGlobalScopes()->find($export->business_id);

        if ($user) {
            Auth::login($user);
        }

        // Match web middleware context so Business/MultiTenant scopes don't explode in queue.
        request()->merge([
            'activeBusiness' => $business,
            'businessList' => $business ? collect([$business]) : collect(),
        ]);
    }

    private function clearExportContext(): void
    {
        Auth::logout();
        request()->request->remove('activeBusiness');
        request()->request->remove('businessList');
        request()->query->remove('activeBusiness');
        request()->query->remove('businessList');
    }
}
