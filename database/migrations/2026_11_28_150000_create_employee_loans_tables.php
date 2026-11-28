<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_loans', function (Blueprint $table) {
            $table->id();
            $table->bigInteger('employee_id')->unsigned();
            $table->decimal('total_amount', 28, 8);
            $table->decimal('monthly_amount', 28, 8);
            $table->unsignedInteger('tenure_months');
            $table->decimal('remaining_balance', 28, 8);
            $table->string('currency');
            $table->double('exchange_rate');
            $table->date('disbursement_date');
            $table->date('start_date');
            $table->date('end_date');
            $table->bigInteger('payment_account_id')->unsigned()->nullable();
            $table->bigInteger('loan_account_id')->unsigned()->nullable();
            $table->longText('notes')->nullable();
            $table->string('status', 20)->default('active'); // active|completed|cancelled
            $table->tinyInteger('approval_status')->default(0);

            $table->bigInteger('user_id')->unsigned();
            $table->bigInteger('business_id')->unsigned();
            $table->bigInteger('created_user_id')->nullable();
            $table->bigInteger('updated_user_id')->nullable();
            $table->bigInteger('deleted_user_id')->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->foreign('employee_id')->references('id')->on('employees')->onDelete('cascade');
            $table->foreign('payment_account_id')->references('id')->on('accounts')->onDelete('set null')->onUpdate('cascade');
            $table->foreign('loan_account_id')->references('id')->on('accounts')->onDelete('set null')->onUpdate('cascade');
            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            $table->foreign('business_id')->references('id')->on('business')->onDelete('cascade');
            $table->index(['employee_id', 'status']);
            $table->index(['business_id', 'start_date', 'end_date']);
        });

        Schema::create('employee_loan_repayments', function (Blueprint $table) {
            $table->id();
            $table->bigInteger('employee_loan_id')->unsigned();
            $table->bigInteger('employee_id')->unsigned();
            $table->bigInteger('payslip_id')->unsigned()->nullable();
            $table->unsignedTinyInteger('payroll_month');
            $table->unsignedSmallInteger('payroll_year');
            $table->decimal('amount', 28, 8);
            $table->bigInteger('business_id')->unsigned();
            $table->bigInteger('user_id')->unsigned();
            $table->timestamps();

            $table->foreign('employee_loan_id')->references('id')->on('employee_loans')->onDelete('cascade');
            $table->foreign('employee_id')->references('id')->on('employees')->onDelete('cascade');
            $table->foreign('payslip_id')->references('id')->on('payslips')->onDelete('set null');
            $table->foreign('business_id')->references('id')->on('business')->onDelete('cascade');
            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            $table->unique(['employee_loan_id', 'payroll_month', 'payroll_year'], 'loan_repayment_period_unique');
        });

        Schema::table('payslips', function (Blueprint $table) {
            $table->decimal('loan', 28, 8)->default(0)->after('advance');
            $table->text('loan_description')->nullable()->after('loan');
        });
    }

    public function down(): void
    {
        Schema::table('payslips', function (Blueprint $table) {
            $table->dropColumn(['loan', 'loan_description']);
        });
        Schema::dropIfExists('employee_loan_repayments');
        Schema::dropIfExists('employee_loans');
    }
};
