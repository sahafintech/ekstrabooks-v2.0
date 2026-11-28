<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_exports', function (Blueprint $table) {
            $table->id();
            $table->string('type', 50); // general_journal, ledger, ...
            $table->string('format', 10)->default('csv');
            $table->string('status', 20)->default('pending'); // pending|processing|ready|failed
            $table->json('filters')->nullable();
            $table->string('file_path')->nullable();
            $table->string('file_name')->nullable();
            $table->unsignedInteger('row_count')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('ready_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->bigInteger('user_id')->unsigned();
            $table->bigInteger('business_id')->unsigned();
            $table->timestamps();

            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            $table->foreign('business_id')->references('id')->on('business')->onDelete('cascade');
            $table->index(['user_id', 'business_id', 'status']);
            $table->index('expires_at');
        });

        if (!$this->indexExists('transactions', 'transactions_business_trans_date_index')) {
            Schema::table('transactions', function (Blueprint $table) {
                $table->index(['business_id', 'trans_date'], 'transactions_business_trans_date_index');
            });
        }
    }

    public function down(): void
    {
        if ($this->indexExists('transactions', 'transactions_business_trans_date_index')) {
            Schema::table('transactions', function (Blueprint $table) {
                $table->dropIndex('transactions_business_trans_date_index');
            });
        }

        Schema::dropIfExists('report_exports');
    }

    private function indexExists(string $table, string $indexName): bool
    {
        $database = DB::getDatabaseName();
        $result = DB::selectOne(
            'SELECT COUNT(1) AS cnt FROM information_schema.statistics WHERE table_schema = ? AND table_name = ? AND index_name = ?',
            [$database, $table, $indexName]
        );

        return ((int) ($result->cnt ?? 0)) > 0;
    }
};
