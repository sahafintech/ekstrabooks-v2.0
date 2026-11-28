<?php

namespace App\Console\Commands;

use App\Services\ReportExportService;
use Illuminate\Console\Command;

class PurgeExpiredReportExports extends Command
{
    protected $signature = 'reports:purge-exports';

    protected $description = 'Delete expired report export files and database records';

    public function handle(ReportExportService $service): int
    {
        $count = $service->purgeExpired();
        $this->info("Purged {$count} expired report export(s).");

        return self::SUCCESS;
    }
}
