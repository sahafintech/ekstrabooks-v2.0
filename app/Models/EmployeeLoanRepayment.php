<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeLoanRepayment extends Model
{
    protected $table = 'employee_loan_repayments';

    protected $fillable = [
        'employee_loan_id',
        'employee_id',
        'payslip_id',
        'payroll_month',
        'payroll_year',
        'amount',
        'business_id',
        'user_id',
    ];

    protected $casts = [
        'amount' => 'float',
        'payroll_month' => 'integer',
        'payroll_year' => 'integer',
    ];

    public function loan(): BelongsTo
    {
        return $this->belongsTo(EmployeeLoan::class, 'employee_loan_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function payslip(): BelongsTo
    {
        return $this->belongsTo(Payroll::class, 'payslip_id');
    }
}
