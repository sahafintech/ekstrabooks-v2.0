<?php

namespace App\Models;

use App\Traits\MultiTenant;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class EmployeeLoan extends Model
{
    use MultiTenant, SoftDeletes;

    public const STATUS_ACTIVE = 'active';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CANCELLED = 'cancelled';

    protected $table = 'employee_loans';

    protected $fillable = [
        'employee_id',
        'total_amount',
        'monthly_amount',
        'tenure_months',
        'remaining_balance',
        'currency',
        'exchange_rate',
        'disbursement_date',
        'start_date',
        'end_date',
        'payment_account_id',
        'loan_account_id',
        'notes',
        'status',
        'approval_status',
        'user_id',
        'business_id',
    ];

    protected $casts = [
        'total_amount' => 'float',
        'monthly_amount' => 'float',
        'remaining_balance' => 'float',
        'exchange_rate' => 'float',
        'tenure_months' => 'integer',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function paymentAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'payment_account_id');
    }

    public function loanAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'loan_account_id');
    }

    public function repayments(): HasMany
    {
        return $this->hasMany(EmployeeLoanRepayment::class, 'employee_loan_id');
    }

    public function isEditable(): bool
    {
        return (float) $this->remaining_balance >= (float) $this->total_amount
            && $this->repayments()->doesntExist();
    }

    protected function disbursementDate(): Attribute
    {
        $date_format = get_date_format();

        return Attribute::make(
            get: fn ($value) => $value != null ? \Carbon\Carbon::parse($value)->format("$date_format") : null,
        );
    }

    protected function startDate(): Attribute
    {
        $date_format = get_date_format();

        return Attribute::make(
            get: fn ($value) => $value != null ? \Carbon\Carbon::parse($value)->format("$date_format") : null,
        );
    }

    protected function endDate(): Attribute
    {
        $date_format = get_date_format();

        return Attribute::make(
            get: fn ($value) => $value != null ? \Carbon\Carbon::parse($value)->format("$date_format") : null,
        );
    }
}
